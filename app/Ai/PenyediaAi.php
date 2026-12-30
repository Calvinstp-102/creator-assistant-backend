<?php

namespace App\Ai;

interface PenyediaAi
{
    /** false bila belum dikonfigurasi: jangan memesan biaya atau memanggil. */
    public function siap(): bool;

    /**
     * @throws GalatAi
     */
    public function hasilkan(string $sistem, string $isi): JawabanAi;
}
