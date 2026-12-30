<?php

namespace App\Console\Commands;

use App\Isolasi\PenggunaAktif;
use App\Layanan\LayananPengingat;
use App\Models\KalenderItem;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class PengingatJalankan extends Command
{
    protected $signature = 'pengingat:jalan';

    protected $description = 'Mengingatkan pengguna yang lama tidak menandai episode terbit atau punya jadwal tayang dekat';

    public function handle(PenggunaAktif $pengguna, LayananPengingat $layanan): int
    {
        if (! config('laporan.pengiriman_aktif')) {
            $this->info('Pengiriman dimatikan.');

            return self::SUCCESS;
        }

        $hasil = Cache::lock('pengingat:jalan', 3600)->get(function () use ($pengguna, $layanan): int {
            // Lintas pengguna hanya untuk daftar user_id; pemeriksaannya per pengguna.
            $pemilik = KalenderItem::withoutGlobalScope('pengguna')
                ->whereIn('status', [KalenderItem::TERBIT, KalenderItem::DIJADWALKAN])->distinct()->pluck('user_id');
            $gagal = 0;

            foreach ($pemilik as $userId) {
                foreach ([$layanan->periksa(...), $layanan->jadwal(...)] as $periksa) {
                    // try-catch: satu yang gagal tidak menahan jenis pengingat atau pengguna lain.
                    try {
                        $gagal += $pengguna->sebagai((int) $userId, $periksa) ? 0 : 1;
                    } catch (Throwable $e) {
                        report($e);
                        $gagal++;
                    }
                }
            }

            $this->info("Pengingat selesai diperiksa, gagal: {$gagal}");

            return $gagal === 0 ? self::SUCCESS : self::FAILURE;
        });

        if ($hasil === false) {
            $this->info('Pengingat lain sedang berjalan.');

            return self::SUCCESS;
        }

        return (int) $hasil;
    }
}
