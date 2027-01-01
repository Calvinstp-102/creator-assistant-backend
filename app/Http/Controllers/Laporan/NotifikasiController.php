<?php

namespace App\Http\Controllers\Laporan;

use App\Http\Controllers\Umum\Controller;
use App\Models\Episode\Ide;
use App\Models\Laporan\LaporanMingguan;
use App\Models\Laporan\Notifikasi;
use App\Models\Rencana\KalenderItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

class NotifikasiController extends Controller
{
    private const PER_HALAMAN = 25;

    /** Kunci data yang tersimpan sebagai primary key => modelnya. */
    private const RUJUKAN = ['laporan_id' => LaporanMingguan::class, 'kalender_item_id' => KalenderItem::class, 'ide_id' => Ide::class];

    public function daftar(Request $request): JsonResponse
    {
        $halaman = (int) ($request->validate(
            ['halaman' => ['sometimes', 'integer', 'min:1', 'max:1000000']],
            ['halaman.*' => 'Halaman tidak valid.'],
        )['halaman'] ?? 1);

        $total = Notifikasi::count();
        $baris = Notifikasi::orderByDesc('dibuat_pada')->orderByDesc('id')->forPage($halaman, self::PER_HALAMAN)->get();
        $uuid = [];

        foreach (self::RUJUKAN as $kunci => $model) {
            $uuid[$kunci] = $model::whereKey($baris->pluck("data.{$kunci}")->filter()->values()->all())->pluck('uuid', 'id');
        }

        $items = $baris->map(fn (Notifikasi $n) => [
            'id' => $n->uuid,
            'jenis' => $n->jenis,
            'data' => $this->data($n, $uuid),
            'dibaca_pada' => $n->dibaca_pada?->toIso8601String(),
            'dibuat_pada' => $n->dibuat_pada->toIso8601String(),
        ]);

        return $this->sukses([
            'items' => $items,
            'halaman' => $halaman,
            'total_halaman' => (int) ceil($total / self::PER_HALAMAN),
            'total' => $total,
            'belum_dibaca' => Notifikasi::whereNull('dibaca_pada')->count(),
        ], kecukupan: $total === 0 ? 'kosong' : 'cukup');
    }

    public function baca(string $id): Response
    {
        $notifikasi = Notifikasi::where('uuid', $id)->firstOrFail();
        Gate::authorize('update', $notifikasi);

        // Waktu baca pertama dipertahankan.
        Notifikasi::whereKey($notifikasi->id)->whereNull('dibaca_pada')->update(['dibaca_pada' => now()]);

        return response()->noContent();
    }

    /**
     * Primary key diganti uuid; null bila yang dirujuk sudah dihapus.
     *
     * @param  array<string, Collection<array-key, mixed>>  $uuid
     * @return array<string, mixed>
     */
    private function data(Notifikasi $n, array $uuid): array
    {
        $data = Arr::except($n->data, 'email_tertunda');

        foreach ($uuid as $kunci => $peta) {
            if (array_key_exists($kunci, $data)) {
                $data[$kunci] = $peta->get($data[$kunci]);
            }
        }

        return $data;
    }
}
