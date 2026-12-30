<?php

namespace App\Ai;

/** Menolak keluaran model yang memuat sesuatu di luar angka masukan. Salah tolak aman: jatuh ke kalimat baku. */
class PemeriksaNarasi
{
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

    /**
     * Angka di dalam judul hanya sah sebagai bagian dari judul yang dikutip utuh.
     * Judul tanpa huruf tidak dihitung: tidak bisa dibedakan dari angka biasa.
     *
     * @param  array<string>  $judul
     */
    private function tanpaJudul(string $teks, array $judul): string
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
    private function angka(string $teks): array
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
