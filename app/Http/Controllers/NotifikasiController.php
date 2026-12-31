<?php

namespace App\Http\Controllers;

use App\Models\Notifikasi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;

class NotifikasiController extends Controller
{
    private const PER_HALAMAN = 25;

    public function daftar(Request $request): JsonResponse
    {
        $halaman = (int) ($request->validate(
            ['halaman' => ['sometimes', 'integer', 'min:1', 'max:1000000']],
            ['halaman.*' => 'Halaman tidak valid.'],
        )['halaman'] ?? 1);

        $total = Notifikasi::count();
        $items = Notifikasi::orderByDesc('dibuat_pada')->orderByDesc('id')->forPage($halaman, self::PER_HALAMAN)->get()
            ->map(fn (Notifikasi $n) => [
                'id' => $n->id,
                'jenis' => $n->jenis,
                'data' => Arr::except($n->data, 'email_tertunda'),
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
        $notifikasi = Notifikasi::findOrFail((int) $id);
        Gate::authorize('update', $notifikasi);

        // Waktu baca pertama dipertahankan.
        Notifikasi::whereKey($notifikasi->id)->whereNull('dibaca_pada')->update(['dibaca_pada' => now()]);

        return response()->noContent();
    }
}
