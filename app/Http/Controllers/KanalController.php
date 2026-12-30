<?php

namespace App\Http\Controllers;

use App\Google\GalatGoogle;
use App\Layanan\LayananKanal;
use App\Models\Kanal;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;

class KanalController extends Controller
{
    public function daftar(LayananKanal $layanan): JsonResponse
    {
        $daftar = Kanal::orderBy('id')->get()->each(fn (Kanal $kanal) => $this->periksa($kanal, $layanan))->map(fn (Kanal $kanal) => [
            'id' => $kanal->id,
            'judul' => $kanal->judul,
            'status' => $kanal->status,
            'status_sebab' => $kanal->status_sebab,
            'terputus_pada' => $kanal->terputus_pada?->toIso8601String(),
            'dihapus_pada' => $kanal->dihapusPada()?->toIso8601String(),
        ]);

        return $this->sukses($daftar, kecukupan: $daftar->isEmpty() ? 'kosong' : 'cukup');
    }

    public function putus(string $id, LayananKanal $layanan): JsonResponse
    {
        $kanal = Kanal::findOrFail((int) $id);
        Gate::authorize('delete', $kanal);

        $dicabut = $layanan->cabut($kanal);
        $kanal->delete();

        return $this->sukses(['dicabut_di_google' => $dicabut]);
    }

    /**
     * Menemukan izin yang sudah mati, paling sering sekali sejam per kanal.
     */
    private function periksa(Kanal $kanal, LayananKanal $layanan): void
    {
        if ($kanal->status !== Kanal::AKTIF || ! Cache::add("periksa-kanal:{$kanal->id}", 1, now()->addHour())) {
            return;
        }

        // try-catch: gangguan Google tidak boleh membuat daftar gagal tampil.
        try {
            $layanan->tokenAkses($kanal);
        } catch (GalatGoogle $e) {
            report($e);
        }
    }
}
