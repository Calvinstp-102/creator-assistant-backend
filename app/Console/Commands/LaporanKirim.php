<?php

namespace App\Console\Commands;

use App\Ai\BukuBiaya;
use App\Http\Controllers\Laporan\Helper\LayananLaporan;
use App\Http\Controllers\Umum\Helper\Modul;
use App\Isolasi\PenggunaAktif;
use App\Models\Akun\User;
use App\Models\Kanal\Kanal;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class LaporanKirim extends Command
{
    protected $signature = 'laporan:kirim';

    protected $description = 'Membuat dan mengirim laporan mingguan yang datanya sudah lengkap';

    public function handle(PenggunaAktif $pengguna, LayananLaporan $layanan, BukuBiaya $buku): int
    {
        if (! Modul::aktif('laporan')) {
            $this->info('Modul laporan nonaktif, dilewati.');

            return self::SUCCESS;
        }

        if (! config('laporan.pengiriman_aktif')) {
            $this->info('Pengiriman dimatikan.');

            return self::SUCCESS;
        }

        // Kunci kedaluwarsa sendiri bila proses mati di tengah jalan.
        $hasil = Cache::lock('laporan:kirim', 3600)->get(function () use ($pengguna, $layanan, $buku): int {
            $buku->sapu();
            // Lintas pengguna hanya untuk daftar user_id; laporannya per pengguna.
            $pemilik = Kanal::withoutGlobalScope('pengguna')->where('status', Kanal::AKTIF)
                ->whereIn('user_id', User::setuju()->select('id'))->distinct()->pluck('user_id');
            $gagal = 0;

            foreach ($pemilik as $userId) {
                $pengguna->sebagai((int) $userId, function () use ($layanan, &$gagal): void {
                    foreach (Kanal::where('status', Kanal::AKTIF)->orderBy('id')->get() as $kanal) {
                        // try-catch: satu kanal yang gagal tidak menghentikan yang lain.
                        try {
                            $gagal += $layanan->proses($kanal) ? 0 : 1;
                        } catch (Throwable $e) {
                            report($e);
                            $gagal++;
                        }
                    }
                });
            }

            $this->info("Laporan selesai diperiksa, gagal: {$gagal}");

            return $gagal === 0 ? self::SUCCESS : self::FAILURE;
        });

        if ($hasil === false) {
            $this->info('Pengiriman lain sedang berjalan.');

            return self::SUCCESS;
        }

        return (int) $hasil;
    }
}
