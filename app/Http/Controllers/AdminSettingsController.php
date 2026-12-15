<?php

namespace App\Http\Controllers;

use App\Models\Pengaturan;
use App\Support\Fmt;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdminSettingsController extends Controller
{
    public function index(): View
    {
        $settings = [
            'nama_toko' => (string) Pengaturan::getValue('nama_toko', config('supplemart.name')),
            'alamat_toko' => (string) Pengaturan::getValue('alamat_toko', config('supplemart.address')),
            'no_whatsapp' => (string) Pengaturan::getValue('no_whatsapp', config('supplemart.whatsapp')),
            'bank_nama' => (string) Pengaturan::getValue('bank_nama', config('supplemart.bank.name')),
            'bank_rekening' => (string) Pengaturan::getValue('bank_rekening', config('supplemart.bank.number')),
            'bank_atas_nama' => (string) Pengaturan::getValue('bank_atas_nama', config('supplemart.bank.holder')),
        ];

        return view('admin.settings', compact('settings'));
    }

    public function update(Request $r): RedirectResponse
    {
        $data = $r->validate([
            'nama_toko' => ['required', 'string', 'max:120'],
            'alamat_toko' => ['required', 'string', 'max:250'],
            'no_whatsapp' => ['required', 'regex:/^(\+62|62|0)8[0-9\-\s]{7,14}$/'],
            'bank_nama' => ['required', 'string', 'max:50'],
            'bank_rekening' => ['required', 'string', 'max:50'],
            'bank_atas_nama' => ['required', 'string', 'max:120'],
        ], [
            'nama_toko.required' => 'Nama toko wajib diisi.',
            'alamat_toko.required' => 'Alamat toko wajib diisi.',
            'no_whatsapp.required' => 'Nomor WhatsApp penjual wajib diisi.',
            'no_whatsapp.regex' => 'Gunakan nomor WhatsApp Indonesia yang valid, misalnya 0812-3456-7890 atau 6281234567890.',
            'bank_nama.required' => 'Nama bank wajib diisi.',
            'bank_rekening.required' => 'Nomor rekening wajib diisi.',
            'bank_atas_nama.required' => 'Nama pemilik rekening wajib diisi.',
        ]);

        $entries = [
            'nama_toko' => [trim($data['nama_toko']), 'Nama toko yang tampil di halaman pelanggan'],
            'alamat_toko' => [trim($data['alamat_toko']), 'Alamat toko'],
            'no_whatsapp' => [Fmt::waNumber($data['no_whatsapp']), 'Nomor WhatsApp konfirmasi pembayaran'],
            'bank_nama' => [trim($data['bank_nama']), 'Nama bank rekening toko'],
            'bank_rekening' => [trim($data['bank_rekening']), 'Nomor rekening transfer'],
            'bank_atas_nama' => [trim($data['bank_atas_nama']), 'Nama pemilik rekening'],
        ];

        foreach ($entries as $key => [$value, $note]) {
            Pengaturan::setValue($key, $value, $note);
        }

        return redirect()
            ->route('admin.settings')
            ->with('status', 'Pengaturan toko dan nomor WhatsApp penjual berhasil disimpan.');
    }
}
