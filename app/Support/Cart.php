<?php

namespace App\Support;

use App\Models\Produk;

/**
 * Keranjang berbasis session: pelanggan memesan tanpa login.
 * Struktur session: ['cart' => [product_id => qty]]
 */
class Cart
{
    public const KEY = 'cart';

    /** @var array<int|string, int>|null */
    private static ?array $cachedRaw = null;

    /** @var array<int, array{product:array<string,mixed>,qty:int,line:float}>|null */
    private static ?array $cachedItems = null;

    private static function resetCache(): void
    {
        self::$cachedRaw = null;
        self::$cachedItems = null;
    }

    private static function max(int $id): int
    {
        $product = Produk::findActiveWithStock($id);

        return $product ? max(0, $product->availableStock()) : 0;
    }

    public static function quantityOf(int $id): int
    {
        $cart = session(self::KEY, []);

        return max(0, (int) ($cart[$id] ?? 0));
    }

    public static function add(int $id, int $qty = 1): void
    {
        $max = self::max($id);
        if ($max < 1) {
            return;
        }

        $cart = session(self::KEY, []);
        $cart[$id] = min($max, max(1, (int) ($cart[$id] ?? 0) + $qty));
        session([self::KEY => array_filter($cart)]);
        self::resetCache();
    }

    public static function set(int $id, int $qty): void
    {
        $cart = session(self::KEY, []);
        if (! isset($cart[$id])) {
            return;
        }

        $max = self::max($id);
        if ($max < 1) {
            unset($cart[$id]);
            session([self::KEY => $cart]);
            self::resetCache();

            return;
        }

        $cart[$id] = max(1, min($max, $qty));
        session([self::KEY => $cart]);
        self::resetCache();
    }

    public static function remove(int $id): void
    {
        $cart = session(self::KEY, []);
        unset($cart[$id]);
        session([self::KEY => $cart]);
        self::resetCache();
    }

    public static function clear(): void
    {
        session()->forget(self::KEY);
        self::resetCache();
    }

    /** @return array<int, array{product:array<string,mixed>,qty:int,line:float}> */
    public static function items(): array
    {
        $raw = session(self::KEY, []);
        if (! $raw) {
            return [];
        }

        if (self::$cachedItems !== null && self::$cachedRaw === $raw) {
            return self::$cachedItems;
        }

        $ids = array_map('intval', array_keys($raw));
        $products = Produk::query()
            ->catalogWithStock()
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');

        $items = [];
        foreach ($raw as $id => $qty) {
            $product = $products->get((int) $id);
            if (! $product) {
                continue;
            }

            $stock = $product->availableStock();
            if ($stock < 1) {
                continue;
            }

            $safeQty = max(1, min($stock, (int) $qty));
            $view = $product->toViewArray();
            $items[] = [
                'product' => $view,
                'qty' => $safeQty,
                'line' => $view['price'] * $safeQty,
            ];
        }

        self::$cachedRaw = $raw;
        self::$cachedItems = $items;

        return $items;
    }

    /** @return array{items:array<int, array{product:array<string,mixed>,qty:int,line:float}>,count:int,total:float} */
    public static function summary(): array
    {
        $items = self::items();
        $count = 0;
        $total = 0.0;

        foreach ($items as $item) {
            $count += $item['qty'];
            $total += $item['line'];
        }

        return [
            'items' => $items,
            'count' => $count,
            'total' => $total,
        ];
    }

    public static function count(): int
    {
        return self::summary()['count'];
    }

    public static function total(): float
    {
        return self::summary()['total'];
    }
}
