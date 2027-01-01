<?php

namespace App\Http\Controllers\Episode\Helper;

use RuntimeException;

/** Penolakan yang punya kode sendiri di kontrak. */
class GalatDraf extends RuntimeException
{
    private const DAFTAR = [
        'bahan_kurang' => [422, 'Tulis catatan minimal 30 huruf atau tempel transkrip.'],
        'kuota_habis' => [429, 'Kuota pesan Anda sudah habis. Coba lagi sesudah kuota diperbarui.'],
        'batas_biaya' => [503, 'Batas biaya bulan ini tercapai. Draf tersedia lagi bulan depan.'],
        'ai_tidak_tersedia' => [503, 'Asisten sedang tidak tersedia. Coba lagi nanti.'],
        'draf_gagal' => [503, 'Draf tidak berhasil dibuat. Coba lagi.'],
    ];

    public readonly int $status;

    public readonly string $pesan;

    public function __construct(public readonly string $kode)
    {
        [$this->status, $this->pesan] = self::DAFTAR[$kode];

        parent::__construct($kode);
    }
}
