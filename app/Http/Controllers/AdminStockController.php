<?php

namespace App\Http\Controllers;

use App\Models\BatchStok;
use App\Models\Produk;
use App\Services\FefoStockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdminStockController extends Controller
{
    public function index(Request $r, FefoStockService $fefo): View
    {
        $prioritizedCodes = $fefo->getPrioritizedCodes();

        $batches = BatchStok::query()
            ->with('produk')
            ->orderBy('tanggal_kedaluwarsa')
            ->orderBy('id')
            ->get()
            ->map(fn (BatchStok $b) => $b->toViewArray($prioritizedCodes))
            ->values()
            ->all();

        $products = Produk::query()
            ->active()
            ->withStockSummary()
            ->orderBy('nama_produk')
            ->get()
            ->map->toViewArray()
            ->values()
            ->all();

        $selectedProductId = $r->filled('produk')
            ? (int) $r->query('produk')
            : (count($products) === 1 ? (int) $products[0]['id'] : null);

        $lowStockCount = count(array_filter($products, fn (array $p) => $p['stock'] <= $p['min_stock']));
        $nearExpiryCount = count(array_filter($batches, fn (array $b) => $b['left'] > 0 && in_array($b['state']['key'], ['hampir', 'segera', 'kedaluwarsa'], true)));

        return view('admin.stock', compact('batches', 'products', 'lowStockCount', 'nearExpiryCount', 'selectedProductId'));
    }

    public function store(Request $r): RedirectResponse
    {
        $data = $r->validate([
            'product_id' => ['required', 'integer', 'exists:produk,id'],
            'quantity' => ['required', 'integer', 'min:1'],
            'received_at' => ['required', 'date'],
            'expires_at' => ['required', 'date', 'after:received_at', 'after:today'],
        ], [
            'product_id.required' => 'Pilih produk terlebih dahulu.',
            'quantity.required' => 'Jumlah masuk wajib diisi.',
            'quantity.min' => 'Jumlah masuk minimal 1 unit.',
            'received_at.required' => 'Tanggal masuk wajib diisi.',
            'expires_at.required' => 'Tanggal kedaluwarsa wajib diisi.',
            'expires_at.after' => 'Tanggal kedaluwarsa harus lebih dari tanggal masuk dan lebih dari hari ini.',
        ]);

        $batch = BatchStok::recordStockIn(
            (int) $data['product_id'],
            (int) $data['quantity'],
            (string) $data['received_at'],
            (string) $data['expires_at'],
            auth()->id(),
        );

        $produk = Produk::query()->withStockSummary()->find($data['product_id']);
        $nama = $produk?->nama_produk ?? 'produk';
        $stokAktif = $produk?->availableStock() ?? (int) $data['quantity'];

        return redirect()
            ->route('admin.stock')
            ->with('status', "Stok masuk batch {$batch->kode_batch} (+{$data['quantity']} unit untuk {$nama}) berhasil dicatat. Total stok aktif sekarang: {$stokAktif} unit.");
    }

    public function prioritize(string $code, FefoStockService $fefo): RedirectResponse
    {
        $batch = BatchStok::query()
            ->where('kode_batch', $code)
            ->first();

        if (! $batch && preg_match('/^B-(\d+)$/', $code, $m)) {
            $batch = BatchStok::query()->find((int) $m[1]);
        }

        if (! $batch) {
            return back()->with('error', "Batch {$code} tidak ditemukan.");
        }

        if ($batch->sisa <= 0 || $batch->tanggal_kedaluwarsa->lte(today())) {
            return back()->with('error', "Batch {$code} sudah habis atau kedaluwarsa.");
        }

        $actualCode = $batch->kode_batch ?: ('B-' . str_pad((string) $batch->id, 4, '0', STR_PAD_LEFT));
        $enabled = $fefo->togglePriority($actualCode);

        $msg = $enabled
            ? "Batch {$actualCode} ditandai untuk diprioritaskan jual lebih dulu."
            : "Prioritas jual untuk batch {$actualCode} dilepas (kembali ke urutan FEFO standar).";

        return back()->with('status', $msg);
    }
}
