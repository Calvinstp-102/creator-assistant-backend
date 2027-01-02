<?php

namespace App\Http\Controllers\Episode;

use App\Http\Controllers\Episode\Helper\LayananPersiapan;
use App\Http\Controllers\Kanal\Helper\LayananRekam;
use App\Http\Controllers\Umum\Controller;
use App\Models\Episode\TahapPersiapan;
use App\Models\Kanal\Kanal;
use App\Models\Kanal\StatistikVideoHarian;
use App\Models\Kanal\Video;
use App\Models\Rencana\KalenderItem;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Persiapan dan angka satu episode (item kalender).
 */
class EpisodeController extends Controller
{
    public function tahap(string $id): JsonResponse
    {
        $item = KalenderItem::where('uuid', $id)->firstOrFail();
        Gate::authorize('view', $item);

        return $this->daftarTahap($item);
    }

    public function siapkan(string $id, LayananPersiapan $persiapan): JsonResponse
    {
        $item = DB::transaction(function () use ($id, $persiapan): KalenderItem {
            $item = KalenderItem::where('uuid', $id)->lockForUpdate()->firstOrFail();
            Gate::authorize('update', $item);
            abort_if($item->status !== KalenderItem::DIJADWALKAN || $item->jadwal_pada === null, 422);
            $persiapan->siapkan($item);

            return $item;
        });

        return $this->daftarTahap($item);
    }

    public function ubahTahap(string $id, string $tahap, Request $request): JsonResponse
    {
        $baris = DB::transaction(function () use ($id, $tahap, $request): TahapPersiapan {
            $item = KalenderItem::where('uuid', $id)->lockForUpdate()->firstOrFail();
            Gate::authorize('update', $item);
            $baris = TahapPersiapan::where('kalender_item_id', $item->id)->where('tahap', $tahap)->firstOrFail();

            $isian = $request->validate([
                'tenggat' => ['sometimes', 'required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01'],
                'selesai' => ['sometimes', 'required', 'boolean'],
                'daftar_periksa' => ['sometimes', 'array', 'list', 'max:30'],
                'daftar_periksa.*' => ['array'],
                'daftar_periksa.*.teks' => ['required', 'string', 'max:200'],
                'daftar_periksa.*.selesai' => ['required', 'boolean'],
            ], [
                'tenggat.*' => 'Tanggal tenggat tidak valid.',
                'selesai.*' => 'Tanda selesai tidak valid.',
                'daftar_periksa.*' => 'Daftar periksa paling banyak 30 butir, tiap butir berisi teks paling panjang 200 huruf.',
            ]);

            if (isset($isian['tenggat'])) {
                // Klip dan bagikan memang sesudah terbit.
                if (isset(TahapPersiapan::SEBELUM_TAYANG[$tahap]) && $item->jadwal_pada !== null && $isian['tenggat'] > $item->jadwal_pada) {
                    throw ValidationException::withMessages(['tenggat' => 'Tenggat tidak boleh sesudah tanggal jadwal.']);
                }

                $baris->tenggat = $isian['tenggat'];
            }

            if (isset($isian['selesai'])) {
                // Waktu selesai pertama dipertahankan.
                $baris->selesai_pada = $isian['selesai'] ? ($baris->selesai_pada ?? now()) : null;
            }

            if ($request->has('daftar_periksa')) {
                $baris->daftar_periksa = array_values(array_map(
                    fn (array $b): array => ['teks' => (string) $b['teks'], 'selesai' => (bool) $b['selesai']],
                    $isian['daftar_periksa'] ?? [],
                ));
            }

            $baris->save();

            return $baris;
        });

        return $this->sukses($baris->ringkas());
    }

    public function angka(string $id): JsonResponse
    {
        $item = KalenderItem::where('uuid', $id)->firstOrFail();
        Gate::authorize('view', $item);
        $video = $item->video_id === null ? null : Video::find($item->video_id);

        if ($video === null) {
            return $this->suksesData(['video' => null, 'hari1' => null, 'hari7' => null], null, 'kosong');
        }

        // Tanggal data memakai waktu Pasifik; metadata yang sudah dikosongkan diganti tanggal terbit di kalender.
        $terbitVideo = $video->getAttribute('terbit_pada');
        $hari1 = CarbonImmutable::parse(is_string($terbitVideo)
            ? CarbonImmutable::parse($terbitVideo, 'UTC')->setTimezone('America/Los_Angeles')->toDateString()
            : (string) $item->terbit_pada);

        $angka = function (CarbonImmutable $tanggal) use ($video): ?array {
            $s = StatistikVideoHarian::where('video_id', $video->getKey())->where('tanggal', $tanggal->toDateString())->first();

            return $s === null ? null : [
                'tanggal' => $tanggal->toDateString(),
                'views' => $s->getAttribute('views'),
                'menit_ditonton' => $s->getAttribute('menit_ditonton'),
                'sub_masuk' => $s->getAttribute('sub_masuk'),
            ];
        };
        $hasil = ['hari1' => $angka($hari1), 'hari7' => $angka($hari1->addDays(6))];
        $ada = count(array_filter($hasil));
        $kanal = Kanal::whereKey($video->getAttribute('kanal_id'))->firstOrFail();
        $judul = $video->getAttribute('judul');

        return $this->suksesData(
            ['video' => ['id' => $video->getAttribute('uuid'), 'judul' => $judul, ...$video->gambar()]] + $hasil,
            LayananRekam::dataSampai($kanal),
            match ($ada) {
                0 => 'kosong',
                1 => 'tipis',
                default => 'cukup',
            },
        );
    }

    private function daftarTahap(KalenderItem $item): JsonResponse
    {
        $items = TahapPersiapan::where('kalender_item_id', $item->id)->get()
            ->sortBy(fn (TahapPersiapan $t) => array_search($t->tahap, TahapPersiapan::URUTAN, true))
            ->map(fn (TahapPersiapan $t) => $t->ringkas())
            ->values();

        return $this->sukses(['items' => $items], kecukupan: $items->isEmpty() ? 'kosong' : 'cukup');
    }
}
