<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Pesanan extends Model
{
    public const STATUS_MENUNGGU = 'Menunggu pembayaran';
    public const STATUS_DIBAYAR = 'Dibayar';
    public const STATUS_DIKIRIM = 'Dikirim';
    public const STATUS_SELESAI = 'Selesai';
    public const STATUS_DIBATALKAN = 'Dibatalkan';

    public const KEY_MENUNGGU = 'menunggu';
    public const KEY_DIBAYAR = 'dibayar';
    public const KEY_DIKIRIM = 'dikirim';
    public const KEY_SELESAI = 'selesai';
    public const KEY_DIBATALKAN = 'dibatalkan';

    protected $table = 'pesanan';

    protected $fillable = [
        'kode_pesanan',
        'nama_pemesan',
        'no_whatsapp',
        'alamat_pengiriman',
        'catatan_pembeli',
        'total_produk',
        'ongkos_kirim',
        'status',
        'batas_waktu_bayar',
        'dibayar_at',
        'dikirim_at',
        'selesai_at',
        'dibatalkan_at',
        'alasan_pembatalan',
        'diproses_oleh',
    ];

    protected function casts(): array
    {
        return [
            'total_produk' => 'decimal:2',
            'ongkos_kirim' => 'decimal:2',
            'total' => 'decimal:2',
            'batas_waktu_bayar' => 'datetime',
            'dibayar_at' => 'datetime',
            'dikirim_at' => 'datetime',
            'selesai_at' => 'datetime',
            'dibatalkan_at' => 'datetime',
        ];
    }

    public function details(): HasMany
    {
        return $this->hasMany(DetailPesanan::class, 'pesanan_id');
    }

    public function pembayaran(): HasOne
    {
        return $this->hasOne(Pembayaran::class, 'pesanan_id');
    }

    public function riwayatStatus(): HasMany
    {
        return $this->hasMany(RiwayatStatusPesanan::class, 'pesanan_id');
    }

    public function pemroses(): BelongsTo
    {
        return $this->belongsTo(User::class, 'diproses_oleh');
    }

    public static function keyFromStatus(string $status): string
    {
        return match ($status) {
            self::STATUS_MENUNGGU => self::KEY_MENUNGGU,
            self::STATUS_DIBAYAR => self::KEY_DIBAYAR,
            self::STATUS_DIKIRIM => self::KEY_DIKIRIM,
            self::STATUS_SELESAI => self::KEY_SELESAI,
            self::STATUS_DIBATALKAN => self::KEY_DIBATALKAN,
            default => self::KEY_MENUNGGU,
        };
    }

    public static function statusFromKey(?string $key): ?string
    {
        return match ($key) {
            self::KEY_MENUNGGU => self::STATUS_MENUNGGU,
            self::KEY_DIBAYAR => self::STATUS_DIBAYAR,
            self::KEY_DIKIRIM => self::STATUS_DIKIRIM,
            self::KEY_SELESAI => self::STATUS_SELESAI,
            self::KEY_DIBATALKAN => self::STATUS_DIBATALKAN,
            default => null,
        };
    }

    public function statusKey(): string
    {
        return self::keyFromStatus($this->status);
    }

    public function recordStatusHistory(?string $oldStatus, string $newStatus, ?int $changedBy, string $note): RiwayatStatusPesanan
    {
        return RiwayatStatusPesanan::query()->create([
            'pesanan_id' => $this->id,
            'status_lama' => $oldStatus,
            'status_baru' => $newStatus,
            'diubah_oleh' => $changedBy,
            'catatan' => $note,
        ]);
    }

    public function recordPaymentVerification(
        string $verificationStatus,
        ?int $verifierId = null,
        ?string $note = null,
        bool $markVerifiedAt = true,
    ): Pembayaran {
        return Pembayaran::query()->updateOrCreate(
            ['pesanan_id' => $this->id],
            [
                'jumlah_transfer' => max(1, (float) $this->total_produk),
                'metode' => Pembayaran::METHOD_BANK_TRANSFER,
                'status_verifikasi' => $verificationStatus,
                'catatan_verifikasi' => $note,
                'diverifikasi_oleh' => $verifierId,
                'diverifikasi_at' => $markVerifiedAt ? now() : null,
            ]
        );
    }
}
