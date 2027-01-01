<?php

namespace App\Http\Controllers\Rencana\Helper;

use RuntimeException;

/** Penolakan yang punya kode sendiri di kontrak. */
class GalatRencana extends RuntimeException
{
    private const DAFTAR = [
        'sudah_disetujui' => [422, 'Rencana minggu itu sudah disetujui.'],
        'minggu_penuh' => [422, 'Minggu depan sudah terisi sesuai target.'],
        'kuota_habis' => [429, 'Usul untuk minggu itu sudah dibuat sebanyak batasnya.'],
        'batas_biaya' => [503, 'Batas biaya bulan ini tercapai. Usul tersedia lagi bulan depan.'],
        'ai_tidak_tersedia' => [503, 'Asisten sedang tidak tersedia. Coba lagi nanti.'],
        'usul_gagal' => [503, 'Usul tidak berhasil dibuat. Coba lagi.'],
    ];

    public readonly int $status;

    public readonly string $pesan;

    public function __construct(public readonly string $kode)
    {
        [$this->status, $this->pesan] = self::DAFTAR[$kode];

        parent::__construct($kode);
    }
}
