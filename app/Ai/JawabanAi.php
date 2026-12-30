<?php

namespace App\Ai;

final readonly class JawabanAi
{
    public function __construct(
        public string $teks,
        public ?string $stopReason,
        public int $tokenMasuk,
        public int $tokenKeluar,
        public int $tokenCacheTulis = 0,
        public int $tokenCacheBaca = 0,
    ) {}
}
