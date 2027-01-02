<?php

namespace App\Http\Controllers\Dashboard\Helper;

use App\Http\Controllers\Kanal\Helper\LayananRekam;
use App\Models\Kanal\Kanal;
use App\Models\Kanal\RingkasanPeriode;
use App\Models\Kanal\StatistikKanalHarian;
use App\Models\Kanal\Video;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * Sumber angka bersama dashboard dan chat. Angka diteruskan dari sumber: tidak dijumlahkan,
 * tidak diturunkan. Semua method bekerja atas pengguna aktif.
 */
class LayananData
{
    /** Pilihan urut => kolom. */
    public const URUT = [
        'views' => 'ringkasan_video.views',
        'menit_ditonton' => 'ringkasan_video.menit_ditonton',
        'sub_masuk' => 'ringkasan_video.sub_masuk',
        'terbit_pada' => 'video.terbit_pada',
    ];

    /**
     * @return array{data: array<string, mixed>, sampai: string|null, kecukupan: string}
     */
    public function ringkasan(Kanal $kanal, int $periode): array
    {
        $sampai = LayananRekam::dataSampai($kanal);
        $total = StatistikKanalHarian::where('kanal_id', $kanal->id)->whereNotNull('sub_total')->orderByDesc('tanggal')->first();

        $agregat = null;
        $harian = [];
        $kecukupan = 'kosong';

        if ($sampai !== null) {
            $awal = CarbonImmutable::parse($sampai)->subDays($periode - 1)->toDateString();

            $baris = RingkasanPeriode::where('kanal_id', $kanal->id)
                ->where('periode', $periode)
                ->where('sampai_tanggal', $sampai)
                ->first();

            $agregat = $baris?->only(['views', 'menit_ditonton', 'sub_masuk', 'sub_keluar']);

            // Baris yang hanya memuat total subscriber bukan hari yang ada datanya.
            $harian = StatistikKanalHarian::where('kanal_id', $kanal->id)
                ->whereBetween('tanggal', [$awal, $sampai])
                ->where(fn (Builder $k) => $k->whereNotNull('views')->orWhereNotNull('menit_ditonton'))
                ->orderBy('tanggal')
                ->get(['tanggal', 'views', 'menit_ditonton', 'sub_masuk', 'sub_keluar'])
                ->map(fn (StatistikKanalHarian $h) => $h->only(['tanggal', 'views', 'menit_ditonton', 'sub_masuk', 'sub_keluar']))
                ->all();

            // Sumber mengirim hari tanpa tontonan sebagai 0, jadi yang dicari hari dengan views di atas 0.
            $pertama = StatistikKanalHarian::where('kanal_id', $kanal->id)->where('views', '>', 0)->min('tanggal');
            $kecukupan = is_string($pertama) && $pertama <= $awal ? 'cukup' : 'tipis';
        }

        return [
            'data' => [
                'periode' => $periode,
                'sampai_tanggal' => $sampai,
                'agregat' => $agregat,
                'sub_total' => $total === null ? null : [
                    'nilai' => $total->getAttribute('sub_total'),
                    'tanggal' => $total->getAttribute('tanggal'),
                ],
                'harian' => $harian,
            ],
            'sampai' => $sampai,
            'kecukupan' => $kecukupan,
        ];
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int, sampai: string|null}
     */
    public function video(Kanal $kanal, int $periode, string $urut, int $halaman, int $perHalaman): array
    {
        $sampai = LayananRekam::dataSampai($kanal);
        $kolom = self::URUT[$urut];

        // Baris dengan tanggal lain (laporan terakhir gagal) tidak dicampur: tampil tanpa angka.
        $items = Video::where('video.kanal_id', $kanal->id)
            ->leftJoin('ringkasan_video', fn (JoinClause $gabung) => $gabung
                ->on('ringkasan_video.video_id', '=', 'video.id')
                ->on('ringkasan_video.user_id', '=', 'video.user_id')
                ->where('ringkasan_video.periode', $periode)
                ->where('ringkasan_video.sampai_tanggal', $sampai))
            ->orderByRaw("{$kolom} desc nulls last")
            ->orderByDesc('video.id')
            ->forPage($halaman, $perHalaman)
            ->get([
                'video.uuid', 'video.judul', 'video.terbit_pada', 'video.durasi', 'video.metadata_diambil_pada',
                'video.thumbnail_url', 'video.youtube_video_id',
                'ringkasan_video.views', 'ringkasan_video.menit_ditonton', 'ringkasan_video.sub_masuk',
            ])
            ->map(function (Video $v): array {
                $terbit = $v->getAttribute('terbit_pada');

                return [
                    'id' => $v->getAttribute('uuid'),
                    'judul' => $v->getAttribute('judul'),
                    ...$v->gambar(),
                    // Disimpan sebagai UTC.
                    'terbit_pada' => is_string($terbit) ? CarbonImmutable::parse($terbit, 'UTC')->toIso8601String() : null,
                    'durasi' => $v->getAttribute('durasi'),
                    'views' => $v->getAttribute('views'),
                    'menit_ditonton' => $v->getAttribute('menit_ditonton'),
                    'sub_masuk' => $v->getAttribute('sub_masuk'),
                    'metadata_diambil_pada' => $v->getAttribute('metadata_diambil_pada'),
                ];
            });

        return [
            'items' => array_values($items->all()),
            'total' => Video::where('kanal_id', $kanal->id)->count(),
            'sampai' => $sampai,
        ];
    }
}
