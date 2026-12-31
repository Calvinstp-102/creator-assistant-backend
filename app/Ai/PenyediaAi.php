<?php

namespace App\Ai;

interface PenyediaAi
{
    /** false bila belum dikonfigurasi: jangan memesan biaya atau memanggil. */
    public function siap(): bool;

    /**
     * @param  int|null  $maksToken  null = ai.maks_token
     *
     * @throws GalatAi
     */
    public function hasilkan(string $sistem, string $isi, ?int $maksToken = null): JawabanAi;

    /**
     * Satu panggilan dalam loop alat; loop dan alatnya dijalankan pemanggil.
     *
     * @param  list<array<string, mixed>>  $pesan
     * @param  list<array<string, mixed>>  $alat
     * @param  int|null  $maksToken  null = ai.maks_token
     *
     * @throws GalatAi
     */
    public function putaran(string $sistem, array $pesan, array $alat, ?int $maksToken = null): PutaranAi;
}
