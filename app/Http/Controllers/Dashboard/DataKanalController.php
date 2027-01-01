<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Dashboard\Helper\LayananData;
use App\Http\Controllers\Umum\Controller;
use App\Models\Kanal\Kanal;
use App\Models\Kanal\RingkasanPeriode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class DataKanalController extends Controller
{
    private const PERIODE_BAWAAN = 28;

    private const PER_HALAMAN = 25;

    public function __construct(private readonly LayananData $data) {}

    public function ringkasan(string $id, Request $request): JsonResponse
    {
        $kanal = $this->kanal($id);
        $periode = (int) ($request->validate($this->aturanPeriode())['periode'] ?? self::PERIODE_BAWAAN);
        $hasil = $this->data->ringkasan($kanal, $periode);

        return $this->suksesData($hasil['data'], $hasil['sampai'], $hasil['kecukupan']);
    }

    public function video(string $id, Request $request): JsonResponse
    {
        $kanal = $this->kanal($id);
        $isian = $request->validate($this->aturanPeriode() + [
            'urut' => ['sometimes', 'string', Rule::in(array_keys(LayananData::URUT))],
            // Batas atas mencegah offset meluap.
            'halaman' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
        ]);

        $halaman = (int) ($isian['halaman'] ?? 1);
        $hasil = $this->data->video(
            $kanal,
            (int) ($isian['periode'] ?? self::PERIODE_BAWAAN),
            $isian['urut'] ?? 'views',
            $halaman,
            self::PER_HALAMAN,
        );

        return $this->suksesData([
            'items' => array_map(fn (array $v) => Arr::except($v, 'metadata_diambil_pada'), $hasil['items']),
            'halaman' => $halaman,
            'total_halaman' => (int) ceil($hasil['total'] / self::PER_HALAMAN),
            'total' => $hasil['total'],
        ], $hasil['sampai'], $hasil['total'] === 0 ? 'kosong' : 'cukup');
    }

    private function kanal(string $id): Kanal
    {
        $kanal = Kanal::where('uuid', $id)->firstOrFail();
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
