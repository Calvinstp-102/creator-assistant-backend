<?php

namespace App\Http\Controllers;

use App\Layanan\LayananRekam;
use App\Models\Kanal;
use App\Models\RingkasanPeriode;
use App\Models\StatistikKanalHarian;
use App\Models\Video;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Angka diteruskan dari sumber: tidak dijumlahkan, tidak diturunkan.
 */
class DataKanalController extends Controller
{
    private const PERIODE_BAWAAN = 28;

    private const PER_HALAMAN = 25;

    /** Pilihan urut => kolom. */
    private const URUT = [
        'views' => 'ringkasan_video.views',
        'menit_ditonton' => 'ringkasan_video.menit_ditonton',
        'sub_masuk' => 'ringkasan_video.sub_masuk',
        'terbit_pada' => 'video.terbit_pada',
    ];

    public function ringkasan(string $id, Request $request): JsonResponse
    {
        $kanal = $this->kanal($id);
        $periode = (int) ($request->validate($this->aturanPeriode())['periode'] ?? self::PERIODE_BAWAAN);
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
                ->get(['tanggal', 'views', 'menit_ditonton'])
                ->map(fn (StatistikKanalHarian $h) => $h->only(['tanggal', 'views', 'menit_ditonton']))
                ->all();

            // Sumber mengirim hari tanpa tontonan sebagai 0, jadi yang dicari hari dengan views di atas 0.
            $pertama = StatistikKanalHarian::where('kanal_id', $kanal->id)->where('views', '>', 0)->min('tanggal');
            $kecukupan = is_string($pertama) && $pertama <= $awal ? 'cukup' : 'tipis';
        }

        return $this->suksesData([
            'periode' => $periode,
            'sampai_tanggal' => $sampai,
            'agregat' => $agregat,
            'sub_total' => $total === null ? null : [
                'nilai' => $total->getAttribute('sub_total'),
                'tanggal' => $total->getAttribute('tanggal'),
            ],
            'harian' => $harian,
        ], $sampai, $kecukupan);
    }

    public function video(string $id, Request $request): JsonResponse
    {
        $kanal = $this->kanal($id);
        $isian = $request->validate($this->aturanPeriode() + [
            'urut' => ['sometimes', 'string', Rule::in(array_keys(self::URUT))],
            // Batas atas mencegah offset meluap.
            'halaman' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
        ]);

        $periode = (int) ($isian['periode'] ?? self::PERIODE_BAWAAN);
        $urut = self::URUT[$isian['urut'] ?? 'views'];
        $halaman = (int) ($isian['halaman'] ?? 1);
        $sampai = LayananRekam::dataSampai($kanal);
        $total = Video::where('kanal_id', $kanal->id)->count();

        // Baris dengan tanggal lain (laporan terakhir gagal) tidak dicampur: tampil tanpa angka.
        $items = Video::where('video.kanal_id', $kanal->id)
            ->leftJoin('ringkasan_video', fn (JoinClause $gabung) => $gabung
                ->on('ringkasan_video.video_id', '=', 'video.id')
                ->on('ringkasan_video.user_id', '=', 'video.user_id')
                ->where('ringkasan_video.periode', $periode)
                ->where('ringkasan_video.sampai_tanggal', $sampai))
            ->orderByRaw("{$urut} desc nulls last")
            ->orderByDesc('video.id')
            ->forPage($halaman, self::PER_HALAMAN)
            ->get([
                'video.id', 'video.judul', 'video.terbit_pada', 'video.durasi',
                'ringkasan_video.views', 'ringkasan_video.menit_ditonton', 'ringkasan_video.sub_masuk',
            ])
            ->map(function (Video $v): array {
                $terbit = $v->getAttribute('terbit_pada');

                return [
                    'id' => $v->getAttribute('id'),
                    'judul' => $v->getAttribute('judul'),
                    // Disimpan sebagai UTC.
                    'terbit_pada' => is_string($terbit) ? CarbonImmutable::parse($terbit, 'UTC')->toIso8601String() : null,
                    'durasi' => $v->getAttribute('durasi'),
                    'views' => $v->getAttribute('views'),
                    'menit_ditonton' => $v->getAttribute('menit_ditonton'),
                    'sub_masuk' => $v->getAttribute('sub_masuk'),
                ];
            });

        return $this->suksesData([
            'items' => $items,
            'halaman' => $halaman,
            'total_halaman' => (int) ceil($total / self::PER_HALAMAN),
            'total' => $total,
        ], $sampai, $total === 0 ? 'kosong' : 'cukup');
    }

    private function kanal(string $id): Kanal
    {
        $kanal = Kanal::findOrFail((int) $id);
        Gate::authorize('view', $kanal);

        return $kanal;
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function aturanPeriode(): array
    {
        return ['periode' => ['sometimes', 'integer', Rule::in(RingkasanPeriode::PERIODE)]];
    }
}
