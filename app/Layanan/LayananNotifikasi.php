<?php

namespace App\Layanan;

use App\Isolasi\PenggunaAktif;
use App\Models\Notifikasi;

/**
 * Semua method bekerja atas pengguna aktif.
 */
class LayananNotifikasi
{
    public function __construct(private readonly PenggunaAktif $pengguna) {}

    /**
     * true hanya bila notifikasi dengan kunci ini baru dibuat.
     *
     * @param  array<string, int|string|bool>  $data
     */
    public function buat(string $jenis, string $kunci, array $data, ?int $kanalId = null): bool
    {
        return Notifikasi::query()->insertOrIgnore([
            'user_id' => $this->pengguna->id(),
            'kanal_id' => $kanalId,
            'jenis' => $jenis,
            'data' => json_encode($data, JSON_THROW_ON_ERROR),
            'kunci_dedup' => $kunci,
            'dibuat_pada' => now(),
        ]) === 1;
    }
}
