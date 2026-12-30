<?php

namespace App\Google;

use RuntimeException;

/**
 * Sengaja hanya membawa langkah, status, dan kode galat: tanpa token atau isi jawaban,
 * dan tanpa pengecualian asal (yang memuat permintaannya).
 */
class GalatGoogle extends RuntimeException
{
    public function __construct(
        public readonly string $langkah,
        public readonly int $status = 0,
        public readonly ?string $kodeGoogle = null,
    ) {
        parent::__construct("Google gagal pada {$langkah} (status {$status}, kode ".($kodeGoogle ?? '-').').');
    }
}
