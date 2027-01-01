<?php

namespace App\Http\Controllers\Tanya\Helper;

use App\Http\Controllers\Dashboard\Helper\LayananData;
use App\Http\Controllers\Kanal\Helper\LayananRekam;
use App\Http\Controllers\Umum\Helper\Modul;
use App\Http\Controllers\Umum\Helper\Tanggal;
use App\Models\Kanal\Kanal;
use App\Models\Kanal\RingkasanPeriode;
use App\Models\Kanal\RingkasanVideo;
use App\Models\Kanal\Video;
use App\Models\Rencana\KalenderItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Alat baca saja untuk chat. Kanal dan pengguna datang dari sesi, tidak pernah dari argumen model;
 * semua method bekerja atas pengguna aktif.
 */
class AlatChat
{
    private const HARI_NILAI_USULAN = 14;

    private const VIDEO_PER_HALAMAN = 10;

    private const MAKS_ITEM_JADWAL = 20;

    private const BYTE_JUDUL = 150;

    private const KOLOM_ANGKA = ['views', 'menit_ditonton', 'sub_masuk'];

    /** Modul pemilik data tiap alat: modul mati berarti datanya tidak dikirim ke penyedia AI. */
    private const MODUL = [
        'ringkasan_kanal' => 'dashboard',
        'daftar_video' => 'dashboard',
        'detail_video' => 'dashboard',
        'jadwal_konten' => 'rencana',
    ];

    public function __construct(private readonly LayananData $data) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function definisi(): array
    {
        $periode = ['type' => 'integer', 'enum' => RingkasanPeriode::PERIODE, 'description' => 'Jumlah hari, bawaan 28'];
        $objek = fn (array $isian, array $wajib = []) => [
            'type' => 'object', 'properties' => $isian === [] ? (object) [] : $isian, 'required' => $wajib, 'additionalProperties' => false,
        ];

        $semua = [
            [
                'name' => 'ringkasan_kanal',
                'description' => 'Angka kanal pengguna untuk satu periode yang berakhir di tanggal data terakhir: views, menit ditonton, subscriber masuk dan keluar, total subscriber. Periode 7 juga memuat angka per hari.',
                'inputSchema' => $objek(['periode' => $periode]),
            ],
            [
                'name' => 'daftar_video',
                'description' => 'Video kanal pengguna dengan angka per periode, 10 per halaman, urut menurun.',
                'inputSchema' => $objek([
                    'periode' => $periode,
                    'urut' => ['type' => 'string', 'enum' => array_keys(LayananData::URUT), 'description' => 'Bawaan views'],
                    'halaman' => ['type' => 'integer', 'description' => 'Mulai 1'],
                ]),
            ],
            [
                'name' => 'detail_video',
                'description' => 'Satu video milik pengguna beserta angkanya untuk periode 7, 28, dan 90 hari. id diambil dari daftar_video.',
                'inputSchema' => $objek(['id' => ['type' => 'string']], ['id']),
            ],
            [
                'name' => 'jadwal_konten',
                'description' => 'Kalender konten pengguna: judul rencana, tanggal jadwal, status, tanggal terbit.',
                'inputSchema' => $objek([]),
            ],
        ];

        return array_values(array_filter($semua, fn (array $alat) => $this->menyala($alat['name'])));
    }

    private function menyala(string $nama): bool
    {
        return isset(self::MODUL[$nama]) && Modul::aktif(self::MODUL[$nama]);
    }

    /**
     * Argumen dari model tidak dipercaya: nilai di luar pilihan diganti bawaan.
     *
     * @param  array<mixed>  $input
     * @return array{data: array<string, mixed>, tabel: array{judul: string, kolom: list<string>, baris: list<list<int|string|null>>}|null, judul: list<string>, judul_pada: string|null}
     */
    public function jalankan(string $nama, array $input, Kanal $kanal, string $zona): array
    {
        $periode = in_array($input['periode'] ?? null, RingkasanPeriode::PERIODE, true) ? $input['periode'] : 28;

        // Model bisa memanggil alat yang tidak ditawarkan, mis. nama yang dibaca dari riwayat.
        return match ($this->menyala($nama) ? $nama : '') {
            'ringkasan_kanal' => $this->ringkasan($kanal, $periode, $zona),
            'daftar_video' => $this->daftarVideo($kanal, $periode, $input, $zona),
            'detail_video' => $this->detailVideo($kanal, $input['id'] ?? null, $zona),
            'jadwal_konten' => $this->jadwal($zona),
            default => $this->hasil(['galat' => 'alat tidak dikenal']),
        };
    }

    /** @return array{data: array<string, mixed>, tabel: array{judul: string, kolom: list<string>, baris: list<list<int|string|null>>}|null, judul: list<string>, judul_pada: string|null} */
    private function ringkasan(Kanal $kanal, int $periode, string $zona): array
    {
        $r = $this->data->ringkasan($kanal, $periode);
        $agregat = $r['data']['agregat'];
        $total = $r['data']['sub_total'];
        $baris = [];

        foreach (['views', 'menit_ditonton', 'sub_masuk', 'sub_keluar'] as $kolom) {
            $baris[] = [$kolom, $agregat[$kolom] ?? null];
        }

        $baris[] = ['total_subscriber', $total['nilai'] ?? null];
        $data = $this->konteks($zona, $r['sampai'], $r['kecukupan']) + [
            'periode_hari' => $periode,
            'angka' => $agregat,
            'total_subscriber' => $total,
        ];

        if ($periode === 7) {
            // Bahan model tidak ikut bertambah bersama API dashboard (subscriber harian).
            $data['harian'] = array_map(fn (array $h) => Arr::only($h, ['tanggal', 'views', 'menit_ditonton']), $r['data']['harian']);
        }

        return $this->hasil($data, [
            'judul' => "Kanal, {$periode} hari sampai ".$this->sampai($r['sampai']),
            'kolom' => ['Metrik', 'Nilai'],
            'baris' => $baris,
        ]);
    }

    /**
     * @param  array<mixed>  $input
     * @return array{data: array<string, mixed>, tabel: array{judul: string, kolom: list<string>, baris: list<list<int|string|null>>}|null, judul: list<string>, judul_pada: string|null}
     */
    private function daftarVideo(Kanal $kanal, int $periode, array $input, string $zona): array
    {
        $urut = is_string($input['urut'] ?? null) && isset(LayananData::URUT[$input['urut']]) ? $input['urut'] : 'views';
        $halaman = is_int($input['halaman'] ?? null) ? max(1, min($input['halaman'], 1000)) : 1;
        $r = $this->data->video($kanal, $periode, $urut, $halaman, self::VIDEO_PER_HALAMAN);
        $items = array_map(fn (array $v) => [
            'id' => $v['id'],
            'judul' => $this->judul($v['judul']),
            'tanggal_terbit' => $this->tanggal($v['terbit_pada'], $zona),
            'durasi_detik' => $v['durasi'],
            'views' => $v['views'],
            'menit_ditonton' => $v['menit_ditonton'],
            'sub_masuk' => $v['sub_masuk'],
        ], $r['items']);

        return $this->hasil(
            $this->konteks($zona, $r['sampai'], $this->kecukupanVideo($kanal, $periode, $r['total'])) + [
                'periode_hari' => $periode,
                'urut' => $urut,
                'halaman' => $halaman,
                'jumlah_video' => $r['total'],
                'video' => $items,
            ],
            [
                'judul' => "Video, {$periode} hari sampai ".$this->sampai($r['sampai']),
                'kolom' => ['Judul', 'Terbit', ...self::KOLOM_ANGKA],
                'baris' => array_map(fn (array $v) => [$v['judul'], $v['tanggal_terbit'], $v['views'], $v['menit_ditonton'], $v['sub_masuk']], $items),
            ],
            array_column($items, 'judul'),
            array_column($r['items'], 'metadata_diambil_pada'),
        );
    }

    /** @return array{data: array<string, mixed>, tabel: array{judul: string, kolom: list<string>, baris: list<list<int|string|null>>}|null, judul: list<string>, judul_pada: string|null} */
    private function detailVideo(Kanal $kanal, mixed $id, string $zona): array
    {
        // Video orang lain tidak lolos scope pengguna: jawabannya sama dengan tidak ada.
        $video = is_string($id) && Str::isUuid($id) ? Video::where('kanal_id', $kanal->id)->where('uuid', $id)->first() : null;

        if ($video === null) {
            return $this->hasil(['galat' => 'tidak ditemukan']);
        }

        $sampai = LayananRekam::dataSampai($kanal);
        $angka = RingkasanVideo::where('video_id', $video->getKey())->where('sampai_tanggal', $sampai)->get()->keyBy('periode');
        $periode = [];
        $baris = [];

        foreach (RingkasanPeriode::PERIODE as $p) {
            $satu = [];

            foreach (self::KOLOM_ANGKA as $kolom) {
                $satu[$kolom] = $angka->get($p)?->getAttribute($kolom);
            }

            $periode[] = ['periode_hari' => $p] + $satu;
            $baris[] = [$p, ...array_values($satu)];
        }

        $judul = $this->judul($video->getAttribute('judul'));

        return $this->hasil(
            $this->konteks($zona, $sampai, $this->kecukupanVideo($kanal, 28, 1)) + [
                'id' => $video->getAttribute('uuid'),
                'judul' => $judul,
                'tanggal_terbit' => $this->tanggal($video->getAttribute('terbit_pada'), $zona),
                'durasi_detik' => $video->getAttribute('durasi'),
                'per_periode' => $periode,
            ],
            ['judul' => 'Video: '.($judul ?? '-'), 'kolom' => ['Periode (hari)', ...self::KOLOM_ANGKA], 'baris' => $baris],
            [$judul],
            [$video->getAttribute('metadata_diambil_pada')],
        );
    }

    /** @return array{data: array<string, mixed>, tabel: array{judul: string, kolom: list<string>, baris: list<list<int|string|null>>}|null, judul: list<string>, judul_pada: string|null} */
    private function jadwal(string $zona): array
    {
        $items = KalenderItem::orderByRaw('jadwal_pada desc nulls first')->orderByDesc('id')
            ->limit(self::MAKS_ITEM_JADWAL)->get()
            ->map(fn (KalenderItem $k) => [
                'judul' => $this->judul($k->judul),
                'jadwal_pada' => $k->jadwal_pada,
                'status' => $k->status,
                'terbit_pada' => $k->terbit_pada,
            ])->values()->all();
        $jumlah = KalenderItem::count();

        return $this->hasil(
            [
                'hari_ini' => CarbonImmutable::now($zona)->toDateString(),
                'kecukupan' => $jumlah === 0 ? 'kosong' : 'cukup',
                'jumlah_item' => $jumlah,
                'item' => $items,
            ],
            [
                'judul' => 'Jadwal konten',
                'kolom' => ['Judul', 'Jadwal', 'Status', 'Terbit'],
                'baris' => array_values(array_map(fn (array $i) => [$i['judul'], $i['jadwal_pada'], $i['status'], $i['terbit_pada']], $items)),
            ],
            array_column($items, 'judul'),
        );
    }

    /**
     * Konteks yang membuat tanggal pada saran punya sumber.
     *
     * @return array<string, mixed>
     */
    private function konteks(string $zona, ?string $sampai, string $kecukupan): array
    {
        $hariIni = CarbonImmutable::now($zona)->startOfDay();

        return [
            'kecukupan' => $kecukupan,
            'data_sampai' => $sampai,
            'hari_ini' => $hariIni->toDateString(),
            'tanggal_nilai_usulan' => $hariIni->addDays(self::HARI_NILAI_USULAN)->toDateString(),
            'jarak_tanggal_nilai_hari' => self::HARI_NILAI_USULAN,
        ];
    }

    private function kecukupanVideo(Kanal $kanal, int $periode, int $total): string
    {
        return $total === 0 ? 'kosong' : $this->data->ringkasan($kanal, $periode)['kecukupan'];
    }

    private function sampai(?string $tanggal): string
    {
        return $tanggal === null ? '-' : Tanggal::indonesia($tanggal);
    }

    private function judul(mixed $judul): ?string
    {
        return is_string($judul) ? mb_strcut($judul, 0, self::BYTE_JUDUL) : null;
    }

    private function tanggal(mixed $waktu, string $zona): ?string
    {
        return is_string($waktu) ? CarbonImmutable::parse($waktu, 'UTC')->setTimezone($zona)->toDateString() : null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array{judul: string, kolom: list<string>, baris: list<list<int|string|null>>}|null  $tabel
     * @param  array<mixed>  $judul
     * @param  array<mixed>  $diambil  waktu metadata tiap video yang ikut dibaca
     * @return array{data: array<string, mixed>, tabel: array{judul: string, kolom: list<string>, baris: list<list<int|string|null>>}|null, judul: list<string>, judul_pada: string|null}
     */
    private function hasil(array $data, ?array $tabel = null, array $judul = [], array $diambil = []): array
    {
        $diambil = array_filter($diambil, is_string(...));

        return [
            'data' => $data,
            'tabel' => $tabel,
            'judul' => array_values(array_filter($judul, is_string(...))),
            'judul_pada' => $diambil === [] ? null : min($diambil),
        ];
    }
}
