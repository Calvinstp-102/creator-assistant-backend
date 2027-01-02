<?php

namespace App\Http\Controllers\Kanal\Helper;

use App\Google\GalatGoogle;
use App\Google\KlienYoutube;
use App\Http\Controllers\Umum\Helper\KunciInduk;
use App\Http\Controllers\Umum\Helper\LayananHapus;
use App\Models\Kanal\Kanal;
use App\Models\Kanal\RekamJalan;
use App\Models\Kanal\RingkasanPeriode;
use App\Models\Kanal\RingkasanVideo;
use App\Models\Kanal\StatistikKanalHarian;
use App\Models\Kanal\StatistikVideoHarian;
use App\Models\Kanal\Video;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;
use Throwable;

/**
 * Semua method bekerja atas pengguna aktif. Tanggal data memakai hari Pasifik, sama dengan YouTube.
 */
class LayananRekam
{
    private const ZONA_DATA = 'America/Los_Angeles';

    /** Periode terpanjang 90 hari berakhir di hari data terakhir, yang tertinggal beberapa hari. */
    private const HARI_TARIK_MAKS = 100;

    /** Angka hari-hari terakhir masih direvisi YouTube, jadi ditarik ulang. */
    private const HARI_TARIK_ULANG = 10;

    public function __construct(
        private readonly LayananKanal $kanal,
        private readonly KlienYoutube $youtube,
        private readonly LayananHapus $hapus,
    ) {}

    public static function hariIni(): CarbonImmutable
    {
        return CarbonImmutable::now(self::ZONA_DATA)->startOfDay();
    }

    public static function dataSampai(Kanal $kanal): ?string
    {
        $tanggal = StatistikKanalHarian::where('kanal_id', $kanal->id)->whereNotNull('views')->max('tanggal');

        return is_string($tanggal) ? $tanggal : null;
    }

    /**
     * Sebagian ikut dihitung: laporan per video yang selalu gagal dicoba lagi besok,
     * tidak menarik ulang rentang panjang tiap jalan.
     */
    public function sudahDirekamHariIni(Kanal $kanal): bool
    {
        return RekamJalan::where('kanal_id', $kanal->id)
            ->whereIn('status', [RekamJalan::SUKSES, RekamJalan::SEBAGIAN])
            ->where('tanggal_target', self::hariIni()->toDateString())
            ->exists();
    }

    /**
     * Merekam satu kanal. Mengembalikan status jalan, atau null bila izinnya sudah mati.
     */
    public function rekam(Kanal $kanal): ?string
    {
        $jalan = null;
        // Sekali per jalan: jalan yang melewati tengah malam tetap memakai satu tanggal.
        $hariIni = self::hariIni();

        // try-catch: kegagalan harus tercatat dan tidak menghentikan kanal lain.
        try {
            $mulai = $this->awalTarik($kanal, $hariIni);
            $jalan = DB::transaction(fn (): ?RekamJalan => KunciInduk::kanal($kanal->id) ? RekamJalan::create([
                'kanal_id' => $kanal->id,
                'tanggal_target' => $hariIni->toDateString(),
                'status' => RekamJalan::BERJALAN,
                'mulai_pada' => now(),
            ]) : null);

            // Kanal sudah diputus.
            if ($jalan === null) {
                return null;
            }

            $token = $this->kanal->tokenAkses($kanal);

            if ($token === null) {
                $jalan->delete();

                return null;
            }

            $data = $this->tarik($token, $kanal, $mulai, $hariIni->toDateString());
            $status = $data['galatVideo'] === null ? RekamJalan::SUKSES : RekamJalan::SEBAGIAN;

            if (! $this->simpan($kanal, $data, $hariIni->toDateString())) {
                $jalan->delete();

                return null;
            }

            $this->tutup($jalan, $status, $data['galatVideo']);

            return $status;
        } catch (Throwable $e) {
            report($e);

            if ($jalan !== null) {
                $this->tutup($jalan, RekamJalan::GAGAL, $this->sebab($e));
            }

            return RekamJalan::GAGAL;
        }
    }

    /**
     * Sejak sukses terakhir dikurangi masa revisi, paling jauh HARI_TARIK_MAKS.
     */
    private function awalTarik(Kanal $kanal, CarbonImmutable $hariIni): string
    {
        $terjauh = $hariIni->subDays(self::HARI_TARIK_MAKS);
        $sukses = RekamJalan::where('kanal_id', $kanal->id)->where('status', RekamJalan::SUKSES)->max('tanggal_target');

        if (! is_string($sukses)) {
            return $terjauh->toDateString();
        }

        $ulang = CarbonImmutable::parse($sukses, self::ZONA_DATA)->subDays(self::HARI_TARIK_ULANG);

        return $ulang->max($terjauh)->toDateString();
    }

    /**
     * Semua panggilan Google, di luar transaksi.
     *
     * @return array{
     *     kanal: array{id: string, judul: string|null, sub_total: int|null, unggahan: string},
     *     unggahan: array{id: list<string>, utuh: bool}|null,
     *     video: list<array{youtube_video_id: string, judul: string|null, thumbnail_url: string|null, terbit_pada: string|null, durasi: int|null}>,
     *     harian: list<array<string, int|string|null>>,
     *     ringkasan: list<array<string, int|string|null>>,
     *     harianVideo: list<array<string, int|string|null>>,
     *     ringkasanVideo: list<array<string, int|string|null>>|null,
     *     galatVideo: string|null
     * }
     */
    private function tarik(#[SensitiveParameter] string $token, Kanal $kanal, string $mulai, string $akhir): array
    {
        $id = $kanal->youtube_channel_id;
        $profil = $this->youtube->kanal($token);

        if ($profil['id'] !== $id) {
            throw new GalatGoogle('channels', 200, 'kanal_berbeda');
        }

        $unggahan = $this->youtube->daftarUnggahan($token, $profil['unggahan']);
        $video = $unggahan === null ? [] : $this->youtube->detailVideo($token, $unggahan['id']);

        if ($unggahan !== null && ! $unggahan['utuh']) {
            Log::warning('Daftar unggahan tidak utuh; tidak ada video yang dihapus.', ['kanal_id' => $kanal->id]);
        }
        $harian = $this->youtube->harianKanal($token, $id, $mulai, $akhir);

        // Tidak boleh mundur dari data tersimpan: endpoint membaca ringkasan pada tanggal dataSampai.
        $berisi = array_column(array_filter($harian, fn (array $b) => $b['views'] !== null), 'tanggal');
        $tanggal = array_filter([...$berisi, self::dataSampai($kanal)]);
        $sampai = $tanggal === [] ? null : (string) max($tanggal);
        $ringkasan = $sampai === null ? [] : $this->ringkasan($token, $id, $sampai);
        $harianVideo = [];
        $galatVideo = null;

        // try-catch: laporan per video tidak boleh menggagalkan data kanal yang sudah terambil.
        try {
            foreach (array_chunk(array_column($video, 'youtube_video_id'), 50) as $potongan) {
                array_push($harianVideo, ...$this->youtube->harianVideo($token, $id, $potongan, $mulai, $akhir));
            }
        } catch (GalatGoogle $e) {
            report($e);
            $galatVideo = $this->sebab($e);
        }

        $ringkasanVideo = null;

        // try-catch: sama seperti di atas; null berarti baris lama dibiarkan.
        try {
            if ($sampai !== null) {
                $ringkasanVideo = $this->ringkasanVideo($token, $id, $sampai);
            }
        } catch (GalatGoogle $e) {
            report($e);
            $galatVideo = $this->sebab($e);
        }

        return [
            'kanal' => $profil,
            'unggahan' => $unggahan,
            'video' => $video,
            'harian' => $harian,
            'ringkasan' => $ringkasan,
            'harianVideo' => $harianVideo,
            'ringkasanVideo' => $ringkasanVideo,
            'galatVideo' => $galatVideo,
        ];
    }

    /**
     * Angka 7, 28, dan 90 hari yang berakhir di hari data terakhir.
     *
     * @return list<array<string, int|string|null>>
     */
    private function ringkasan(#[SensitiveParameter] string $token, string $kanal, string $sampai): array
    {
        $hasil = [];

        foreach (RingkasanPeriode::PERIODE as $periode) {
            $awal = CarbonImmutable::parse($sampai)->subDays($periode - 1)->toDateString();
            $angka = $this->youtube->ringkasan($token, $kanal, $awal, $sampai);

            if ($angka !== null) {
                $hasil[] = $angka + ['periode' => $periode, 'sampai_tanggal' => $sampai];
            }
        }

        return $hasil;
    }

    /**
     * Ketiga periode harus berhasil; sebagian saja tidak dipakai.
     *
     * @return list<array<string, int|string|null>> kolom: video, periode, sampai_tanggal, angka
     */
    private function ringkasanVideo(#[SensitiveParameter] string $token, string $kanal, string $sampai): array
    {
        $hasil = [];

        foreach (RingkasanPeriode::PERIODE as $periode) {
            $awal = CarbonImmutable::parse($sampai)->subDays($periode - 1)->toDateString();

            foreach ($this->youtube->ringkasanVideo($token, $kanal, $awal, $sampai) as $baris) {
                $hasil[] = $baris + ['periode' => $periode, 'sampai_tanggal' => $sampai];
            }
        }

        return $hasil;
    }

    /**
     * Satu transaksi per kanal. upsert melewati global scope, jadi user_id diisi eksplisit
     * dan ikut menjadi kolom konflik. false bila kanal sudah diputus selagi data ditarik.
     *
     * @param  array<string, mixed>  $data  hasil tarik()
     */
    private function simpan(Kanal $kanal, array $data, string $hariIni): bool
    {
        return DB::transaction(function () use ($kanal, $data, $hariIni): bool {
            $terkini = Kanal::lockForUpdate()->find($kanal->id);

            if ($terkini === null || $terkini->status !== Kanal::AKTIF) {
                return false;
            }

            $sekarang = now();
            $milik = ['user_id' => $terkini->user_id, 'kanal_id' => $terkini->id];
            $kunci = ['kanal_id', 'user_id'];

            $terkini->direkam_pada = $sekarang;

            if ($data['kanal']['judul'] !== null) {
                $terkini->fill(['judul' => $data['kanal']['judul'], 'judul_diambil_pada' => $sekarang]);
            }

            $terkini->save();

            $harian = array_map(fn (array $b) => $b + $milik + ['diambil_pada' => $sekarang], $data['harian']);

            // sub_total dan angka Analytics berbeda sumber: masing-masing hanya memperbarui kolomnya.
            foreach (array_chunk($harian, 1000) as $potongan) {
                StatistikKanalHarian::upsert(
                    $potongan,
                    [...$kunci, 'tanggal'],
                    ['views', 'menit_ditonton', 'sub_masuk', 'sub_keluar', 'diambil_pada'],
                );
            }

            if ($data['kanal']['sub_total'] !== null) {
                StatistikKanalHarian::upsert(
                    [$milik + [
                        'tanggal' => $hariIni,
                        'sub_total' => $data['kanal']['sub_total'],
                        'diambil_pada' => $sekarang,
                    ]],
                    [...$kunci, 'tanggal'],
                    ['sub_total', 'diambil_pada'],
                );
            }

            RingkasanPeriode::upsert(
                array_map(fn (array $b) => $b + $milik + ['diambil_pada' => $sekarang], $data['ringkasan']),
                [...$kunci, 'periode', 'sampai_tanggal'],
                ['views', 'menit_ditonton', 'sub_masuk', 'sub_keluar', 'diambil_pada'],
            );

            $this->simpanVideo($terkini, $data);
            $this->simpanRingkasanVideo($terkini, $data['ringkasanVideo']);

            return true;
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function simpanVideo(Kanal $kanal, array $data): void
    {
        if ($data['unggahan'] === null) {
            return;
        }

        // Daftar tidak utuh atau kosong tidak membuktikan video hilang; yang terhapus ikut statistiknya.
        if ($data['unggahan']['utuh'] && $data['unggahan']['id'] !== []) {
            $this->hapus->videoHilang($kanal, $data['unggahan']['id']);
        }

        $sekarang = now();
        $milik = ['user_id' => $kanal->user_id, 'kanal_id' => $kanal->id];

        foreach (array_chunk($data['video'], 1000) as $potongan) {
            Video::upsert(
                array_map(fn (array $v) => $v + $milik + ['metadata_diambil_pada' => $sekarang], $potongan),
                ['kanal_id', 'user_id', 'youtube_video_id'],
                ['judul', 'thumbnail_url', 'terbit_pada', 'durasi', 'metadata_diambil_pada'],
            );
        }

        $idVideo = Video::where('kanal_id', $kanal->id)->pluck('id', 'youtube_video_id');
        $baris = [];

        foreach ($data['harianVideo'] as $isi) {
            $id = $idVideo->get($isi['video']);

            if ($id !== null) {
                unset($isi['video']);
                $baris[] = $isi + ['video_id' => $id, 'user_id' => $kanal->user_id, 'diambil_pada' => $sekarang];
            }
        }

        foreach (array_chunk($baris, 1000) as $potongan) {
            StatistikVideoHarian::upsert(
                $potongan,
                ['video_id', 'user_id', 'tanggal'],
                ['views', 'menit_ditonton', 'sub_masuk', 'diambil_pada'],
            );
        }
    }

    /**
     * Mengganti seluruh baris periode kanal ini; video yang tidak lagi ada di laporan menjadi tanpa angka.
     *
     * @param  list<array<string, int|string|null>>|null  $ringkasan  null: laporan gagal atau belum ada data
     */
    private function simpanRingkasanVideo(Kanal $kanal, ?array $ringkasan): void
    {
        if ($ringkasan === null) {
            return;
        }

        $idVideo = Video::where('kanal_id', $kanal->id)->pluck('id', 'youtube_video_id');
        RingkasanVideo::whereIn('video_id', $idVideo->values())->delete();

        $sekarang = now();
        $baris = [];

        foreach ($ringkasan as $isi) {
            $id = $idVideo->get($isi['video']);

            if ($id !== null) {
                unset($isi['video']);
                $baris[] = $isi + ['video_id' => $id, 'user_id' => $kanal->user_id, 'diambil_pada' => $sekarang];
            }
        }

        foreach (array_chunk($baris, 1000) as $potongan) {
            RingkasanVideo::insert($potongan);
        }
    }

    private function tutup(RekamJalan $jalan, string $status, ?string $sebab): void
    {
        $jalan->update(['status' => $status, 'sebab' => $sebab, 'selesai_pada' => now()]);
    }

    /**
     * Kode saja: pesan galat bisa memuat isi data.
     */
    private function sebab(Throwable $e): string
    {
        if (! $e instanceof GalatGoogle) {
            return 'galat_lain';
        }

        $kuota = ['quotaExceeded', 'dailyLimitExceeded', 'rateLimitExceeded', 'userRateLimitExceeded'];

        return match (true) {
            // Google menjawab, tetapi isinya tidak bisa dipakai (cacat atau kanal lain).
            $e->status >= 200 && $e->status < 300 => 'galat_lain',
            $e->status === 429, in_array($e->kodeGoogle, $kuota, true) => 'kuota_google',
            $e->status >= 400 && $e->status < 500 => 'ditolak_google',
            default => 'gagal_google',
        };
    }
}
