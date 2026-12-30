<?php

namespace App\Ai;

/** Cara membaca angka dan judul yang sama untuk semua pemeriksa keluaran model. */
trait PembacaAngka
{
    /**
     * Angka di dalam judul hanya sah sebagai bagian dari judul yang dikutip utuh.
     * Judul tanpa huruf tidak dihitung: tidak bisa dibedakan dari angka biasa.
     *
     * @param  array<string>  $judul
     */
    protected function tanpaJudul(string $teks, array $judul): string
    {
        // Terpanjang dulu: judul pendek bisa menjadi bagian judul lain.
        usort($judul, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));

        foreach ($judul as $j) {
            if (preg_match('/\p{L}/u', $j) === 1) {
                $pola = '/(?<![\p{L}\p{N}])'.preg_quote($j, '/').'(?![\p{L}\p{N}]|[.,]\d)/iu';
                $teks = (string) preg_replace($pola, ' | ', $teks);
            }
        }

        return $teks;
    }

    /**
     * Format id-ID: titik pemisah ribuan, koma desimal.
     *
     * @return list<string>
     */
    protected function angka(string $teks): array
    {
        preg_match_all('/\d+(?:[.,]\d+)*/', $teks, $cocok);

        return array_map(function (string $a): string {
            if (preg_match('/^\d{1,3}(\.\d{3})+$/', $a) === 1) {
                $a = str_replace('.', '', $a);
            }

            return ctype_digit($a) ? (ltrim($a, '0') ?: '0') : $a;
        }, $cocok[0]);
    }
}
