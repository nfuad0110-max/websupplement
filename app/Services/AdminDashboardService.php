<?php

namespace App\Services;

use App\Models\BatchStok;
use App\Models\Pesanan;
use App\Models\Produk;

class AdminDashboardService
{
    public function __construct(private readonly FefoStockService $fefo)
    {
    }

    /**
     * @return array{
     *   orders:array<int,array<string,mixed>>,
     *   waiting:int,
     *   paid:int,
     *   lowStock:array<int,array<string,mixed>>,
     *   nearExpiry:array<int,array<string,mixed>>
     * }
     */
    public function summary(): array
    {
        return [
            'waiting' => Pesanan::query()->where('status', Pesanan::STATUS_MENUNGGU)->count(),
            'paid' => Pesanan::query()->where('status', Pesanan::STATUS_DIBAYAR)->count(),
            'lowStock' => $this->lowStockProducts(),
            'nearExpiry' => $this->nearExpiryBatches(),
            'orders' => $this->recentOrders(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function lowStockProducts(): array
    {
        return Produk::query()
            ->catalogWithStock()
            ->get()
            ->map->toViewArray()
            ->filter(fn (array $p) => $p['stock'] <= $p['min_stock'])
            ->sortBy('stock')
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function nearExpiryBatches(): array
    {
        $nearDays = (int) config('supplemart.near_expiry_days', 90);
        $cutoff = now()->addDays($nearDays)->toDateString();
        $prioritizedCodes = $this->fefo->getPrioritizedCodes();

        return BatchStok::query()
            ->with('produk')
            ->expiringBefore($cutoff)
            ->get()
            ->map(fn (BatchStok $b) => $b->toViewArray($prioritizedCodes))
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function recentOrders(): array
    {
        return Pesanan::query()
            ->latest('id')
            ->limit(5)
            ->get()
            ->map(fn (Pesanan $o) => [
                'number' => $o->kode_pesanan,
                'name' => $o->nama_pemesan,
                'total' => (float) $o->total_produk,
                'status' => $o->statusKey(),
            ])
            ->all();
    }
}
