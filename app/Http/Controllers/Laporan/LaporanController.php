<?php

namespace App\Http\Controllers\Laporan;

use App\Http\Controllers\Umum\Controller;
use App\Models\Kanal\Kanal;
use App\Models\Kanal\Video;
use App\Models\Laporan\LaporanMingguan;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LaporanController extends Controller
{
    private const PER_HALAMAN = 10;

    public function daftar(Request $request): JsonResponse
    {
        $halaman = (int) ($request->validate(
            ['halaman' => ['sometimes', 'integer', 'min:1', 'max:1000000']],
            ['halaman.*' => 'Halaman tidak valid.'],
        )['halaman'] ?? 1);

        $total = LaporanMingguan::count();
        $terbaru = LaporanMingguan::max('sampai');
        $laporan = LaporanMingguan::orderByDesc('minggu')->orderByDesc('id')->forPage($halaman, self::PER_HALAMAN)->get();
        // Judul dibaca saat ditampilkan; video yang sudah hilang dilewati.
        $video = Video::whereIn('id', $laporan->flatMap(fn (LaporanMingguan $l) => $l->angka['video'])->all())
            ->orderBy('terbit_pada')->get();

        $kanal = Kanal::whereKey($laporan->pluck('kanal_id')->all())->pluck('uuid', 'id');

        $items = $laporan->map(fn (LaporanMingguan $l) => [
            'id' => $l->uuid,
            'kanal_id' => $kanal->get($l->kanal_id),
            'minggu' => $l->minggu,
            'sampai' => $l->sampai,
            'minggu_ini' => LaporanMingguan::urutAngka($l->angka['minggu_ini']),
            'minggu_lalu' => LaporanMingguan::urutAngka($l->angka['minggu_lalu']),
            'video_terbit' => $video->whereIn('id', $l->angka['video'])->values()->map(function (Video $v): array {
                $terbit = $v->getAttribute('terbit_pada');

                return [
                    'id' => $v->getAttribute('uuid'),
                    'judul' => $v->getAttribute('judul'),
                    ...$v->gambar(),
                    'terbit_pada' => is_string($terbit) ? CarbonImmutable::parse($terbit, 'UTC')->toIso8601String() : null,
                ];
            }),
            'narasi' => $l->narasi,
            'narasi_dari_ai' => $l->narasi_dari_ai,
            'terkirim_pada' => $l->terkirim_pada?->toIso8601String(),
        ]);

        return $this->suksesData([
            'items' => $items,
            'halaman' => $halaman,
            'total_halaman' => (int) ceil($total / self::PER_HALAMAN),
            'total' => $total,
        ], is_string($terbaru) ? $terbaru : null, $total === 0 ? 'kosong' : 'cukup');
    }
}
