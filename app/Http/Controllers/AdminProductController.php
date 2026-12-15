<?php

namespace App\Http\Controllers;

use App\Models\BatchStok;
use App\Models\Kategori;
use App\Models\Produk;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;

class AdminProductController extends Controller
{
    public function index(Request $r): View
    {
        $query = Produk::query()
            ->withStockSummary()
            ->orderBy('id');

        if ($r->filled('q')) {
            $keyword = trim((string) $r->input('q'));
            $query->where(function ($q) use ($keyword): void {
                $q->where('nama_produk', 'like', "%{$keyword}%")
                    ->orWhere('kode_produk', 'like', "%{$keyword}%");
            });
        }

        $products = $query->get()->map->toViewArray()->values()->all();

        $edit = null;
        if ($r->filled('edit')) {
            $editModel = Produk::query()
                ->withStockSummary()
                ->where('slug', (string) $r->query('edit'))
                ->first();
            $edit = $editModel?->toViewArray();
        }

        $categories = Kategori::query()->orderBy('id')->pluck('nama_kategori')->all();

        return view('admin.products', compact('products', 'edit', 'categories'));
    }

    public function store(Request $r): RedirectResponse
    {
        $data = $this->validateProduct($r);
        $kategori = Kategori::query()->where('nama_kategori', $data['category'])->firstOrFail();

        $initialStock = isset($data['initial_stock']) && $data['initial_stock'] !== '' ? (int) $data['initial_stock'] : 0;

        DB::transaction(function () use ($r, $data, $kategori, $initialStock): void {
            $produk = Produk::query()->create([
                'kategori_id' => $kategori->id,
                'kode_produk' => $this->generateProductCode(),
                'nama_produk' => $data['name'],
                'slug' => $this->generateUniqueSlug($data['name']),
                'deskripsi' => $data['description'] ?? null,
                'harga' => $data['price'],
                'gambar' => $this->handlePhotoUpload($r),
                'is_active' => true,
            ]);

            if ($initialStock > 0 && ! empty($data['initial_expires_at'])) {
                BatchStok::recordStockIn(
                    $produk->id,
                    $initialStock,
                    now()->toDateString(),
                    (string) $data['initial_expires_at'],
                    auth()->id(),
                );
            }
        });

        $msg = $initialStock > 0
            ? "Produk berhasil ditambahkan dengan stok awal {$initialStock} unit."
            : 'Produk berhasil ditambahkan. Catat stok awal di menu Stok masuk agar produk siap dijual.';

        return redirect()->route('admin.products')->with('status', $msg);
    }

    public function update(Request $r, int $id): RedirectResponse
    {
        $produk = Produk::query()->findOrFail($id);
        $data = $this->validateProduct($r, isUpdate: true);
        $kategori = Kategori::query()->where('nama_kategori', $data['category'])->firstOrFail();

        $produk->update([
            'kategori_id' => $kategori->id,
            'nama_produk' => $data['name'],
            'slug' => $this->generateUniqueSlug($data['name'], $produk->id),
            'deskripsi' => $data['description'] ?? null,
            'harga' => $data['price'],
            'gambar' => $this->handlePhotoUpload($r, $produk),
        ]);

        return redirect()->route('admin.products')->with('status', 'Perubahan produk disimpan.');
    }

    public function destroy(int $id): RedirectResponse
    {
        $produk = Produk::query()->findOrFail($id);
        $produk->update(['is_active' => false]);
        $produk->delete();

        return redirect()->route('admin.products')->with('status', "Produk {$produk->nama_produk} dihapus.");
    }

    private function generateProductCode(): string
    {
        $next = ((int) Produk::withTrashed()->max('id')) + 1;
        do {
            $code = 'SM-PRD-' . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
            $exists = Produk::withTrashed()->where('kode_produk', $code)->exists();
            if ($exists) {
                $next++;
            }
        } while ($exists);

        return $code;
    }

    private function generateUniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name) ?: 'produk';
        $slug = $base;
        $i = 2;

        while (Produk::withTrashed()
            ->where('slug', $slug)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists()) {
            $slug = "{$base}-{$i}";
            $i++;
        }

        return $slug;
    }

    /**
     * @return array<string, mixed>
     */
    private function validateProduct(Request $r, bool $isUpdate = false): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:150'],
            'category' => ['required', 'string', 'exists:kategori,nama_kategori'],
            'price' => ['required', 'numeric', 'min:1'],
            'description' => ['nullable', 'string'],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ];

        if ($isUpdate) {
            $rules['remove_photo'] = ['nullable', 'boolean'];
        } else {
            $rules['initial_stock'] = ['nullable', 'integer', 'min:1'];
            $rules['initial_expires_at'] = ['required_with:initial_stock', 'nullable', 'date', 'after:today'];
        }

        return $r->validate($rules, [
            'name.required' => 'Nama produk wajib diisi.',
            'category.required' => 'Pilih kategori produk.',
            'category.exists' => 'Kategori yang dipilih tidak valid.',
            'price.required' => 'Harga produk wajib diisi.',
            'price.min' => 'Harga harus lebih dari 0.',
            'photo.image' => 'File foto harus berupa gambar JPG, PNG, atau WEBP.',
            'photo.mimes' => 'Format foto harus JPG, JPEG, PNG, atau WEBP.',
            'photo.max' => 'Ukuran foto maksimal 2 MB.',
            'initial_stock.integer' => 'Stok awal harus berupa angka bulat.',
            'initial_stock.min' => 'Stok awal minimal 1 unit.',
            'initial_expires_at.required_with' => 'Tanggal kedaluwarsa wajib diisi jika mengisi stok awal.',
            'initial_expires_at.after' => 'Tanggal kedaluwarsa stok awal harus lebih dari hari ini.',
        ]);
    }

    private function handlePhotoUpload(Request $r, ?Produk $produk = null): ?string
    {
        if ($r->hasFile('photo')) {
            if ($produk?->gambar && Storage::disk('public')->exists($produk->gambar)) {
                Storage::disk('public')->delete($produk->gambar);
            }

            return $r->file('photo')->store('produk', 'public');
        }

        if ($produk && $r->boolean('remove_photo')) {
            if ($produk->gambar && Storage::disk('public')->exists($produk->gambar)) {
                Storage::disk('public')->delete($produk->gambar);
            }

            return null;
        }

        return $produk?->gambar;
    }
}
