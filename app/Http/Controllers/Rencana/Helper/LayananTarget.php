<?php

namespace App\Http\Controllers\Rencana\Helper;

use App\Models\Akun\Pengaturan;
use App\Models\Rencana\KalenderItem;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Target terbit per minggu (Senin-Minggu) atau per bulan. Bekerja atas pengguna aktif.
 */
class LayananTarget
{
    /**
     * Periode yang memuat hari ini; null bila target mati.
     *
     * @param  CarbonImmutable  $hariIni  tanggal lokal pengguna
     * @return array{periode: string, jumlah: int, terbit: int, mulai: string, sampai: string}|null
     */
    public function berjalan(CarbonImmutable $hariIni): ?array
    {
        $pengaturan = Pengaturan::aktif();

        if ($pengaturan->target_jumlah === null) {
            return null;
        }

        [$mulai, $sampai] = $pengaturan->target_periode === 'bulan'
            ? [$hariIni->startOfMonth(), $hariIni->endOfMonth()]
            : [$hariIni->startOfWeek(CarbonInterface::MONDAY), $hariIni->endOfWeek(CarbonInterface::SUNDAY)];
        [$mulai, $sampai] = [$mulai->toDateString(), $sampai->toDateString()];

        return [
            'periode' => $pengaturan->target_periode,
            'jumlah' => $pengaturan->target_jumlah,
            'terbit' => KalenderItem::where('status', KalenderItem::TERBIT)->whereBetween('terbit_pada', [$mulai, $sampai])->count(),
            'mulai' => $mulai,
            'sampai' => $sampai,
        ];
    }
}
