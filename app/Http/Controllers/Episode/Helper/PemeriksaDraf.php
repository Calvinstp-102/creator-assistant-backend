<?php

namespace App\Http\Controllers\Episode\Helper;

use App\Http\Controllers\Tanya\Helper\PemeriksaChat;
use App\Models\Episode\DrafEpisode;
use Closure;

/**
 * Bentuk isi draf (IsiKerangka dan IsiPaket di kontrak), pemeriksaan jawaban model,
 * dan penandaan angka yang tidak ada di bahan.
 */
class PemeriksaDraf
{
    public const CAPTION = ['instagram', 'tiktok', 'threads', 'x', 'whatsapp'];

    /** Batas teks ubahan pengguna; jawaban model tidak ditolak karena panjang. */
    public const MAKS_UBAHAN = 10000;

    private const MAKS_BAGIAN = 8;

    private const MAKS_POIN = 8;

    private const MAKS_DAFTAR = 20;

    private const MAKS_JUDUL = 3;

    /** Penanda waktu ("00:00", "1:02:03") dicocokkan utuh, bukan sebagai angka lepas. */
    private const PENANDA_WAKTU = '/(?<![0-9:])[0-9]{1,2}(?::[0-5][0-9]){1,2}(?![0-9:])/';

    /** Pecahan, besaran kira-kira, dan digit non-ASCII ("½"): klaim angka tanpa bilangan yang bisa dibaca. */
    private const BESARAN = '/\bseparuh\b|\bsetengah\b(?![\s-]+(?:matang|hati|jadi)\b)'
        .'|\bseper(?:dua|tiga|empat|lima|enam|tujuh|delapan|sembilan|se\p{L}+)|\b(?:se)?lusin(?:an)?\b'
        .'|(?:belas|puluh|ratus|ribu|juta|miliar|triliun)an\b|(?:ber|ter)(?:puluh|ratus|ribu|juta|miliar|triliun)'
        .'|(?:(?![0-9])\p{N})+/iu';

    /**
     * Akhiran domain yang dikenali. Sengaja daftar, bukan "titik lalu huruf": gelar ("S.Pd", "M.Kom"),
     * "Node.js", dan spasi hilang sesudah titik ("diiris.Lalu") bukan tautan.
     */
    private const AKHIRAN = 'com|net|org|id|io|co|me|tv|ly|gg|gl|ee|cc|to|ai|app|dev|xyz|site|website|online|store|shop|info|biz'
        .'|link|page|club|top|live|pro|asia|tech|web|fun|vip|icu|buzz|click|space|cloud|news|world|life|today|digital'
        .'|my|sg|us|uk|au|in|jp|kr|cn|ru|de|fr|be|tk|ml|ga|cf|example|test|invalid';

    private const TAUTAN = '~(?:https?:|www\.)[^\s<>"\'()]*'
        .'|(?<![\p{L}\p{N}_-])(?:[\p{L}\p{N}_-]+\.)+'
        .'(?:(?:'.self::AKHIRAN.'|xn--[a-z0-9-]+)(?![\p{L}\p{N}_-])(?:(?:[/?#]|:[0-9])[^\s<>"\'()]*)?'
        // Akhiran lain tetap tautan bila diikuti jalur.
        .'|(?-i:[a-z]{2,})/[^\s<>"\'()]+)~iu';

    public function __construct(private readonly PemeriksaChat $angka = new PemeriksaChat) {}

    /**
     * Markup dan tab dibersihkan, jumlah berlebih dipotong. Tautan hanya sah bila ada di bahan.
     *
     * @param  list<string>  $bahan
     * @return array<string, mixed>|null isi yang sah; null = jawaban rusak atau melanggar
     */
    public function periksa(string $jenis, string $teks, array $bahan = []): ?array
    {
        // Pagar kode yang membungkus seluruh jawaban hanya pembungkus, bukan isi.
        $teks = (string) preg_replace('/\A```(?:json)?\s*(.*?)\s*```\z/su', '$1', trim($teks));
        $tautanSah = $this->tautan(implode("\n", $bahan));

        return $this->bentuk($jenis, json_decode($teks, true, 8), function (mixed $t) use ($tautanSah): ?string {
            if (! is_string($t)) {
                return null;
            }

            $t = trim($this->bersihkan($t));
            // Karakter kendali selain baris baru, termasuk pembalik arah teks.
            $kendali = preg_match('/[^\P{Cc}\n]|[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $t) !== 0;

            return $t !== '' && ! $kendali && array_diff($this->tautan($t), $tautanSah) === [] ? $t : null;
        }, potong: true);
    }

    /**
     * Ubahan pengguna: hanya bentuk dan panjang. Teksnya milik pengguna, boleh bertautan atau kosong.
     *
     * @param  string|null  $salah  diisi pesan yang menyebut bidang pertama yang ditolak
     * @return array<string, mixed>|null
     */
    public function ubahan(string $jenis, mixed $isi, ?string &$salah = null): ?array
    {
        return $this->bentuk($jenis, $isi, function (mixed $t): ?string {
            // Teks kosong sampai di sini sebagai null.
            $t ??= '';

            // NUL tidak bisa disimpan di jsonb.
            return is_string($t) && mb_strlen($t) <= self::MAKS_UBAHAN && ! str_contains($t, "\0") ? $t : null;
        }, salah: $salah);
    }

    /**
     * Menyusun ulang isi menurut bentuk jenisnya: kunci asing dibuang, urutan kunci tetap.
     *
     * @param  Closure(mixed): ?string  $teks  null = teks ditolak
     * @param  bool  $potong  daftar yang terlalu panjang dipotong, bukan ditolak
     * @param  string|null  $salah  diisi pesan yang menyebut bidang pertama yang ditolak
     * @return array<string, mixed>|null
     */
    public function bentuk(string $jenis, mixed $data, Closure $teks, bool $potong = false, ?string &$salah = null): ?array
    {
        $salah = null;

        if (! is_array($data)) {
            $salah = 'Bidang isi wajib berupa objek.';

            return null;
        }

        $tolak = function (string $pesan) use (&$salah): void {
            $salah ??= $pesan;
        };
        // Kunci yang hilang berbeda dari teks kosong (null).
        $ambil = function (array $wadah, string $kunci, string $jalur) use ($tolak): mixed {
            if (! array_key_exists($kunci, $wadah)) {
                $tolak("Bidang {$jalur} wajib ada.");
            }

            return $wadah[$kunci] ?? null;
        };
        $satu = function (mixed $nilai, string $jalur) use ($teks, $tolak): string {
            $hasil = $teks($nilai);

            if ($hasil === null) {
                $tolak("Bidang {$jalur} harus teks paling banyak ".self::MAKS_UBAHAN.' huruf.');
            }

            return (string) $hasil;
        };
        $teksDari = fn (array $wadah, string $kunci, string $jalur): string => $satu($ambil($wadah, $kunci, $jalur), $jalur);
        $daftar = function (array $wadah, string $kunci, string $jalur, int $maks, int $min = 0) use ($ambil, $tolak, $potong): array {
            $nilai = $ambil($wadah, $kunci, $jalur);

            if (is_array($nilai) && array_is_list($nilai) && $potong) {
                $nilai = array_slice($nilai, 0, $maks);
            }

            if (! is_array($nilai) || ! array_is_list($nilai) || count($nilai) < $min || count($nilai) > $maks) {
                $tolak("Bidang {$jalur} harus daftar berisi {$min} sampai {$maks} butir.");

                return [];
            }

            return $nilai;
        };
        $teksSemua = fn (array $butir, string $jalur): array => array_map(
            fn (mixed $t, int $i) => $satu($t, "{$jalur}.{$i}"), $butir, array_keys($butir),
        );

        if ($jenis === DrafEpisode::KERANGKA) {
            $bagian = $daftar($data, 'bagian', 'isi.bagian', self::MAKS_BAGIAN, 1);
            $hasil = [
                'pembuka' => $teksDari($data, 'pembuka', 'isi.pembuka'),
                'bagian' => array_map(function (mixed $b, int $i) use ($teksDari, $daftar, $teksSemua, $tolak): array {
                    if (! is_array($b)) {
                        $tolak("Bidang isi.bagian.{$i} harus objek.");
                        $b = [];
                    }

                    return [
                        'judul' => $teksDari($b, 'judul', "isi.bagian.{$i}.judul"),
                        'poin' => $teksSemua($daftar($b, 'poin', "isi.bagian.{$i}.poin", self::MAKS_POIN), "isi.bagian.{$i}.poin"),
                    ];
                }, $bagian, array_keys($bagian)),
                'penutup' => $teksDari($data, 'penutup', 'isi.penutup'),
                'daftar' => $teksSemua($daftar($data, 'daftar', 'isi.daftar', self::MAKS_DAFTAR), 'isi.daftar'),
            ];
        } else {
            $caption = $ambil($data, 'caption', 'isi.caption');
            $caption = is_array($caption) ? $caption : [];
            $hasil = [
                'judul' => $teksSemua($daftar($data, 'judul', 'isi.judul', self::MAKS_JUDUL, 1), 'isi.judul'),
                'deskripsi' => $teksDari($data, 'deskripsi', 'isi.deskripsi'),
                'catatan_episode' => $teksDari($data, 'catatan_episode', 'isi.catatan_episode'),
                'caption' => array_combine(self::CAPTION, array_map(fn (string $k) => $teksDari($caption, $k, "isi.caption.{$k}"), self::CAPTION)),
            ];
        }

        return $salah === null ? $hasil : null;
    }

    /**
     * Angka (digit, kata, besaran kira-kira, penanda waktu) di isi yang tidak disebut bahan mana pun.
     *
     * @param  array<string, mixed>  $isi
     * @param  list<string>  $bahan
     * @return list<string>
     */
    public function angkaAsing(array $isi, array $bahan): array
    {
        $sah = [];
        $waktuSah = [];

        foreach ($bahan as $b) {
            [$sisa, $waktu] = $this->pisahWaktu($b);
            array_push($sah, ...$this->klaimAngka($sisa));
            array_push($waktuSah, ...array_map($this->samakanWaktu(...), $waktu));
        }

        $disebut = [];
        array_walk_recursive($isi, function (mixed $t) use (&$disebut, $waktuSah): void {
            [$sisa, $waktu] = $this->pisahWaktu((string) $t);
            array_push($disebut, ...$this->klaimAngka($this->tanpaPenomoran($sisa)));
            array_push($disebut, ...array_filter($waktu, fn (string $w) => ! in_array($this->samakanWaktu($w), $waktuSah, true)));
        });

        return array_values(array_unique(array_diff($disebut, $sah)));
    }

    /** @return array{string, list<string>} teks tanpa penanda waktu, lalu penandanya */
    private function pisahWaktu(string $teks): array
    {
        // "pukul 19.30" sama dengan "pukul 19:30".
        $teks = (string) preg_replace('/\b(pukul|jam)(\s+[0-9]{1,2})\.([0-5][0-9])(?![0-9])/iu', '$1$2:$3', $teks);
        preg_match_all(self::PENANDA_WAKTU, $teks, $cocok);

        return [(string) preg_replace(self::PENANDA_WAKTU, ' | ', $teks), $cocok[0]];
    }

    private function samakanWaktu(string $waktu): string
    {
        return (string) preg_replace('/^0(?=[0-9])/', '', $waktu);
    }

    /** @return list<string> */
    private function klaimAngka(string $teks): array
    {
        $tanpaBilangan = [];
        $angka = $this->angka->angkaDisebut($teks, $tanpaBilangan);
        preg_match_all(self::BESARAN, mb_strtolower($teks), $besaran);

        return [...$angka, ...$tanpaBilangan, ...$besaran[0]];
    }

    /** Nomor poin, label bagian, dan "satu" atau urutan sebagai kata biasa bukan klaim. */
    private function tanpaPenomoran(string $teks): string
    {
        return (string) preg_replace([
            '/^[ \t]*[0-9]{1,2}[.)](?=\s)/m',
            '/\b(?:bagian|segmen|sesi|poin|langkah)\s+[0-9]{1,2}(?=\s*(?:[:.)\-–—]|$))/imu',
            // "satu" di ujung bilangan ("dua puluh satu") tidak boleh dibuang.
            '/(?<!puluh[\s-])(?<!ratus[\s-])(?<!ribu[\s-])(?<!juta[\s-])(?<!miliar[\s-])(?<!triliun[\s-])'
                .'\bsatu\b(?!\s+(?:puluh|ratus|ribu|juta|miliar|triliun))/iu',
            '/\bke(?:tiga|empat|lima|enam|tujuh|delapan|sembilan)(?:nya)?\b(?!\s+(?:puluh|belas|ratus|ribu|juta|miliar|triliun))/iu',
            // "dari nol" dan "mulai nol" ungkapan, bukan angka.
            '/\b(?:dari|mulai)\s+nol\b(?!\s+(?:koma|persen))/iu',
        ], ' | ', $teks);
    }

    /** Draf tampil sebagai teks biasa: markup dibuang, isinya dipertahankan. "<3" dan "< 30" bukan markup. */
    private function bersihkan(string $teks): string
    {
        return (string) preg_replace([
            '/\r\n?/',
            '/\t/',
            '/<br\s*\/?>/iu',
            '/<!--.*?-->|<\/?[a-z][a-z0-9-]*(?:\s[^<>]*)?\/?>/isu',
            // Alamat tautan markdown tetap ditulis, supaya ikut diperiksa.
            '/!?\[([^\[\]]*)\]\s*\(\s*([^()\s]*)[^()]*\)/u',
            '/\*\*|`/u',
            '/(?<![\p{L}\p{N}_])__([^_\n]+)__(?![\p{L}\p{N}_])/u',
            '/^ {0,3}#{1,6} +/mu',
        ], ["\n", ' ', "\n", '', '$1 $2', '', '$1', ''], $teks);
    }

    /** @return list<string> tautan tanpa skema, "www.", dan tanda baca penutup */
    private function tautan(string $teks): array
    {
        preg_match_all(self::TAUTAN, $teks, $cocok);

        return array_map(
            fn (string $t) => rtrim((string) preg_replace('~^(?:https?:/*)?(?:www\.)?~', '', mb_strtolower($t)), '.,!?;:/#'),
            $cocok[0],
        );
    }
}
