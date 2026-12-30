<?php

namespace App\Ai;

/** Satu panggilan model dalam loop alat. */
final readonly class PutaranAi
{
    /**
     * @param  array<mixed>  $isi  blok balasan apa adanya (termasuk thinking), untuk dikirim balik
     * @param  list<array{id: string, nama: string, input: array<mixed>}>  $panggilan
     */
    public function __construct(
        public JawabanAi $jawaban,
        public array $isi,
        public array $panggilan = [],
    ) {}
}
