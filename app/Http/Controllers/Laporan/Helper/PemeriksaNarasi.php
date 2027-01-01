<?php

namespace App\Http\Controllers\Laporan\Helper;

use App\Ai\PembacaAngka;

/** Menolak keluaran model yang memuat sesuatu di luar angka masukan. Salah tolak aman: jatuh ke kalimat baku. */
class PemeriksaNarasi
{
    use PembacaAngka;

    private const MAKS_HURUF = 800;

    private const TERLARANG = [
        '/%|persen/iu',
        // Perbandingan dan metrik turunan; "ambah" dan "urang" juga menangkap "menambah" dan "mengurangi".
        '/naik|turun|ningkat|nurun|lipat|rata[\s-]*rata|lonjak|anjlok|tumbuh|merosot/iu',
        '/ambah|urang|banding|selisih|lampau|lebih/iu',
        // Bilangan dan pengali yang ditulis dengan kata tidak bisa dicocokkan dengan masukan.
        '/\b(?:ke|ber|se)?(?:dua|tiga|empat|lima|enam|tujuh|delapan|sembilan)(?:nya|an)?\b/iu',
        '/(?:belas|puluh|ratus|ribu|juta|miliar)(?:an|nya)?\b/iu',
        '/separuh|setengah|\b(?:ber|se|dikali|mengali)?kali(?:nya|an|kan)?\b/iu',
        // Tautan, domain apa pun (angka 3.416 tidak kena), gambar, dan markup.
        '/https?:|www\.|\]\s*\(|!\[|<|[\p{L}\p{N}-]\.(?:\p{L}{2,}|xn--)/iu',
        // Singkatan pengali di belakang angka mengubah nilainya.
        '/\d\s*(?:rb|jt|k)\b/iu',
    ];

    /** $masukan adalah JSON yang dikirim ke model. */
    public function lolos(string $teks, string $masukan): bool
    {
        if ($teks === '' || mb_strlen($teks) > self::MAKS_HURUF) {
            return false;
        }

        foreach (self::TERLARANG as $pola) {
            if (preg_match($pola, $teks) !== 0) {
                return false;
            }
        }

        $data = json_decode($masukan, true);

        if (! is_array($data)) {
            return false;
        }

        $judul = array_filter((array) ($data['video_terbit'] ?? []), 'is_string');
        unset($data['video_terbit']);

        return array_diff(
            $this->angka($this->tanpaJudul($teks, $judul)),
            $this->angka(json_encode($data, JSON_THROW_ON_ERROR)),
        ) === [];
    }
}
