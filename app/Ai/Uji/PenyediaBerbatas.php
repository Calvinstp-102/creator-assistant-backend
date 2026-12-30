<?php

namespace App\Ai\Uji;

use App\Ai\BukuBiaya;
use App\Ai\GalatAi;
use App\Ai\JawabanAi;
use App\Ai\PenyediaAi;
use App\Ai\PutaranAi;

/** Penghitung biaya dan token uji model; menolak panggilan yang bisa melewati batas. */
class PenyediaBerbatas implements PenyediaAi
{
    public int $biaya = 0;

    public int $tokenMasuk = 0;

    public int $tokenKeluar = 0;

    public bool $habis = false;

    public function __construct(
        private readonly PenyediaAi $asli,
        private readonly BukuBiaya $buku,
        private readonly int $batas,
    ) {}

    public function siap(): bool
    {
        return $this->asli->siap();
    }

    public function hasilkan(string $sistem, string $isi): JawabanAi
    {
        return $this->putaran($sistem, [['role' => 'user', 'content' => $isi]], [])->jawaban;
    }

    public function putaran(string $sistem, array $pesan, array $alat): PutaranAi
    {
        $maksimum = $this->buku->biayaMaksimum($sistem, json_encode([$pesan, $alat], JSON_THROW_ON_ERROR));

        if ($this->biaya + $maksimum > $this->batas) {
            $this->habis = true;

            throw new BatasUjiTercapai;
        }

        try {
            $hasil = $this->asli->putaran($sistem, $pesan, $alat);
        } catch (GalatAi $e) {
            $this->biaya += $e->mungkinTertagih ? $maksimum : 0;

            throw $e;
        }

        $this->biaya += $this->buku->biayaNyata($hasil->jawaban);
        $this->tokenMasuk += $hasil->jawaban->tokenMasuk + $hasil->jawaban->tokenCacheTulis + $hasil->jawaban->tokenCacheBaca;
        $this->tokenKeluar += $hasil->jawaban->tokenKeluar;

        return $hasil;
    }
}
