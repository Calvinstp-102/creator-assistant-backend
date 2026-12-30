<?php

namespace App\Console\Commands;

use App\Isolasi\PenggunaAktif;
use App\Layanan\LayananPengingat;
use App\Models\Ide;
use App\Models\KalenderItem;
use App\Models\Notifikasi;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class PengingatJalankan extends Command
{
    protected $signature = 'pengingat:jalan';

    protected $description = 'Membuat pengingat (lama tidak upload, jadwal, persiapan, ide) dan mengirim satu email gabungan';

    public function handle(PenggunaAktif $pengguna, LayananPengingat $layanan): int
    {
        if (! config('laporan.pengiriman_aktif')) {
            $this->info('Pengiriman dimatikan.');

            return self::SUCCESS;
        }

        $hasil = Cache::lock('pengingat:jalan', 3600)->get(function () use ($pengguna, $layanan): int {
            // Lintas pengguna hanya untuk daftar user_id; pemeriksaannya per pengguna.
            $pemilik = KalenderItem::withoutGlobalScope('pengguna')
                ->whereIn('status', [KalenderItem::TERBIT, KalenderItem::DIJADWALKAN])->distinct()->pluck('user_id')
                ->merge(Ide::withoutGlobalScope('pengguna')->where('status', Ide::AKTIF)
                    ->where('disentuh_pada', '<=', now()->subDays(Ide::HARI_LAMA))->distinct()->pluck('user_id'))
                ->merge(Notifikasi::withoutGlobalScope('pengguna')->whereIn('jenis', Notifikasi::PENGINGAT)
                    ->whereNull('diemail_pada')
                    ->where('dibuat_pada', '>=', now()->subDays(Notifikasi::HARI_MASIH_DIEMAIL))->distinct()->pluck('user_id'))
                ->unique();
            $gagal = 0;

            foreach ($pemilik as $userId) {
                // kirim paling akhir: mengumpulkan notifikasi yang dibuat langkah sebelumnya.
                foreach ([$layanan->periksa(...), $layanan->jadwal(...), $layanan->tahap(...), $layanan->ide(...), $layanan->kirim(...)] as $langkah) {
                    // try-catch: satu yang gagal tidak menahan jenis pengingat atau pengguna lain.
                    try {
                        $gagal += $pengguna->sebagai((int) $userId, $langkah) === false ? 1 : 0;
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
