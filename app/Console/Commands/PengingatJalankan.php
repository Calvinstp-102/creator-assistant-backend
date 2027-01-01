<?php

namespace App\Console\Commands;

use App\Http\Controllers\Rencana\Helper\LayananPengingat;
use App\Http\Controllers\Umum\Helper\Modul;
use App\Isolasi\PenggunaAktif;
use App\Models\Akun\User;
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
            $gagal = $dilewati = 0;

            // Semua yang sudah setuju: momen berlaku juga bagi yang belum punya data apa pun.
            foreach (User::setuju()->orderBy('id')->pluck('id') as $userId) {
                // Sakelar modul milik tiap pengguna, jadi diperiksa di dalam putarannya.
                // try-catch: gagal membaca sakelar satu akun tidak menghentikan akun lain.
                try {
                    [$rencana, $episode] = $pengguna->sebagai(
                        (int) $userId,
                        fn (): array => [Modul::aktif('rencana'), Modul::aktif('episode')],
                    );
                } catch (Throwable $e) {
                    report($e);
                    $gagal++;

                    continue;
                }

                if (! $rencana) {
                    $dilewati++;

                    continue;
                }

                // kirim paling akhir: mengumpulkan notifikasi yang dibuat langkah sebelumnya.
                $langkahnya = [
                    $layanan->periksa(...), $layanan->jadwal(...),
                    ...($episode ? [$layanan->tahap(...), $layanan->ide(...)] : []),
                    $layanan->momen(...), $layanan->target(...), $layanan->tonggak(...), $layanan->kirim(...),
                ];

                foreach ($langkahnya as $langkah) {
                    // try-catch: satu yang gagal tidak menahan jenis pengingat atau pengguna lain.
                    try {
                        $gagal += $pengguna->sebagai((int) $userId, $langkah) === false ? 1 : 0;
                    } catch (Throwable $e) {
                        report($e);
                        $gagal++;
                    }
                }
            }

            $catatan = $dilewati === 0 ? '' : " (modul rencana nonaktif, akun dilewati: {$dilewati})";
            $this->info("Pengingat selesai diperiksa, gagal: {$gagal}{$catatan}");

            return $gagal === 0 ? self::SUCCESS : self::FAILURE;
        });

        if ($hasil === false) {
            $this->info('Pengingat lain sedang berjalan.');

            return self::SUCCESS;
        }

        return (int) $hasil;
    }
}
