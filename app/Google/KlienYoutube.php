<?php

namespace App\Google;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;

/**
 * Data API (kanal, daftar unggahan, detail video) dan Analytics reports.query.
 * Tanpa search.list: kuotanya mahal.
 */
class KlienYoutube
{
    private const DATA = 'https://www.googleapis.com/youtube/v3/';

    private const LAPORAN = 'https://youtubeanalytics.googleapis.com/v2/reports';

    /** Batas daftar unggahan YouTube; di titik ini daftar tidak bisa dianggap utuh. */
    private const MAKS_UNGGAHAN = 20000;

    private const METRIK_KANAL = [
        'views' => 'views',
        'menit_ditonton' => 'estimatedMinutesWatched',
        'sub_masuk' => 'subscribersGained',
        'sub_keluar' => 'subscribersLost',
    ];

    private const METRIK_VIDEO = [
        'views' => 'views',
        'menit_ditonton' => 'estimatedMinutesWatched',
        'sub_masuk' => 'subscribersGained',
    ];

    /**
     * @return array{id: string, judul: string|null, sub_total: int|null, unggahan: string}
     */
    public function kanal(#[SensitiveParameter] string $token): array
    {
        $jawaban = $this->ambil('channels', self::DATA.'channels', $token, [
            'part' => 'snippet,statistics,contentDetails',
            'mine' => 'true',
        ]);

        $id = $jawaban->json('items.0.id');
        $unggahan = $jawaban->json('items.0.contentDetails.relatedPlaylists.uploads');

        if (! is_string($id) || ! is_string($unggahan)) {
            throw new GalatGoogle('channels', $jawaban->status());
        }

        $judul = $jawaban->json('items.0.snippet.title');
        $subTotal = $jawaban->json('items.0.statistics.subscriberCount');

        return [
            'id' => $id,
            'judul' => is_string($judul) ? $judul : null,
            'sub_total' => is_numeric($subTotal) ? (int) $subTotal : null,
            'unggahan' => $unggahan,
        ];
    }

    /**
     * Id video unggahan. utuh=false: daftar boleh disimpan, tetapi video di luarnya tidak boleh
     * dianggap hilang. null bila playlist tidak ada atau melewati batas.
     *
     * @return array{id: list<string>, utuh: bool}|null
     */
    public function daftarUnggahan(#[SensitiveParameter] string $token, string $playlist): ?array
    {
        $daftar = [];
        $halaman = null;
        $terpakai = [];
        $total = [];
        $utuh = true;

        do {
            $jawaban = $this->kirim('playlistItems', self::DATA.'playlistItems', $token, array_filter([
                'part' => 'contentDetails',
                'playlistId' => $playlist,
                'maxResults' => 50,
                'pageToken' => $halaman,
            ]));

            // Kanal tanpa unggahan bisa dijawab begini.
            if ($jawaban->status() === 404 && $jawaban->json('error.errors.0.reason') === 'playlistNotFound') {
                return null;
            }

            $this->pastikanSukses('playlistItems', $jawaban);
            $isi = $jawaban->json('items');

            if (! is_array($isi)) {
                throw new GalatGoogle('playlistItems', $jawaban->status());
            }

            foreach ($isi as $item) {
                $id = data_get($item, 'contentDetails.videoId');

                if (is_string($id)) {
                    $daftar[] = $id;
                } else {
                    $utuh = false;
                }
            }

            // Halaman lanjutan yang kosong berarti daftarnya terpotong.
            if ($isi === [] && $halaman !== null) {
                $utuh = false;
            }

            $jumlah = $jawaban->json('pageInfo.totalResults');

            if (is_int($jumlah)) {
                $total[] = $jumlah;
            }

            $berikut = $jawaban->json('nextPageToken');
            $halaman = null;

            if (is_string($berikut) && ! isset($terpakai[$berikut])) {
                $terpakai[$berikut] = true;
                $halaman = $berikut;
            } elseif ($berikut !== null) {
                $utuh = false;
            }
        } while ($halaman !== null && count($daftar) < self::MAKS_UNGGAHAN);

        if (count($daftar) >= self::MAKS_UNGGAHAN) {
            return null;
        }

        $daftar = array_values(array_unique($daftar));

        foreach ($total as $jumlah) {
            $utuh = $utuh && $jumlah === count($daftar);
        }

        return ['id' => $daftar, 'utuh' => $utuh];
    }

    /**
     * @param  list<string>  $id
     * @return list<array{youtube_video_id: string, judul: string|null, thumbnail_url: string|null, terbit_pada: string|null, durasi: int|null}>
     */
    public function detailVideo(#[SensitiveParameter] string $token, array $id): array
    {
        $hasil = [];

        foreach (array_chunk($id, 50) as $potongan) {
            $jawaban = $this->ambil('videos', self::DATA.'videos', $token, [
                'part' => 'snippet,contentDetails',
                'id' => implode(',', $potongan),
            ]);

            foreach ((array) $jawaban->json('items') as $item) {
                $video = data_get($item, 'id');

                if (! is_string($video)) {
                    continue;
                }

                $judul = data_get($item, 'snippet.title');
                $terbit = data_get($item, 'snippet.publishedAt');

                $hasil[] = [
                    'youtube_video_id' => $video,
                    'judul' => is_string($judul) ? $judul : null,
                    'thumbnail_url' => $this->alamatGambar(data_get($item, 'snippet.thumbnails.medium.url')),
                    'terbit_pada' => is_string($terbit) ? CarbonImmutable::parse($terbit)->utc()->toDateTimeString() : null,
                    'durasi' => $this->detik(data_get($item, 'contentDetails.duration')),
                ];
            }
        }

        return $hasil;
    }

    /**
     * Hari tanpa data tidak ada barisnya.
     *
     * @return list<array<string, int|string|null>> kolom: tanggal, views, menit_ditonton, sub_masuk, sub_keluar
     */
    public function harianKanal(#[SensitiveParameter] string $token, string $kanal, string $mulai, string $akhir): array
    {
        return $this->laporan($token, $kanal, $mulai, $akhir, self::METRIK_KANAL, ['dimensions' => 'day', 'sort' => 'day']);
    }

    /**
     * Angka gabungan satu rentang, dihitung oleh API.
     *
     * @return array<string, int|string|null>|null
     */
    public function ringkasan(#[SensitiveParameter] string $token, string $kanal, string $mulai, string $akhir): ?array
    {
        return $this->laporan($token, $kanal, $mulai, $akhir, self::METRIK_KANAL)[0] ?? null;
    }

    /**
     * Angka gabungan per video untuk satu rentang, dihitung oleh API. Laporan "top videos":
     * wajib diurutkan dan paling banyak 200 video; video di luarnya tidak ada barisnya.
     *
     * @return list<array<string, int|string|null>> kolom: video, views, menit_ditonton, sub_masuk
     */
    public function ringkasanVideo(#[SensitiveParameter] string $token, string $kanal, string $mulai, string $akhir): array
    {
        return $this->laporan($token, $kanal, $mulai, $akhir, self::METRIK_VIDEO, [
            'dimensions' => 'video',
            'sort' => '-views',
            'maxResults' => '200',
        ]);
    }

    /**
     * Angka harian per video. Kolom video hanya boleh jadi dimensi bila filternya lebih dari satu id.
     *
     * @param  non-empty-list<string>  $video
     * @return list<array<string, int|string|null>> kolom: video, tanggal, views, menit_ditonton, sub_masuk
     */
    public function harianVideo(#[SensitiveParameter] string $token, string $kanal, array $video, string $mulai, string $akhir): array
    {
        $banyak = count($video) > 1;
        $baris = $this->laporan($token, $kanal, $mulai, $akhir, self::METRIK_VIDEO, [
            'dimensions' => $banyak ? 'day,video' : 'day',
            'filters' => 'video=='.implode(',', $video),
        ]);

        return $banyak ? $baris : array_map(fn (array $b) => $b + ['video' => $video[0]], $baris);
    }

    /**
     * @param  array<string, string>  $metrik  kolom => nama metrik API
     * @param  array<string, string>  $isian
     * @return list<array<string, int|string|null>>
     */
    private function laporan(
        #[SensitiveParameter] string $token,
        string $kanal,
        string $mulai,
        string $akhir,
        array $metrik,
        array $isian = [],
    ): array {
        $jawaban = $this->ambil('reports', self::LAPORAN, $token, $isian + [
            'ids' => 'channel=='.$kanal,
            'startDate' => $mulai,
            'endDate' => $akhir,
            'metrics' => implode(',', $metrik),
        ]);

        $judul = $jawaban->json('columnHeaders');

        if (! is_array($judul)) {
            throw new GalatGoogle('reports', $jawaban->status());
        }

        $posisi = array_flip(array_column($judul, 'name'));
        $dimensi = ['tanggal' => 'day', 'video' => 'video'];
        $hasil = [];

        // Tanpa data, "rows" tidak dikirim.
        foreach ((array) $jawaban->json('rows') as $isi) {
            $baris = [];

            foreach ($dimensi as $kolom => $nama) {
                if (isset($posisi[$nama])) {
                    $baris[$kolom] = (string) data_get($isi, $posisi[$nama]);
                }
            }

            foreach ($metrik as $kolom => $nama) {
                $nilai = isset($posisi[$nama]) ? data_get($isi, $posisi[$nama]) : null;
                $baris[$kolom] = is_numeric($nilai) ? (int) $nilai : null;
            }

            $hasil[] = $baris;
        }

        return $hasil;
    }

    /**
     * Alamat gambar dipakai langsung oleh peramban, jadi hanya https ke *.ytimg.com. Garis miring terbalik,
     * spasi, dan userinfo ditolak karena peramban membaca host-nya berbeda dari parse_url.
     * Yang tidak muat di kolom dibuang, tidak dipotong.
     */
    private function alamatGambar(mixed $alamat): ?string
    {
        if (! is_string($alamat) || strlen($alamat) > 255 || ! preg_match('/^[\x21-\x5B\x5D-\x7E]+$/D', $alamat)) {
            return null;
        }

        $bagian = parse_url($alamat);

        if (! is_array($bagian) || isset($bagian['user']) || isset($bagian['pass']) || isset($bagian['port'])) {
            return null;
        }

        $sah = strtolower($bagian['scheme'] ?? '') === 'https'
            && preg_match('/^([a-z0-9-]+\.)+ytimg\.com$/D', strtolower($bagian['host'] ?? ''));

        return $sah ? $alamat : null;
    }

    private function detik(mixed $durasi): ?int
    {
        $pola = '/^P(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/';

        if (! is_string($durasi) || ! preg_match($pola, $durasi, $bagian)) {
            return null;
        }

        [, $minggu, $hari, $jam, $menit, $detik] = array_map('intval', $bagian + array_fill(0, 6, 0));

        return (($minggu * 7 + $hari) * 24 + $jam) * 3600 + $menit * 60 + $detik;
    }

    /**
     * @param  array<string, mixed>  $isian
     */
    private function ambil(string $langkah, string $alamat, #[SensitiveParameter] string $token, array $isian): Response
    {
        $jawaban = $this->kirim($langkah, $alamat, $token, $isian);
        $this->pastikanSukses($langkah, $jawaban);

        return $jawaban;
    }

    private function pastikanSukses(string $langkah, Response $jawaban): void
    {
        if (! $jawaban->successful()) {
            $sebab = $jawaban->json('error.errors.0.reason');

            throw new GalatGoogle($langkah, $jawaban->status(), is_string($sebab) ? $sebab : null);
        }
    }

    /**
     * @param  array<string, mixed>  $isian
     */
    private function kirim(string $langkah, string $alamat, #[SensitiveParameter] string $token, array $isian): Response
    {
        // try-catch: pengecualian bawaan membawa permintaan berisi token.
        try {
            return Http::acceptJson()->connectTimeout(5)->timeout(30)->withToken($token)->get($alamat, $isian);
        } catch (ConnectionException) {
            throw new GalatGoogle($langkah);
        }
    }
}
