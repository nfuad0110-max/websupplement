<?php

namespace App\Services;

use App\Models\DetailPesanan;
use App\Models\Pembayaran;
use App\Models\Pesanan;
use App\Models\Produk;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class OrderPlacementService
{
    public function __construct(private readonly FefoStockService $fefo)
    {
    }

    /**
     * Buat pesanan baru secara atomik beserta detail item dan alokasi stok FEFO.
     *
     * @param  array{nama:string,whatsapp:string,alamat:string,catatan?:?string}  $customerData
     * @param  array<int, array{product:array<string,mixed>,qty:int,line:float}>  $cartItems
     */
    public function placeOrder(array $customerData, array $cartItems): Pesanan
    {
        return DB::transaction(function () use ($customerData, $cartItems): Pesanan {
            $kode = $this->nextOrderCode();
            [$prepared, $totalProduk] = $this->prepareOrderLines($cartItems);
            $hours = (int) config('supplemart.payment_deadline_hours', 24);

            $pesanan = Pesanan::query()->create([
                'kode_pesanan' => $kode,
                'nama_pemesan' => $customerData['nama'],
                'no_whatsapp' => $customerData['whatsapp'],
                'alamat_pengiriman' => $customerData['alamat'],
                'catatan_pembeli' => $customerData['catatan'] ?? null,
                'total_produk' => $totalProduk,
                'ongkos_kirim' => 0,
                'status' => Pesanan::STATUS_MENUNGGU,
                'batas_waktu_bayar' => now()->addHours($hours),
            ]);

            foreach ($prepared as $row) {
                /** @var Produk $produk */
                $produk = $row['produk'];
                $detail = DetailPesanan::query()->create([
                    'pesanan_id' => $pesanan->id,
                    'produk_id' => $produk->id,
                    'nama_produk' => $produk->nama_produk,
                    'harga_satuan' => $row['harga'],
                    'jumlah' => $row['qty'],
                ]);

                $this->fefo->allocateAndDeduct($detail, $row['qty']);
            }

            $pesanan->recordPaymentVerification(Pembayaran::STATUS_MENUNGGU, markVerifiedAt: false);
            $pesanan->recordStatusHistory(
                null,
                Pesanan::STATUS_MENUNGGU,
                null,
                'Pesanan dibuat oleh pelanggan melalui web',
            );

            return $pesanan;
        });
    }

    private function nextOrderCode(): string
    {
        $nextNum = ((int) Pesanan::query()->lockForUpdate()->max('id')) + 1;
        do {
            $kode = 'SM-' . str_pad((string) $nextNum, 4, '0', STR_PAD_LEFT);
            $exists = Pesanan::query()->where('kode_pesanan', $kode)->exists();
            if ($exists) {
                $nextNum++;
            }
        } while ($exists);

        return $kode;
    }

    /**
     * @param  array<int, array{product:array<string,mixed>,qty:int,line:float}>  $cartItems
     * @return array{0:array<int, array{produk:Produk,qty:int,harga:float}>,1:float}
     */
    private function prepareOrderLines(array $cartItems): array
    {
        $totalProduk = 0.0;
        $prepared = [];

        foreach ($cartItems as $item) {
            $produk = Produk::query()->active()->find($item['product']['id']);
            if (! $produk) {
                throw new RuntimeException("{$item['product']['name']} sudah tidak tersedia.");
            }

            $qty = (int) $item['qty'];
            $harga = (float) $produk->harga;
            $totalProduk += $harga * $qty;

            $prepared[] = [
                'produk' => $produk,
                'qty' => $qty,
                'harga' => $harga,
            ];
        }

        return [$prepared, $totalProduk];
    }
}
