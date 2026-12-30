<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

class Rawat extends Command
{
    private const LANGKAH = [
        'kanal:hapus-kedaluwarsa',
        'kanal:kosongkan-judul',
        'undangan:hapus-kedaluwarsa',
        'statistik:hapus-kedaluwarsa',
        'rekam:jalan',
        'laporan:kirim',
        'pengingat:jalan',
    ];

    protected $signature = 'rawat';

    protected $description = 'Menghapus data kedaluwarsa, merekam angka hari ini, lalu mengirim laporan dan pengingat';

    public function handle(): int
    {
        $hasil = self::SUCCESS;
        $catatan = [];

        foreach (self::LANGKAH as $langkah) {
            $keluaran = new BufferedOutput;

            // try-catch: satu langkah yang gagal tidak membatalkan yang lain.
            try {
                $kode = $this->runCommand($langkah, [], $keluaran);
                $teks = trim($keluaran->fetch());
                $this->line($teks);
                $catatan[] = "{$langkah}: ".($kode === self::SUCCESS ? 'ok' : 'gagal').($teks === '' ? '' : " ({$teks})");
            } catch (Throwable $e) {
                report($e);
                $kode = self::FAILURE;
                $this->error("Gagal: {$langkah}");
                // Jenis galat saja: pesannya bisa memuat isi data.
                $catatan[] = "{$langkah}: gagal (".$e::class.')';
            }

            if ($kode !== self::SUCCESS) {
                $hasil = self::FAILURE;
            }
        }

        // Tugas Windows tidak menampilkan keluaran; hasil tiap jalan dibaca dari berkas ini.
        Log::build(['driver' => 'daily', 'path' => storage_path('logs/rawat.log'), 'days' => 14])
            ->info(implode('; ', $catatan));

        return $hasil;
    }
}
