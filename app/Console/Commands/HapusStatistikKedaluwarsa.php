<?php

namespace App\Console\Commands;

use App\Isolasi\PenggunaAktif;
use App\Layanan\LayananRekam;
use App\Models\Kanal;
use App\Models\LaporanMingguan;
use App\Models\RekamJalan;
use App\Models\RingkasanPeriode;
use App\Models\RingkasanVideo;
use App\Models\StatistikKanalHarian;
use App\Models\StatistikVideoHarian;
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
