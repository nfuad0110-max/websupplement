<?php

namespace App\Http\Controllers;

use App\Models\DetailPesanan;
use App\Models\Pembayaran;
use App\Models\Pesanan;
use App\Services\FefoStockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;

class AdminOrderController extends Controller
{
    public const ACTION_VALID = 'valid';
    public const ACTION_INVALID = 'tidak_valid';
    public const ACTION_SHIP = 'kirim';
    public const ACTION_COMPLETE = 'selesai';
    public const ACTION_CANCEL = 'batal';

    public const ACTIONS = [
        self::ACTION_VALID,
        self::ACTION_INVALID,
        self::ACTION_SHIP,
        self::ACTION_COMPLETE,
        self::ACTION_CANCEL,
    ];
    public function index(Request $r): View
    {
        $allModels = Pesanan::query()
            ->with(['details', 'pembayaran'])
            ->latest('id')
            ->get();

        $all = $allModels->map(function (Pesanan $o): array {
            return [
                'number' => $o->kode_pesanan,
                'name' => $o->nama_pemesan,
                'phone' => $o->no_whatsapp,
                'address' => $o->alamat_pengiriman,
                'created' => $o->created_at?->format('d M, H.i') ?? '-',
                'status' => $o->statusKey(),
                'items' => $o->details->map(fn (DetailPesanan $d) => [
                    'name' => $d->nama_produk,
                    'qty' => (int) $d->jumlah,
                    'line' => (float) ($d->subtotal ?? ($d->harga_satuan * $d->jumlah)),
                ])->all(),
                'total' => (float) $o->total_produk,
                'proof' => $o->pembayaran !== null && $o->pembayaran->status_verifikasi !== Pembayaran::STATUS_DITOLAK,
                'payment_status' => $o->pembayaran?->status_verifikasi,
            ];
        });

        $status = $r->query('status');
        $list = $status ? $all->where('status', $status)->values() : $all;
        $selected = $list->firstWhere('number', $r->query('no')) ?? $list->first();

        return view('admin.orders', [
            'list' => $list->all(),
            'selected' => $selected,
            'status' => $status,
            'counts' => $all->countBy('status')->all(),
            'total' => $all->count(),
        ]);
    }

    public function update(Request $r, string $number, FefoStockService $fefo): RedirectResponse
    {
        $data = $r->validate([
            'aksi' => ['required', Rule::in(self::ACTIONS)],
        ]);

        try {
            $result = DB::transaction(function () use ($number, $data, $fefo): array {
                $pesanan = Pesanan::query()
                    ->where('kode_pesanan', $number)
                    ->lockForUpdate()
                    ->first();

                if (! $pesanan) {
                    return ['ok' => false, 'msg' => "Pesanan {$number} tidak ditemukan."];
                }

                return $this->dispatchOrderAction($pesanan, $data['aksi'], auth()->id(), $fefo);
            });
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with($result['ok'] ? 'status' : 'error', $result['msg']);
    }

    /**
     * @return array{ok:bool,msg:string}
     */
    private function dispatchOrderAction(Pesanan $pesanan, string $aksi, ?int $adminId, FefoStockService $fefo): array
    {
        return match ($aksi) {
            self::ACTION_VALID => $this->verifyPaymentValid($pesanan, $adminId, $fefo),
            self::ACTION_INVALID => $this->markPaymentInvalid($pesanan, $adminId),
            self::ACTION_SHIP => $this->transitionOrderStatus(
                $pesanan,
                Pesanan::STATUS_DIBAYAR,
                Pesanan::STATUS_DIKIRIM,
                'dikirim_at',
                $adminId,
                'Pesanan ditandai dikirim',
                "{$pesanan->kode_pesanan}: Pesanan ditandai dikirim",
                "Pesanan {$pesanan->kode_pesanan} harus berstatus Dibayar sebelum dikirim.",
            ),
            self::ACTION_COMPLETE => $this->transitionOrderStatus(
                $pesanan,
                Pesanan::STATUS_DIKIRIM,
                Pesanan::STATUS_SELESAI,
                'selesai_at',
                $adminId,
                'Pesanan selesai',
                "{$pesanan->kode_pesanan}: Pesanan selesai",
                "Pesanan {$pesanan->kode_pesanan} harus berstatus Dikirim sebelum diselesaikan.",
            ),
            self::ACTION_CANCEL => $this->cancelOrder($pesanan, $adminId, $fefo),
        };
    }

    /**
     * @return array{ok:bool,msg:string}
     */
    private function verifyPaymentValid(Pesanan $pesanan, ?int $adminId, FefoStockService $fefo): array
    {
        if ($pesanan->status !== Pesanan::STATUS_MENUNGGU) {
            return ['ok' => false, 'msg' => "Pesanan {$pesanan->kode_pesanan} tidak dalam status menunggu pembayaran."];
        }

        // Pastikan seluruh item memiliki alokasi stok FEFO (jika belum dialokasikan saat checkout)
        $details = $pesanan->details()
            ->with(['alokasiStok' => fn ($q) => $q->whereNull('dikembalikan_at')])
            ->get();

        foreach ($details as $detail) {
            $alreadyAllocated = (int) $detail->alokasiStok->sum('jumlah');
            $missing = (int) $detail->jumlah - $alreadyAllocated;
            if ($missing > 0) {
                $fefo->allocateAndDeduct($detail, $missing);
            }
        }

        $oldStatus = $pesanan->status;
        $pesanan->recordPaymentVerification(
            Pembayaran::STATUS_VALID,
            $adminId,
            'Pembayaran diverifikasi valid oleh admin',
        );

        $pesanan->update([
            'status' => Pesanan::STATUS_DIBAYAR,
            'dibayar_at' => now(),
            'diproses_oleh' => $adminId,
        ]);

        $pesanan->recordStatusHistory(
            $oldStatus,
            Pesanan::STATUS_DIBAYAR,
            $adminId,
            'Pembayaran diverifikasi valid',
        );

        return ['ok' => true, 'msg' => "{$pesanan->kode_pesanan}: Pembayaran diverifikasi"];
    }

    /**
     * @return array{ok:bool,msg:string}
     */
    private function markPaymentInvalid(Pesanan $pesanan, ?int $adminId): array
    {
        if ($pesanan->status !== Pesanan::STATUS_MENUNGGU) {
            return ['ok' => false, 'msg' => "Pesanan {$pesanan->kode_pesanan} tidak dalam status menunggu pembayaran."];
        }

        $oldStatus = $pesanan->status;
        $pesanan->recordPaymentVerification(
            Pembayaran::STATUS_DITOLAK,
            $adminId,
            'Bukti transfer ditandai tidak valid oleh admin',
        );

        $pesanan->update(['diproses_oleh' => $adminId]);
        $pesanan->recordStatusHistory(
            $oldStatus,
            $oldStatus,
            $adminId,
            'Bukti transfer ditandai tidak valid',
        );

        return ['ok' => true, 'msg' => "{$pesanan->kode_pesanan}: Bukti ditandai tidak valid"];
    }

    /**
     * @return array{ok:bool,msg:string}
     */
    private function transitionOrderStatus(
        Pesanan $pesanan,
        string $expectedCurrent,
        string $nextStatus,
        string $timestampColumn,
        ?int $adminId,
        string $historyNote,
        string $successMsg,
        string $invalidMsg,
    ): array {
        if ($pesanan->status !== $expectedCurrent) {
            return ['ok' => false, 'msg' => $invalidMsg];
        }

        $oldStatus = $pesanan->status;
        $pesanan->update([
            'status' => $nextStatus,
            $timestampColumn => now(),
            'diproses_oleh' => $adminId,
        ]);

        $pesanan->recordStatusHistory($oldStatus, $nextStatus, $adminId, $historyNote);

        return ['ok' => true, 'msg' => $successMsg];
    }

    /**
     * @return array{ok:bool,msg:string}
     */
    private function cancelOrder(Pesanan $pesanan, ?int $adminId, FefoStockService $fefo): array
    {
        if (! in_array($pesanan->status, [Pesanan::STATUS_MENUNGGU, Pesanan::STATUS_DIBAYAR], true)) {
            return ['ok' => false, 'msg' => "Pesanan {$pesanan->kode_pesanan} tidak dapat dibatalkan."];
        }

        $oldStatus = $pesanan->status;
        $fefo->restoreOrderStock($pesanan);

        $pesanan->update([
            'status' => Pesanan::STATUS_DIBATALKAN,
            'dibatalkan_at' => now(),
            'alasan_pembatalan' => 'Dibatalkan oleh admin',
            'diproses_oleh' => $adminId,
        ]);

        $pesanan->recordStatusHistory(
            $oldStatus,
            Pesanan::STATUS_DIBATALKAN,
            $adminId,
            'Pesanan dibatalkan dan stok batch dikembalikan',
        );

        return ['ok' => true, 'msg' => "{$pesanan->kode_pesanan}: Pesanan dibatalkan dan stok dikembalikan"];
    }
}
