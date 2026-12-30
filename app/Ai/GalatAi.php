<?php

namespace App\Ai;

use RuntimeException;

/** Tanpa pesan atau sebab asli: keduanya bisa memuat isi permintaan. */
class GalatAi extends RuntimeException
{
    public function __construct(
        public readonly bool $mungkinTertagih,
        string $jenis,
        public readonly bool $belumTerkirim = false,
    ) {
        parent::__construct("Panggilan model gagal: {$jenis}");
    }
}
