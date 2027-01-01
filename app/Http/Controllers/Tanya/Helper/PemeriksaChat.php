<?php

namespace App\Http\Controllers\Tanya\Helper;

use App\Ai\PembacaAngka;

/**
 * Pemeriksa jawaban chat: tiap angka (digit atau kata) harus ada di hasil alat atau pertanyaan.
 * Salah tolak aman: jatuh ke pesan baku beserta data mentah.
 */
class PemeriksaChat
{
    use PembacaAngka;

    private const MAKS_HURUF = 2000;

    /** Judul lebih pendek tidak dikecualikan dari kata terlarang: judul "Naik" tidak perlu meloloskan "naik". */
    private const HURUF_JUDUL_DIKECUALIKAN = 12;

    /** Diperiksa pada seluruh teks, termasuk judul yang dikutip. */
    private const TAUTAN = '/https?:|www\.|\]\s*\(|!\[|<|[\p{L}\p{N}-]\.(?:\p{L}{2,}|xn--)/iu';

    /** Diperiksa di luar judul yang dikutip. */
    private const TERLARANG = [
        '/%|‰|persen/iu',
        '/naik|turun|nurun|lipat|lonjak|anjlok|merosot|ningkat(?!kan)/iu',
        '/tumbuh|roket|lesat|lejit|(?:s|ny)usut|membaik|memburuk|jatuh|dobel|selisih/iu',
        '/bertambah|berkurang|pertambahan|pengurangan/iu',
        '/rata[\s-]*rata|rerata/iu',
        '/(?:lebih|makin)\s+(?:banyak|sedikit|tinggi|rendah|besar|kecil|ramai|sepi)/iu',
        // Pecahan dan besaran kira-kira tidak bisa dicocokkan dengan data.
        // "seper" hanya diikuti bilangan: "seperti" dan "seperlunya" bukan pecahan.
        '/separuh|setengah|seper(?:dua|tiga|empat|lima|enam|tujuh|delapan|sembilan|se\p{L}+)|lusin|(?:belas|puluh|ratus|ribu|juta|miliar|triliun)an\b/iu',
        '/(?:ber|ter)(?:puluh|ratus|ribu|juta|miliar|triliun)/iu',
        // Singkatan pengali mengubah nilai angka, atau menyebut besaran tanpa angka.
        '/(?:[0-9]\s*(?:rb|jt|k)|\b(?:rb|jt))\b/iu',
        // Digit non-ASCII dan pecahan ("５０００", "½") tidak bisa dicocokkan.
        '/(?![0-9])\p{N}/u',
    ];

    /**
     * Sebutan pilihan periode ("7, 28, atau 90 hari") bukan klaim data. "7 hari lalu" tetap klaim.
     * Sumber angkanya RingkasanPeriode::PERIODE.
     */
    private const SEBUTAN_PERIODE = '/(?<![0-9]|[0-9][.,])(?:(?:7|28|90)(?:\s*,\s*(?:(?:atau|dan)\s+)?|\s+(?:atau|dan)\s+))*(?:7|28|90)[\s-]+hari\b(?!\s+(?:yang\s+)?(?:lalu|lagi|kemudian))/iu';

    private const SATUAN = [
        'nol' => 0, 'satu' => 1, 'dua' => 2, 'tiga' => 3, 'empat' => 4, 'lima' => 5,
        'enam' => 6, 'tujuh' => 7, 'delapan' => 8, 'sembilan' => 9,
    ];

    private const BESAR = ['ribu' => 1_000, 'juta' => 1_000_000, 'miliar' => 1_000_000_000, 'triliun' => 1_000_000_000_000];

    private const BULAN = [
        'januari' => 1, 'februari' => 2, 'maret' => 3, 'april' => 4, 'mei' => 5, 'juni' => 6, 'juli' => 7,
        'agustus' => 8, 'september' => 9, 'oktober' => 10, 'november' => 11, 'desember' => 12,
        'jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'jun' => 6, 'jul' => 7,
        'agu' => 8, 'agt' => 8, 'sep' => 9, 'okt' => 10, 'nov' => 11, 'des' => 12,
    ];

    /**
     * @param  list<array<string, mixed>>  $hasilAlat
     * @param  array<string>  $judul  judul yang muncul di hasil alat
     * @return string|null alasan penolakan; null berarti lolos
     */
    public function alasan(string $teks, array $hasilAlat, array $judul, string $pertanyaan): ?string
    {
        if ($teks === '') {
            return 'jawaban kosong';
        }

        if (mb_strlen($teks) > self::MAKS_HURUF) {
            return 'jawaban terlalu panjang';
        }

        if (preg_match(self::TAUTAN, $teks, $cocok) !== 0) {
            return 'tautan, gambar, atau markup';
        }

        $panjang = array_filter($judul, fn (string $j) => mb_strlen($j) >= self::HURUF_JUDUL_DIKECUALIKAN);
        $luar = $this->tanpaKutipanJudul($teks, $panjang);

        foreach (self::TERLARANG as $pola) {
            if (preg_match($pola, $luar, $cocok) !== 0) {
                return 'kata terlarang: '.($cocok[0] ?? '');
            }
        }

        [$isi, $tanggal] = $this->pisahTanggal($this->tanpaNomorDaftar($this->tanpaKutipanJudul($teks, $judul)));
        $tanpaBilangan = [];
        $klaim = $this->klaim((string) preg_replace(self::SEBUTAN_PERIODE, ' | ', $isi), $tanpaBilangan);

        if ($tanpaBilangan !== []) {
            return 'besaran tanpa bilangan: '.implode(', ', array_unique($tanpaBilangan));
        }

        [$angkaSah, $tanggalSah] = $this->sumber($hasilAlat, $pertanyaan);
        $asing = array_diff($klaim, $angkaSah);

        if ($asing !== []) {
            return 'angka tidak ada di data: '.implode(', ', array_unique($asing));
        }

        $asing = array_diff($tanggal, $tanggalSah);

        return $asing === [] ? null : 'tanggal tidak ada di data: '.implode(', ', array_unique($asing));
    }

    /**
     * Semua angka yang disebut teks, digit maupun kata. Dipakai juga PemeriksaDraf.
     *
     * @param  list<string>  $tanpaBilangan  diisi kata pengali yang tidak didahului bilangan
     * @return list<string>
     */
    public function angkaDisebut(string $teks, array &$tanpaBilangan = []): array
    {
        return $this->klaim($teks, $tanpaBilangan);
    }

    /**
     * Judul hanya dikecualikan bila diapit tanda kutip: tanpa kutip, isinya tidak bisa dibedakan dari klaim.
     *
     * @param  array<string>  $judul
     */
    private function tanpaKutipanJudul(string $teks, array $judul): string
    {
        foreach ($judul as $j) {
            if (preg_match('/\p{L}/u', $j) === 1) {
                $pola = '/(?<![\p{L}\p{N}])["\'“‘«]'.preg_quote($j, '/').'[.,!?]?["\'”’»](?![\p{L}\p{N}])/iu';
                $teks = (string) preg_replace($pola, ' | ', $teks);
            }
        }

        return $teks;
    }

    /** Nomor urut daftar di awal baris bukan klaim angka, asalkan berurutan dari 1. */
    private function tanpaNomorDaftar(string $teks): string
    {
        $berikut = 1;

        return (string) preg_replace_callback('/^[ \t]*([0-9]{1,2})[.)][ \t]+/m', function (array $c) use (&$berikut): string {
            if ((int) $c[1] !== $berikut) {
                return $c[0];
            }

            $berikut++;

            return '';
        }, $teks);
    }

    /**
     * Tanggal dicocokkan utuh; pecahannya bukan angka yang boleh disebut sendiri.
     * Tiap tanggal menjadi "Y-m-d", "m-d" (tanpa tahun), "Y-m", atau "Y".
     *
     * @return array{string, list<string>} teks tanpa tanggal, lalu tanggalnya
     */
    private function pisahTanggal(string $teks): array
    {
        $bulan = implode('|', array_keys(self::BULAN));
        $pola = '/(?<![0-9])(?:'
            // Jam di belakang tanggal data ikut dibuang.
            .'(?<y>[0-9]{4})-(?<m>[0-9]{2})-(?<d>[0-9]{2})(?:[T ][0-9]{2}:[0-9]{2}(?::[0-9]{2}(?:\.[0-9]+)?)?(?:Z|[+-][0-9]{2}(?::?[0-9]{2})?)?)?'
            .'|(?<d2>[0-9]{1,2})[\/-](?<m2>[0-9]{1,2})[\/-](?<y2>[0-9]{4})'
            .'|(?<d3>[0-9]{1,2})\s+(?<b3>'.$bulan.')\b(?:\s+(?<y3>[0-9]{4}))?'
            .'|\b(?<b4>'.$bulan.')\s+(?<y4>[0-9]{4})'
            .'|\btahun\s+(?<y5>[0-9]{4})'
            .')(?![0-9])/iu';
        $tanggal = [];

        $sisa = (string) preg_replace_callback($pola, function (array $c) use (&$tanggal): string {
            $ambil = fn (string ...$kunci): string => implode('', array_map(fn (string $k) => $c[$k] ?? '', $kunci));
            $y = $ambil('y', 'y2', 'y3', 'y4', 'y5');
            $b = mb_strtolower($ambil('b3', 'b4'));
            $m = $b !== '' ? (string) self::BULAN[$b] : $ambil('m', 'm2');
            $d = $ambil('d', 'd2', 'd3');
            $dua = fn (string $n): string => str_pad($n, 2, '0', STR_PAD_LEFT);

            $tanggal[] = implode('-', array_filter([$y, $m === '' ? '' : $dua($m), $d === '' ? '' : $dua($d)], fn (string $n) => $n !== ''));

            return ' | ';
        }, $teks);

        return [$sisa, $tanggal];
    }

    /**
     * @param  list<array<string, mixed>>  $hasilAlat
     * @return array{list<string>, list<string>} angka dan tanggal yang boleh disebut
     */
    private function sumber(array $hasilAlat, string $pertanyaan): array
    {
        // id dan judul bukan angka yang boleh disebut.
        array_walk_recursive($hasilAlat, function (mixed &$nilai, int|string $kunci): void {
            if ($kunci === 'id' || $kunci === 'judul') {
                $nilai = null;
            }
        });

        [$data, $tanggalData] = $this->pisahTanggal(json_encode($hasilAlat, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        [$tanya, $tanggalTanya] = $this->pisahTanggal($pertanyaan);
        $tanggal = [];

        // Tanggal lengkap juga sah disebut tanpa tahun, tanpa hari, atau tahunnya saja.
        foreach ([...$tanggalData, ...$tanggalTanya] as $t) {
            $tanggal[] = $t;

            if (preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/', $t, $c) === 1) {
                array_push($tanggal, "{$c[2]}-{$c[3]}", "{$c[1]}-{$c[2]}", $c[1]);
            }
        }

        return [[...$this->angka($data), ...$this->angka($tanya), ...$this->klaim($tanya)], $tanggal];
    }

    /**
     * Angka yang disebut teks, dengan bilangan kata dijadikan nilai ("tiga ribu" = "3000").
     *
     * @param  list<string>  $tanpaBilangan  diisi kata pengali yang tidak didahului bilangan ("beberapa ribu")
     * @return list<string>
     */
    private function klaim(string $teks, array &$tanpaBilangan = []): array
    {
        $teks = mb_strtolower($teks);
        // "satu" sebagai kata biasa dan "kedua" sebagai urutan atau "keduanya" bukan klaim jumlah.
        $teks = (string) preg_replace('/salah satu(?:nya)?|satu[\s-]+satu(?:nya)?|satu per satu|satu sama lain|\bkedua(?:nya)?\b(?!\s+(?:puluh|belas|ratus|ribu|juta|miliar|triliun))/u', ' | ', $teks);
        preg_match_all('/[0-9]+(?:[.,][0-9]+)*|\p{L}+|[^\s\p{L}\p{N}-]/u', $teks, $cocok);

        $hasil = [];
        // Bilangan yang sedang dirangkai; null bila tidak ada.
        $frasa = null;

        foreach ($cocok[0] as $kata) {
            $kata = (string) preg_replace('/^(?:ke|ber)(?=(?:dua|tiga|empat|lima|enam|tujuh|delapan|sembilan)(?:nya)?$)|nya$/u', '', $kata);

            // Akhiran "nya" yang berdiri sendiri.
            if ($kata === '') {
                continue;
            }

            $angka = ctype_digit($kata[0]) ? (float) str_replace(',', '.', $this->angka($kata)[0]) : null;
            $angka ??= isset(self::SATUAN[$kata]) ? (float) self::SATUAN[$kata] : null;
            $se = preg_match('/^(?:se(puluh|belas|ratus|ribu|juta|miliar|triliun)|(sebelas))$/u', $kata, $awalan) === 1;

            // Angka sesudah satuan yang belum diberi pengali memulai bilangan baru.
            if ($frasa !== null && $frasa['satuan'] !== null && ($angka !== null || $se)) {
                $hasil[] = $this->nilai($frasa);
                $frasa = null;
            }

            $kini = $frasa ?? ['total' => 0.0, 'kelompok' => 0.0, 'satuan' => null];

            if ($angka !== null) {
                $frasa = ['satuan' => $angka] + $kini;
            } elseif ($se) {
                $dasar = $awalan[1] !== '' ? $awalan[1] : 'belas';
                $frasa = match ($dasar) {
                    'puluh' => ['kelompok' => $kini['kelompok'] + 10] + $kini,
                    'belas' => ['kelompok' => $kini['kelompok'] + 11] + $kini,
                    'ratus' => ['kelompok' => $kini['kelompok'] + 100] + $kini,
                    default => ['total' => $kini['total'] + self::BESAR[$dasar]] + $kini,
                };
            } elseif ($kata === 'belas' && $kini['satuan'] !== null) {
                $frasa = ['kelompok' => $kini['kelompok'] + $kini['satuan'] + 10, 'satuan' => null] + $kini;
            } elseif (($kata === 'puluh' || $kata === 'ratus') && $kini['satuan'] !== null) {
                $kali = $kata === 'puluh' ? 10 : 100;
                $frasa = ['kelompok' => $kini['kelompok'] + $kini['satuan'] * $kali, 'satuan' => null] + $kini;
            } elseif (isset(self::BESAR[$kata]) && ($kini['satuan'] !== null || $kini['kelompok'] > 0)) {
                $total = $kini['total'] + ($kini['kelompok'] + ($kini['satuan'] ?? 0)) * self::BESAR[$kata];
                $frasa = ['total' => $total, 'kelompok' => 0.0, 'satuan' => null];
            } else {
                if (isset(self::BESAR[$kata]) || in_array($kata, ['belas', 'puluh', 'ratus'], true)) {
                    $tanpaBilangan[] = $kata;
                }

                if ($frasa !== null) {
                    $hasil[] = $this->nilai($frasa);
                    $frasa = null;
                }
            }
        }

        if ($frasa !== null) {
            $hasil[] = $this->nilai($frasa);
        }

        return $hasil;
    }

    /** @param  array{total: float, kelompok: float, satuan: float|null}  $frasa */
    private function nilai(array $frasa): string
    {
        $nilai = $frasa['total'] + $frasa['kelompok'] + ($frasa['satuan'] ?? 0);

        return floor($nilai) === $nilai ? number_format($nilai, 0, '', '') : str_replace('.', ',', (string) $nilai);
    }
}
