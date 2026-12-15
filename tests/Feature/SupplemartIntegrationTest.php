<?php

namespace Tests\Feature;

use App\Models\AlokasiStokPesanan;
use App\Models\BatchStok;
use App\Models\DetailPesanan;
use App\Models\Kategori;
use App\Models\Pembayaran;
use App\Models\Pengaturan;
use App\Models\Pesanan;
use App\Models\Produk;
use App\Models\RiwayatStatusPesanan;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SupplemartIntegrationTest extends TestCase
{
    use DatabaseTransactions;

    private function makeAdmin(bool $active = true): User
    {
        return User::query()->create([
            'name' => 'Admin Uji',
            'email' => 'admin.test.' . uniqid() . '@supplemart.test',
            'password' => Hash::make('secret123'),
            'role' => 'admin',
            'is_active' => $active,
        ]);
    }

    private function makeOwner(bool $active = true): User
    {
        return User::query()->create([
            'name' => 'Owner Uji',
            'email' => 'owner.test.' . uniqid() . '@supplemart.test',
            'password' => Hash::make('secret123'),
            'role' => 'owner',
            'is_active' => $active,
        ]);
    }

    private function makeCategory(string $name = 'Vitamin Test'): Kategori
    {
        $suffix = uniqid();

        return Kategori::query()->create([
            'nama_kategori' => $name . ' ' . $suffix,
            'slug' => 'kategori-test-' . $suffix,
        ]);
    }

    private function makeProductWithBatch(Kategori $cat, int $stock = 10, int $daysUntilExpiry = 60, float $price = 50000): array
    {
        $suffix = uniqid();
        $produk = Produk::query()->create([
            'kategori_id' => $cat->id,
            'kode_produk' => 'TST-' . strtoupper(substr($suffix, -8)),
            'nama_produk' => 'Suplemen Uji ' . $suffix,
            'slug' => 'suplemen-uji-' . $suffix,
            'deskripsi' => 'Deskripsi uji',
            'harga' => $price,
            'isi_kemasan' => '30 kapsul',
            'aturan_pakai' => '1x1 sehari',
            'batas_minimum_stok' => 10,
            'is_active' => true,
        ]);

        $batch = BatchStok::query()->create([
            'produk_id' => $produk->id,
            'kode_batch' => 'BT-' . strtoupper(substr($suffix, -6)),
            'jumlah_masuk' => $stock > 0 ? $stock : 5,
            'sisa' => $stock,
            'tanggal_masuk' => now()->subDays(5)->toDateString(),
            'tanggal_kedaluwarsa' => now()->addDays($daysUntilExpiry)->toDateString(),
        ]);

        return [$produk, $batch];
    }

    public function test_katalog_pencarian_filter_kategori_dan_detail_produk(): void
    {
        $catA = $this->makeCategory('Vitamin Uji');
        $catB = $this->makeCategory('Mineral Uji');
        [$prodA] = $this->makeProductWithBatch($catA, 15, 90, 80000);
        [$prodB] = $this->makeProductWithBatch($catB, 8, 45, 90000);

        $this->get(route('shop.catalog'))
            ->assertOk()
            ->assertSee($prodA->nama_produk)
            ->assertSee($prodB->nama_produk);

        $this->get(route('shop.catalog', ['kategori' => $catA->nama_kategori]))
            ->assertOk()
            ->assertSee($prodA->nama_produk)
            ->assertDontSee($prodB->nama_produk);

        $this->get(route('shop.catalog', ['q' => $prodB->nama_produk]))
            ->assertOk()
            ->assertSee($prodB->nama_produk)
            ->assertDontSee($prodA->nama_produk);

        $this->get(route('shop.product', $prodA->slug))
            ->assertOk()
            ->assertSee($prodA->nama_produk)
            ->assertSee('Tersedia · 15 botol');
    }

    public function test_keranjang_dan_checkout_alokasi_stok_fefo(): void
    {
        $cat = $this->makeCategory();
        [$produk, $batchLama] = $this->makeProductWithBatch($cat, 3, 20, 75000);

        $batchBaru = BatchStok::query()->create([
            'produk_id' => $produk->id,
            'kode_batch' => 'BT-NEW-' . uniqid(),
            'jumlah_masuk' => 10,
            'sisa' => 10,
            'tanggal_masuk' => now()->subDays(2)->toDateString(),
            'tanggal_kedaluwarsa' => now()->addDays(180)->toDateString(),
        ]);

        $this->post(route('shop.cart.add'), [
            'product_id' => $produk->id,
            'qty' => 5,
        ])->assertRedirect();

        $this->get(route('shop.cart'))
            ->assertOk()
            ->assertSee($produk->nama_produk);

        $res = $this->post(route('shop.order.store'), [
            'qty' => [$produk->id => 5],
            'nama' => 'Dewi Uji',
            'whatsapp' => '0812-3456-7890',
            'alamat' => 'Jl. Mawar No. 1, Gresik',
            'catatan' => 'Kirim pagi',
        ]);

        $pesanan = Pesanan::query()->latest('id')->firstOrFail();
        $res->assertRedirect(route('shop.payment', $pesanan->kode_pesanan));

        $this->assertEquals(Pesanan::STATUS_MENUNGGU, $pesanan->status);
        $this->assertEquals(375000.0, (float) $pesanan->total_produk);

        // FEFO: batch lebih cepat kedaluwarsa (sisa 3) habis dulu, sisa 2 diambil dari batch baru
        $this->assertEquals(0, $batchLama->fresh()->sisa);
        $this->assertEquals(8, $batchBaru->fresh()->sisa);

        $alokasi = AlokasiStokPesanan::query()
            ->whereHas('detailPesanan', fn ($q) => $q->where('pesanan_id', $pesanan->id))
            ->orderBy('id')
            ->get();
        $this->assertCount(2, $alokasi);
        $this->assertEquals(3, $alokasi[0]->jumlah);
        $this->assertEquals(2, $alokasi[1]->jumlah);

        $this->get(route('shop.payment', $pesanan->kode_pesanan))
            ->assertOk()
            ->assertSee($pesanan->kode_pesanan)
            ->assertSee('Dewi Uji');
    }

    public function test_autentikasi_dan_otorisasi_admin_serta_owner(): void
    {
        $admin = $this->makeAdmin();
        $owner = $this->makeOwner();
        $inactive = $this->makeAdmin(false);

        // Guest diarahkan ke halaman masuk admin
        $this->get(route('admin.dashboard'))->assertRedirect(route('admin.login'));
        $this->get(route('owner.report'))->assertRedirect(route('admin.login'));

        // Akun nonaktif ditolak
        $this->post(route('admin.login.submit'), [
            'role' => 'admin',
            'email' => $inactive->email,
            'password' => 'secret123',
        ])->assertSessionHasErrors('email');

        // Role salah ditolak
        $this->post(route('admin.login.submit'), [
            'role' => 'owner',
            'email' => $admin->email,
            'password' => 'secret123',
        ])->assertSessionHasErrors('email');

        // Login owner berhasil dan diarahkan ke rekap, serta tidak boleh akses /admin
        $this->post(route('admin.login.submit'), [
            'role' => 'owner',
            'email' => $owner->email,
            'password' => 'secret123',
        ])->assertRedirect(route('owner.report'));

        $this->get(route('owner.report'))->assertOk();
        $this->get(route('admin.dashboard'))->assertForbidden();

        // Logout
        $this->post(route('admin.logout'))->assertRedirect(route('admin.login'));
        $this->assertGuest();

        // Login admin berhasil dan bisa akses dashboard maupun rekap
        $this->post(route('admin.login.submit'), [
            'role' => 'admin',
            'email' => $admin->email,
            'password' => 'secret123',
        ])->assertRedirect(route('admin.dashboard'));

        $this->get(route('admin.dashboard'))->assertOk();
        $this->get(route('owner.report'))->assertOk();
    }

    public function test_manajemen_produk_admin_crud_dan_upload_foto(): void
    {
        Storage::fake('public');
        $admin = $this->makeAdmin();
        $cat = $this->makeCategory();
        $this->actingAs($admin);

        $this->get(route('admin.products'))->assertOk();

        $pngBinary = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

        // Tambah produk
        $this->post(route('admin.products.store'), [
            'name' => 'Vitamin E 400 IU',
            'category' => $cat->nama_kategori,
            'price' => 125000,
            'description' => 'Antioksidan harian',
            'photo' => UploadedFile::fake()->createWithContent('vite.png', $pngBinary),
        ])->assertRedirect(route('admin.products'));

        $produk = Produk::query()->where('nama_produk', 'Vitamin E 400 IU')->firstOrFail();
        $this->assertNotNull($produk->gambar);
        Storage::disk('public')->assertExists($produk->gambar);

        // Edit produk + ganti foto
        $oldPhoto = $produk->gambar;
        $this->get(route('admin.products', ['edit' => $produk->slug]))
            ->assertOk()
            ->assertSee($produk->imageUrl());

        $this->put(route('admin.products.update', $produk->id), [
            'name' => 'Vitamin E 400 IU Updated',
            'category' => $cat->nama_kategori,
            'price' => 130000,
            'description' => 'Antioksidan updated',
            'photo' => UploadedFile::fake()->createWithContent('vite-new.png', $pngBinary),
        ])->assertRedirect(route('admin.products'));

        $produk->refresh();
        $this->assertEquals('Vitamin E 400 IU Updated', $produk->nama_produk);
        $this->assertEquals(130000.0, (float) $produk->harga);
        $this->assertNotEquals($oldPhoto, $produk->gambar);
        Storage::disk('public')->assertMissing($oldPhoto);
        Storage::disk('public')->assertExists($produk->gambar);

        // Hapus foto produk saat edit
        $replacedPhoto = $produk->gambar;
        $this->put(route('admin.products.update', $produk->id), [
            'name' => 'Vitamin E 400 IU Updated',
            'category' => $cat->nama_kategori,
            'price' => 130000,
            'description' => 'Antioksidan updated',
            'remove_photo' => '1',
        ])->assertRedirect(route('admin.products'));

        $this->assertNull($produk->fresh()->gambar);
        Storage::disk('public')->assertMissing($replacedPhoto);

        // Hapus (soft delete)
        $this->delete(route('admin.products.destroy', $produk->id))
            ->assertRedirect(route('admin.products'));

        $this->assertSoftDeleted('produk', ['id' => $produk->id]);
    }

    public function test_manajemen_stok_prioritas_batch_dan_siklus_pesanan(): void
    {
        $admin = $this->makeAdmin();
        $cat = $this->makeCategory();
        [$produk, $batch1] = $this->makeProductWithBatch($cat, 5, 30, 60000);
        $this->actingAs($admin);

        $this->get(route('admin.stock'))->assertOk();
        $this->get(route('admin.orders'))->assertOk();

        // Catat stok masuk baru dengan kedaluwarsa lebih lama
        $this->post(route('admin.stock.store'), [
            'product_id' => $produk->id,
            'quantity' => 12,
            'received_at' => now()->toDateString(),
            'expires_at' => now()->addDays(200)->toDateString(),
        ])->assertRedirect(route('admin.stock'));

        $batch2 = BatchStok::query()->where('produk_id', $produk->id)->where('id', '!=', $batch1->id)->firstOrFail();
        $this->assertEquals(12, $batch2->sisa);

        // Prioritaskan batch2 agar dijual duluan
        $this->post(route('admin.stock.priority', $batch2->kode_batch))
            ->assertRedirect();

        // Buat pesanan 2 unit -> harus mengambil dari batch2 karena diprioritaskan
        $this->post(route('shop.cart.add'), ['product_id' => $produk->id, 'qty' => 2]);
        $this->post(route('shop.order.store'), [
            'nama' => 'Budi Uji',
            'whatsapp' => '0813-0000-1111',
            'alamat' => 'Gresik',
        ]);

        $pesanan = Pesanan::query()->latest('id')->firstOrFail();
        $this->assertEquals(10, $batch2->fresh()->sisa);
        $this->assertEquals(5, $batch1->fresh()->sisa);

        // Admin tandai bukti tidak valid -> tetap Menunggu pembayaran
        $this->post(route('admin.orders.update', $pesanan->kode_pesanan), ['aksi' => 'tidak_valid'])
            ->assertSessionHas('status');
        $this->assertEquals(Pesanan::STATUS_MENUNGGU, $pesanan->fresh()->status);
        $this->assertEquals(Pembayaran::STATUS_DITOLAK, $pesanan->pembayaran->fresh()->status_verifikasi);

        // Admin verifikasi pembayaran valid -> kirim -> selesai
        $this->post(route('admin.orders.update', $pesanan->kode_pesanan), ['aksi' => 'valid']);
        $this->assertEquals(Pesanan::STATUS_DIBAYAR, $pesanan->fresh()->status);
        $this->assertEquals(Pembayaran::STATUS_VALID, $pesanan->pembayaran->fresh()->status_verifikasi);

        $this->post(route('admin.orders.update', $pesanan->kode_pesanan), ['aksi' => 'kirim']);
        $this->assertEquals(Pesanan::STATUS_DIKIRIM, $pesanan->fresh()->status);

        $this->post(route('admin.orders.update', $pesanan->kode_pesanan), ['aksi' => 'selesai']);
        $this->assertEquals(Pesanan::STATUS_SELESAI, $pesanan->fresh()->status);

        $this->assertGreaterThanOrEqual(4, RiwayatStatusPesanan::query()->where('pesanan_id', $pesanan->id)->count());

        // Cek laporan dan export PDF / Excel oleh owner
        $owner = $this->makeOwner();
        $this->actingAs($owner);

        $this->get(route('owner.report'))
            ->assertOk()
            ->assertSee($produk->nama_produk);

        $pdfRes = $this->get(route('owner.export', 'pdf'))->assertOk();
        $this->assertStringStartsWith('%PDF-1.4', $pdfRes->getContent());

        $xlsxRes = $this->get(route('owner.export', 'excel'))->assertOk();
        $this->assertStringStartsWith('PK', $xlsxRes->getContent());

        Pengaturan::query()->where('kunci', 'prioritized_batches')->delete();
    }

    public function test_pembatalan_pesanan_mengembalikan_stok_dan_command_kedaluwarsa(): void
    {
        $admin = $this->makeAdmin();
        $cat = $this->makeCategory();
        [$produk, $batch] = $this->makeProductWithBatch($cat, 10, 60, 50000);

        $this->post(route('shop.cart.add'), ['product_id' => $produk->id, 'qty' => 4]);
        $this->post(route('shop.order.store'), [
            'nama' => 'Siti Uji',
            'whatsapp' => '0812-1111-2222',
            'alamat' => 'Gresik',
        ]);

        $pesanan = Pesanan::query()->latest('id')->firstOrFail();
        $this->assertEquals(6, $batch->fresh()->sisa);

        // Pembatalan oleh admin mengembalikan stok
        $this->actingAs($admin);
        $this->post(route('admin.orders.update', $pesanan->kode_pesanan), ['aksi' => 'batal'])
            ->assertSessionHas('status');

        $this->assertEquals(Pesanan::STATUS_DIBATALKAN, $pesanan->fresh()->status);
        $this->assertEquals(10, $batch->fresh()->sisa);

        // Uji command pembatalan otomatis pesanan kedaluwarsa
        $this->post(route('shop.cart.add'), ['product_id' => $produk->id, 'qty' => 3]);
        $this->post(route('shop.order.store'), [
            'nama' => 'Rina Uji',
            'whatsapp' => '0812-3333-4444',
            'alamat' => 'Gresik',
        ]);
        $pesanan2 = Pesanan::query()->latest('id')->firstOrFail();
        $this->assertEquals(7, $batch->fresh()->sisa);

        $pesanan2->update(['batas_waktu_bayar' => now()->subMinute()]);
        $this->artisan('pesanan:batalkan-kedaluwarsa')->assertExitCode(0);

        $this->assertEquals(Pesanan::STATUS_DIBATALKAN, $pesanan2->fresh()->status);
        $this->assertEquals(10, $batch->fresh()->sisa);
    }

    public function test_api_endpoints_yang_sudah_ada_tetap_berfungsi(): void
    {
        $cat = $this->makeCategory();
        [$produk] = $this->makeProductWithBatch($cat, 9, 50, 45000);

        $this->getJson('/api/categories')
            ->assertOk()
            ->assertJsonStructure(['message', 'categories']);

        $this->getJson('/api/products')
            ->assertOk()
            ->assertJsonStructure(['message', 'products']);

        $this->getJson('/api/products/' . $produk->id)
            ->assertOk()
            ->assertJsonPath('product.id', $produk->id)
            ->assertJsonPath('product.stok_tersedia', 9);
    }

    public function test_sprint2_keranjang_validasi_stok_update_dan_fallback_whatsapp(): void
    {
        $cat = $this->makeCategory();
        [$prodA] = $this->makeProductWithBatch($cat, 5, 60, 50000);
        [$prodB] = $this->makeProductWithBatch($cat, 4, 60, 25000);

        // Melebihi stok saat tambah ke keranjang ditolak dengan info stok maksimum
        $this->post(route('shop.cart.add'), [
            'product_id' => $prodA->id,
            'qty' => 6,
        ])->assertRedirect()->assertSessionHas('error');

        // Tambah 3 unit, lalu tambah 3 unit lagi (total 6 > 5) harus ditolak
        $this->post(route('shop.cart.add'), [
            'product_id' => $prodA->id,
            'qty' => 3,
        ])->assertRedirect()->assertSessionHas('status');

        $this->post(route('shop.cart.add'), [
            'product_id' => $prodA->id,
            'qty' => 3,
        ])->assertRedirect()->assertSessionHas('error');

        // Tambah produk kedua lalu update jumlah melebihi stok ditolak, update valid berhasil
        $this->post(route('shop.cart.add'), [
            'product_id' => $prodB->id,
            'qty' => 1,
        ])->assertRedirect();

        $this->post(route('shop.cart.update'), [
            'qty' => [$prodA->id => 6, $prodB->id => 2],
        ])->assertRedirect(route('shop.cart'))->assertSessionHas('error');

        $this->post(route('shop.cart.update'), [
            'qty' => [$prodA->id => 4, $prodB->id => 2],
        ])->assertRedirect(route('shop.cart'))->assertSessionHas('status');

        // Total keranjang: (4 * 50.000) + (2 * 25.000) = 250.000
        $this->get(route('shop.cart'))
            ->assertOk()
            ->assertSee('Rp 250.000');

        // Checkout melebihi stok pada payload qty ditolak
        $this->post(route('shop.order.store'), [
            'qty' => [$prodA->id => 9],
            'nama' => 'Pelanggan Uji',
            'whatsapp' => '0812-0000-9999',
            'alamat' => 'Gresik',
        ])->assertRedirect(route('shop.cart'))->assertSessionHas('error');

        // Checkout valid tanpa login -> halaman pembayaran menampilkan rekening, tautan WA, dan fallback nomor penjual
        $res = $this->post(route('shop.order.store'), [
            'qty' => [$prodA->id => 2, $prodB->id => 2],
            'nama' => 'Pelanggan Uji',
            'whatsapp' => '0812-0000-9999',
            'alamat' => 'Jl. Merdeka No. 10',
        ]);

        $pesanan = Pesanan::query()->latest('id')->firstOrFail();
        $res->assertRedirect(route('shop.payment', $pesanan->kode_pesanan));

        $this->get(route('shop.payment', $pesanan->kode_pesanan))
            ->assertOk()
            ->assertSee($pesanan->kode_pesanan)
            ->assertSee('Rp 150.000')
            ->assertSee(config('supplemart.bank.number'))
            ->assertSee('https://wa.me/' . config('supplemart.whatsapp'))
            ->assertSee('+' . config('supplemart.whatsapp'));
    }

    public function test_sprint2_siklus_status_dan_verifikasi_pembayaran_fefo(): void
    {
        $admin = $this->makeAdmin();
        $cat = $this->makeCategory();
        [$produk, $batchLama] = $this->makeProductWithBatch($cat, 2, 20, 40000);
        $batchBaru = BatchStok::query()->create([
            'produk_id' => $produk->id,
            'kode_batch' => 'BT-VRF-' . uniqid(),
            'jumlah_masuk' => 5,
            'sisa' => 5,
            'tanggal_masuk' => now()->toDateString(),
            'tanggal_kedaluwarsa' => now()->addDays(120)->toDateString(),
        ]);

        // Pesanan tanpa alokasi awal (simulasi pesanan menunggu verifikasi langsung)
        $pesanan = Pesanan::query()->create([
            'kode_pesanan' => 'SM-TEST-' . uniqid(),
            'nama_pemesan' => 'Pembeli Verifikasi',
            'no_whatsapp' => '0812-9999-8888',
            'alamat_pengiriman' => 'Surabaya',
            'total_produk' => 160000,
            'ongkos_kirim' => 0,
            'status' => Pesanan::STATUS_MENUNGGU,
            'batas_waktu_bayar' => now()->addHours(24),
        ]);

        DetailPesanan::query()->create([
            'pesanan_id' => $pesanan->id,
            'produk_id' => $produk->id,
            'nama_produk' => $produk->nama_produk,
            'harga_satuan' => 40000,
            'jumlah' => 4,
        ]);

        $this->actingAs($admin);

        // Lompat status (menunggu -> kirim / selesai) harus ditolak
        $this->post(route('admin.orders.update', $pesanan->kode_pesanan), ['aksi' => 'kirim'])
            ->assertSessionHas('error');
        $this->post(route('admin.orders.update', $pesanan->kode_pesanan), ['aksi' => 'selesai'])
            ->assertSessionHas('error');
        $this->assertEquals(Pesanan::STATUS_MENUNGGU, $pesanan->fresh()->status);

        // Verifikasi valid otomatis mengalokasikan FEFO (batchLama 2 habis, batchBaru berkurang 2 -> sisa 3)
        $this->post(route('admin.orders.update', $pesanan->kode_pesanan), ['aksi' => 'valid'])
            ->assertSessionHas('status');
        $this->assertEquals(Pesanan::STATUS_DIBAYAR, $pesanan->fresh()->status);
        $this->assertEquals(0, $batchLama->fresh()->sisa);
        $this->assertEquals(3, $batchBaru->fresh()->sisa);

        // Lompat status dibayar -> selesai tanpa dikirim ditolak
        $this->post(route('admin.orders.update', $pesanan->kode_pesanan), ['aksi' => 'selesai'])
            ->assertSessionHas('error');

        // Pesanan kedua saat stok tidak cukup (butuh 5, tersisa 3) harus ditolak saat verifikasi
        $pesananKurang = Pesanan::query()->create([
            'kode_pesanan' => 'SM-LOW-' . uniqid(),
            'nama_pemesan' => 'Pembeli Kurang',
            'no_whatsapp' => '0812-9999-7777',
            'alamat_pengiriman' => 'Sidoarjo',
            'total_produk' => 200000,
            'ongkos_kirim' => 0,
            'status' => Pesanan::STATUS_MENUNGGU,
            'batas_waktu_bayar' => now()->addHours(24),
        ]);

        DetailPesanan::query()->create([
            'pesanan_id' => $pesananKurang->id,
            'produk_id' => $produk->id,
            'nama_produk' => $produk->nama_produk,
            'harga_satuan' => 40000,
            'jumlah' => 5,
        ]);

        $this->post(route('admin.orders.update', $pesananKurang->kode_pesanan), ['aksi' => 'valid'])
            ->assertSessionHas('error');
        $this->assertEquals(Pesanan::STATUS_MENUNGGU, $pesananKurang->fresh()->status);
        $this->assertEquals(3, $batchBaru->fresh()->sisa);
    }

    public function test_sprint2_penanda_stok_menipis_dan_hampir_kedaluwarsa(): void
    {
        $admin = $this->makeAdmin();
        $cat = $this->makeCategory();

        // Bersihkan/nonaktifkan produk & batch sementara di transaksi test agar kondisi aman bisa diuji terisolasi
        Produk::query()->update(['is_active' => false]);
        BatchStok::query()->update(['sisa' => 0]);

        [$produkAman] = $this->makeProductWithBatch($cat, 30, 200, 50000);
        $this->actingAs($admin);

        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Tidak ada peringatan');

        $this->get(route('admin.stock'))
            ->assertOk()
            ->assertSee('Tidak ada peringatan');

        // Tambahkan produk dengan stok menipis & hampir kedaluwarsa
        [$produkWaspada] = $this->makeProductWithBatch($cat, 4, 20, 50000);

        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee($produkWaspada->nama_produk)
            ->assertSee('20 hari');

        $this->get(route('admin.stock'))
            ->assertOk()
            ->assertSee('Peringatan stok:')
            ->assertSee('20 hari lagi');
    }

    public function test_admin_dapat_mengubah_pengaturan_toko_dan_no_whatsapp_penjual(): void
    {
        $admin = $this->makeAdmin();
        $owner = $this->makeOwner();

        // Owner tidak boleh mengakses halaman pengaturan admin
        $this->actingAs($owner);
        $this->get(route('admin.settings'))->assertForbidden();

        // Admin dapat membuka dan memperbarui pengaturan toko
        $this->actingAs($admin);
        $this->get(route('admin.settings'))->assertOk();

        $this->put(route('admin.settings.update'), [
            'nama_toko' => 'Alrisha Care Test',
            'alamat_toko' => 'Jl. Raya Gresik No. 1',
            'no_whatsapp' => '0812-9876-5432',
            'bank_nama' => 'Mandiri',
            'bank_rekening' => '9876543210',
            'bank_atas_nama' => 'Alrisha Test',
        ])->assertRedirect(route('admin.settings'))->assertSessionHas('status');

        $this->assertEquals('6281298765432', Pengaturan::getValue('no_whatsapp'));
        $this->assertEquals('Mandiri', Pengaturan::getValue('bank_nama'));
        $this->assertEquals('9876543210', Pengaturan::getValue('bank_rekening'));
    }

    public function test_tambah_produk_dengan_harga_genap_dan_stok_awal(): void
    {
        $admin = $this->makeAdmin();
        $cat = $this->makeCategory();
        $this->actingAs($admin);

        $this->post(route('admin.products.store'), [
            'name' => 'Vitamin K2 D3',
            'category' => $cat->nama_kategori,
            'price' => 100000,
            'description' => 'Produk dengan stok awal',
            'initial_stock' => 25,
            'initial_expires_at' => now()->addDays(180)->toDateString(),
        ])->assertRedirect(route('admin.products'))->assertSessionHas('status');

        $produk = Produk::query()->where('nama_produk', 'Vitamin K2 D3')->firstOrFail();
        $this->assertEquals(100000.0, (float) $produk->harga);
        $this->assertEquals(25, $produk->availableStock());
    }
}
