<?php

namespace App\Http\Controllers\Umum\Helper;

use Carbon\CarbonImmutable;

/** Tanggal untuk dibaca pengguna (email, judul tabel). Data API tetap Y-m-d. */
final class Tanggal
{
    public static function indonesia(string $tanggal): string
    {
        return CarbonImmutable::parse($tanggal)->settings(['locale' => 'id'])->translatedFormat('j F Y');
    }
}
