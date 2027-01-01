<?php

namespace App\Http\Controllers\Laporan\Helper;

use App\Http\Controllers\Umum\Helper\KunciInduk;
use App\Isolasi\PenggunaAktif;
use App\Models\Laporan\Notifikasi;
use Illuminate\Support\Facades\DB;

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
        return DB::transaction(function () use ($jenis, $kunci, $data, $kanalId): bool {
            // Akun atau kanalnya bisa sudah dihapus.
            if (! KunciInduk::akun($this->pengguna->id()) || ($kanalId !== null && ! KunciInduk::kanal($kanalId))) {
                return false;
            }

            return Notifikasi::query()->insertOrIgnore([
                'user_id' => $this->pengguna->id(),
                'kanal_id' => $kanalId,
                'jenis' => $jenis,
                'data' => json_encode($data, JSON_THROW_ON_ERROR),
                'kunci_dedup' => $kunci,
                'dibuat_pada' => now(),
            ]) === 1;
        });
    }
}
