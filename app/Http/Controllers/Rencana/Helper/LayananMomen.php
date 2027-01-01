<?php

namespace App\Http\Controllers\Rencana\Helper;

/**
 * Daftar hari besar dari config/momen.php. Data umum, bukan milik pengguna.
 */
class LayananMomen
{
    /**
     * @return list<array{nama: string, tanggal: string, perkiraan: bool}>
     */
    public static function semua(): array
    {
        /** @var list<array{nama: string, tanggal: string, perkiraan: bool}> $daftar */
        $daftar = config('momen.daftar');

        return $daftar;
    }

    /**
     * @param  string  $bulan  format Y-m
     * @return list<array{nama: string, tanggal: string, perkiraan: bool}>
     */
    public static function bulan(string $bulan): array
    {
        return array_values(array_filter(self::semua(), fn (array $m): bool => str_starts_with($m['tanggal'], "{$bulan}-")));
    }
}
