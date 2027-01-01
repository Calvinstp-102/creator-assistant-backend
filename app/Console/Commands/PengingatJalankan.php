<?php

namespace App\Console\Commands;

use App\Isolasi\PenggunaAktif;
use App\Layanan\LayananPengingat;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class PengingatJalankan extends Command
{
    protected $signature = 'pengingat:jalan';

    protected $description = 'Membuat pengingat (lama tidak upload, jadwal, persiapan, ide, momen, target, tonggak) dan mengirim satu email gabungan';

    public function handle(PenggunaAktif $pengguna, LayananPengingat $layanan): int
    {
        if (! config('laporan.pengiriman_aktif')) {
            $this->info('Pengiriman dimatikan.');

            return self::SUCCESS;
        }

        $hasil = Cache::lock('pengingat:jalan', 3600)->get(function () use ($pengguna, $layanan): int {
            $gagal = 0;
            // kirim paling akhir: mengumpulkan notifikasi yang dibuat langkah sebelumnya.
            $semua = [
                $layanan->periksa(...), $layanan->jadwal(...), $layanan->tahap(...), $layanan->ide(...),
                $layanan->momen(...), $layanan->target(...), $layanan->tonggak(...), $layanan->kirim(...),
            ];

            // Semua yang sudah setuju: momen berlaku juga bagi yang belum punya data apa pun.
            foreach (User::setuju()->orderBy('id')->pluck('id') as $userId) {
                foreach ($semua as $langkah) {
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
