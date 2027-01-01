<?php

namespace App\Console\Commands;

use App\Http\Controllers\Kanal\Helper\LayananRekam;
use App\Isolasi\PenggunaAktif;
use App\Models\Kanal\Kanal;
use App\Models\Kanal\RekamJalan;
use App\Models\Kanal\RingkasanPeriode;
use App\Models\Kanal\RingkasanVideo;
use App\Models\Kanal\StatistikKanalHarian;
use App\Models\Kanal\StatistikVideoHarian;
use App\Models\Laporan\LaporanMingguan;
use Illuminate\Console\Command;

class HapusStatistikKedaluwarsa extends Command
{
    /** Batas simpan statistik kanal berizin. */
    private const BULAN_SIMPAN = 36;

    protected $signature = 'statistik:hapus-kedaluwarsa';

    protected $description = 'Menghapus statistik dan riwayat rekam yang melewati masa simpan';

    public function handle(PenggunaAktif $pengguna): int
    {
        $batas = LayananRekam::hariIni()->subMonthsNoOverflow(self::BULAN_SIMPAN)->toDateString();
        $batasJalan = LayananRekam::hariIni()->subDays(RekamJalan::HARI_SIMPAN)->toDateString();

        // Lintas pengguna hanya untuk daftar user_id; penghapusannya per pengguna.
        $pemilik = Kanal::withoutGlobalScope('pengguna')->distinct()->pluck('user_id');

        $jumlah = 0;
        foreach ($pemilik as $userId) {
            $jumlah += $pengguna->sebagai((int) $userId, function () use ($batas, $batasJalan): int {
                // Sukses terakhir tiap kanal dipertahankan: awal rentang tarik dihitung darinya.
                $terakhir = RekamJalan::where('status', RekamJalan::SUKSES)
                    ->selectRaw('max(id)')
                    ->groupBy('kanal_id');
                RekamJalan::where('tanggal_target', '<', $batasJalan)->whereNotIn('id', $terakhir)->delete();

                return StatistikKanalHarian::where('tanggal', '<', $batas)->delete()
                    + StatistikVideoHarian::where('tanggal', '<', $batas)->delete()
                    + RingkasanPeriode::where('sampai_tanggal', '<', $batas)->delete()
                    + RingkasanVideo::where('sampai_tanggal', '<', $batas)->delete()
                    + LaporanMingguan::where('sampai', '<', $batas)->delete();
            });
        }

        $this->info("Baris statistik dihapus: {$jumlah}");

        return self::SUCCESS;
    }
}
