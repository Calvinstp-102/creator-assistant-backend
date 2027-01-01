<?php

namespace App\Http\Controllers\Kanal;

use App\Google\GalatGoogle;
use App\Http\Controllers\Kanal\Helper\LayananKanal;
use App\Http\Controllers\Kanal\Helper\LayananRekam;
use App\Http\Controllers\Umum\Controller;
use App\Http\Controllers\Umum\Helper\LayananHapus;
use App\Models\Kanal\Kanal;
use App\Models\Kanal\RekamJalan;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;

class KanalController extends Controller
{
    public function daftar(LayananKanal $layanan): JsonResponse
    {
        $daftar = Kanal::orderBy('id')->get()->each(fn (Kanal $kanal) => $this->periksa($kanal, $layanan))->map(fn (Kanal $kanal) => [
            'id' => $kanal->uuid,
            'judul' => $kanal->judul,
            'status' => $kanal->status,
            'status_sebab' => $kanal->status_sebab,
            'terputus_pada' => $kanal->terputus_pada?->toIso8601String(),
            'dihapus_pada' => $kanal->dihapusPada()?->toIso8601String(),
            'data_sampai' => LayananRekam::dataSampai($kanal),
            'direkam_pada' => $kanal->direkam_pada?->toIso8601String(),
            ...$this->hasilRekam($kanal),
        ]);

        return $this->sukses($daftar, kecukupan: $daftar->isEmpty() ? 'kosong' : 'cukup');
    }

    public function putus(string $id, LayananKanal $layanan, LayananHapus $hapus): JsonResponse
    {
        $kanal = Kanal::where('uuid', $id)->firstOrFail();
        Gate::authorize('delete', $kanal);

        $dicabut = $layanan->cabut($kanal);
        $hapus->kanal($kanal);

        return $this->sukses(['dicabut_di_google' => $dicabut]);
    }

    /**
     * Sebab dari jalan rekam terakhir yang sudah selesai: gagal seluruhnya, atau hanya angka per video.
     *
     * @return array{rekam_gagal: string|null, video_gagal: string|null}
     */
    private function hasilRekam(Kanal $kanal): array
    {
        $jalan = RekamJalan::where('kanal_id', $kanal->id)
            ->where('status', '!=', RekamJalan::BERJALAN)
            ->orderByDesc('id')
            ->first();

        return [
            'rekam_gagal' => $jalan?->status === RekamJalan::GAGAL ? $jalan->sebab : null,
            'video_gagal' => $jalan?->status === RekamJalan::SEBAGIAN ? $jalan->sebab : null,
        ];
    }

    /**
     * Menemukan izin yang sudah mati, paling sering sekali sejam per kanal.
     */
    private function periksa(Kanal $kanal, LayananKanal $layanan): void
    {
        // Izin yang baru diperiksa, misalnya oleh rekaman, tidak diperiksa lagi.
        if ($kanal->status !== Kanal::AKTIF
            || $kanal->izin_dicek_pada?->gt(now()->subHour())
            || ! Cache::add("periksa-kanal:{$kanal->id}", 1, now()->addHour())) {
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
