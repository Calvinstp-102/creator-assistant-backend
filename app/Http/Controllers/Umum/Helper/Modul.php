<?php

namespace App\Http\Controllers\Umum\Helper;

class Modul
{
    /** Nama yang tidak dikenal dianggap mati. */
    public static function aktif(string $nama): bool
    {
        return match ($nama) {
            'akun', 'kanal' => true,
            'episode' => (bool) config('modul.episode') && (bool) config('modul.rencana'),
            default => (bool) config("modul.{$nama}"),
        };
    }
}
