@extends('layouts.admin')
@section('eyebrow', 'Konfigurasi toko')
@section('title', 'Pengaturan toko')

@section('content')
@php $card = 'rounded-2xl border border-ink/10 bg-white p-5 sm:p-6'; @endphp

<div class="grid items-start gap-6 xl:grid-cols-[1fr_360px]">
    <section class="{{ $card }}">
        <form method="POST" action="{{ route('admin.settings.update') }}" class="space-y-6">
            @csrf
            @method('PUT')

            <div>
                <h2 class="text-[22px] font-extrabold tracking-tight">Identitas & WhatsApp penjual</h2>
                <p class="text-sm text-ink/70">Nomor WhatsApp penjual menjadi tujuan pesan otomatis ketika pelanggan mengirim bukti transfer.</p>
                <div class="mt-4 space-y-4">
                    <x-input label="Nama toko" name="nama_toko" :value="$settings['nama_toko']" required />
                    <x-input label="Alamat toko" name="alamat_toko" :value="$settings['alamat_toko']" required />
                    <x-input
                        label="Nomor WhatsApp penjual"
                        name="no_whatsapp"
                        type="tel"
                        inputmode="tel"
                        placeholder="0812-3456-7890"
                        hint="Boleh ditulis 0812... atau 62812...; otomatis disimpan dalam format 628..."
                        :value="$settings['no_whatsapp']"
                        required
                    />
                </div>
            </div>

            <div class="border-t border-ink/10 pt-6">
                <h2 class="text-[22px] font-extrabold tracking-tight">Rekening transfer toko</h2>
                <p class="text-sm text-ink/70">Ditampilkan di halaman pembayaran setelah pelanggan membuat pesanan.</p>
                <div class="mt-4 space-y-4">
                    <x-input label="Nama bank" name="bank_nama" :value="$settings['bank_nama']" placeholder="BCA" required />
                    <x-input label="Nomor rekening" name="bank_rekening" :value="$settings['bank_rekening']" inputmode="numeric" required />
                    <x-input label="Atas nama rekening" name="bank_atas_nama" :value="$settings['bank_atas_nama']" required />
                </div>
            </div>

            <div class="flex flex-wrap gap-3">
                <x-button>Simpan pengaturan</x-button>
                <x-button variant="outline" :href="route('admin.dashboard')">Kembali ke dashboard</x-button>
            </div>
        </form>
    </section>

    <aside class="{{ $card }}">
        <h2 class="text-[22px] font-extrabold tracking-tight">Pratinjau di halaman bayar</h2>
        <p class="mt-1 text-sm text-ink/70">Data di bawah ini langsung aktif untuk pesanan baru maupun yang dibuka ulang.</p>

        <dl class="mt-4 overflow-hidden rounded-xl border border-ink/10 text-sm">
            <div class="flex gap-3 border-b border-ink/10 px-4 py-3">
                <dt class="w-28 shrink-0 text-ink/70">Bank</dt>
                <dd class="font-bold">{{ $settings['bank_nama'] }}</dd>
            </div>
            <div class="flex gap-3 border-b border-ink/10 px-4 py-3">
                <dt class="w-28 shrink-0 text-ink/70">Rekening</dt>
                <dd class="font-extrabold">{{ $settings['bank_rekening'] }}</dd>
            </div>
            <div class="flex gap-3 border-b border-ink/10 px-4 py-3">
                <dt class="w-28 shrink-0 text-ink/70">Atas nama</dt>
                <dd class="font-bold">{{ $settings['bank_atas_nama'] }}</dd>
            </div>
            <div class="flex gap-3 bg-mint/50 px-4 py-3">
                <dt class="w-28 shrink-0 text-ink/70">WA penjual</dt>
                <dd class="font-extrabold">+{{ $settings['no_whatsapp'] }}</dd>
            </div>
        </dl>

        <p class="mt-4 text-xs text-ink/70">Tautan WhatsApp pelanggan akan mengarah ke <span class="font-mono font-semibold text-ink">https://wa.me/{{ $settings['no_whatsapp'] }}</span>.</p>
    </aside>
</div>
@endsection
