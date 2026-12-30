<?php

namespace App\Http\Controllers;

use App\Models\KalenderItem;
use App\Models\Notifikasi;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class KalenderController extends Controller
{
    private const PER_HALAMAN = 25;

    private const MAKS_BULAN = 200;

    public function daftar(Request $request): JsonResponse
    {
        $halaman = (int) ($request->validate(
            ['halaman' => ['sometimes', 'integer', 'min:1', 'max:1000000']],
            ['halaman.*' => 'Halaman tidak valid.'],
        )['halaman'] ?? 1);

        $total = KalenderItem::count();
        $items = KalenderItem::orderByRaw('jadwal_pada desc nulls first')->orderByDesc('id')
            ->forPage($halaman, self::PER_HALAMAN)->get()
            ->map(fn (KalenderItem $k) => $k->ringkas());

        return $this->sukses([
            'items' => $items,
            'halaman' => $halaman,
            'total_halaman' => (int) ceil($total / self::PER_HALAMAN),
            'total' => $total,
        ], kecukupan: $total === 0 ? 'kosong' : 'cukup');
    }

    public function bulan(Request $request): JsonResponse
    {
        /** @var array{bulan: string} $isian */
        $isian = $request->validate(
            // Tahun paling awal sama dengan batas tanggal item (1900).
            ['bulan' => ['required', 'string', 'regex:/^(19|[2-9]\d)\d{2}-(0[1-9]|1[0-2])$/D']],
            ['bulan.*' => 'Bulan tidak valid.'],
        );
        $awal = CarbonImmutable::parse($isian['bulan'].'-01');

        $items = KalenderItem::whereRaw(
            'coalesce(terbit_pada, jadwal_pada) between ? and ?',
            [$awal->toDateString(), $awal->endOfMonth()->toDateString()],
        )->orderByRaw('coalesce(terbit_pada, jadwal_pada)')->orderBy('id')->limit(self::MAKS_BULAN + 1)->get();

        return $this->sukses([
            'items' => $items->take(self::MAKS_BULAN)->map(fn (KalenderItem $k) => $k->ringkas()),
            'terpotong' => $items->count() > self::MAKS_BULAN,
        ], kecukupan: $items->isEmpty() ? 'kosong' : 'cukup');
    }

    public function buat(Request $request): JsonResponse
    {
        $hariIni = $this->hariIni($request);
        $isian = $this->isian($request, $hariIni, ['required']);
        $status = $isian['status'] ?? 'ide';

        $item = KalenderItem::create([
            'judul' => $isian['judul'],
            'jadwal_pada' => $isian['jadwal_pada'] ?? null,
            'status' => $status,
            'terbit_pada' => $status === KalenderItem::TERBIT ? ($isian['terbit_pada'] ?? $hariIni) : null,
        ]);

        return $this->sukses($item->ringkas(), 201);
    }

    public function ubah(string $id, Request $request): JsonResponse
    {
        $hariIni = $this->hariIni($request);

        // Dikunci: status dan terbit_pada harus berubah bersama.
        $item = DB::transaction(function () use ($id, $request, $hariIni): KalenderItem {
            $item = KalenderItem::lockForUpdate()->findOrFail((int) $id);
            Gate::authorize('update', $item);

            $isian = $this->isian($request, $hariIni, ['sometimes', 'required']);
            $item->fill($isian);
            $item->terbit_pada = $item->status === KalenderItem::TERBIT ? ($item->terbit_pada ?? $hariIni) : null;
            $item->save();

            return $item;
        });

        return $this->sukses($item->ringkas());
    }

    public function hapus(string $id): Response
    {
        $item = KalenderItem::findOrFail((int) $id);
        Gate::authorize('delete', $item);

        // Item dulu: menunggu pengingat yang sedang menguncinya, lalu notifikasinya (memuat judul) ikut terhapus.
        DB::transaction(function () use ($item): void {
            $item->delete();
            Notifikasi::where('jenis', Notifikasi::JADWAL_DEKAT)
                ->where('kunci_dedup', 'like', "jadwal:{$item->id}:%")
                ->delete();
        });

        return response()->noContent();
    }

    private function hariIni(Request $request): string
    {
        /** @var User $user */
        $user = $request->user();

        return CarbonImmutable::now($user->zona_waktu)->toDateString();
    }

    /**
     * @param  list<string>  $wajibJudul
     * @return array<string, string|null>
     */
    private function isian(Request $request, string $hariIni, array $wajibJudul): array
    {
        $tanggal = ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01'];

        return $request->validate([
            'judul' => [...$wajibJudul, 'string', 'max:200'],
            'jadwal_pada' => $tanggal,
            'status' => ['sometimes', 'required', 'string', Rule::in(KalenderItem::STATUS)],
            'terbit_pada' => [...$tanggal, "before_or_equal:{$hariIni}"],
        ], [
            'judul.*' => 'Judul wajib diisi, paling panjang 200 huruf.',
            'jadwal_pada.*' => 'Tanggal jadwal tidak valid.',
            'status.*' => 'Status tidak dikenal.',
            'terbit_pada.*' => 'Tanggal terbit tidak valid atau di masa depan.',
        ]);
    }
}
