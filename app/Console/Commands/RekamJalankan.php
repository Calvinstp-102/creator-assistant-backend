<?php

namespace App\Console\Commands;

use App\Isolasi\PenggunaAktif;
use App\Layanan\LayananRekam;
use App\Models\Kanal;
use App\Models\RekamJalan;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class RekamJalankan extends Command
{
    protected $signature = 'rekam:jalan {--ulang : Merekam walau hari ini sudah berhasil}';

    protected $description = 'Merekam angka kanal aktif yang belum direkam hari ini';

    public function handle(PenggunaAktif $pengguna, LayananRekam $layanan): int
    {
        // Kunci kedaluwarsa sendiri bila proses mati di tengah jalan.
        $hasil = Cache::lock('rekam:jalan', 3600)->get(fn (): int => $this->rekamSemua($pengguna, $layanan));

        if ($hasil === false) {
            $this->info('Rekaman lain sedang berjalan.');

            return self::SUCCESS;
        }

        return (int) $hasil;
    }

    private function rekamSemua(PenggunaAktif $pengguna, LayananRekam $layanan): int
    {
        // Lintas pengguna hanya untuk daftar user_id; perekamannya per pengguna.
        $pemilik = Kanal::withoutGlobalScope('pengguna')->where('status', Kanal::AKTIF)->distinct()->pluck('user_id');
        $jumlah = array_fill_keys([RekamJalan::SUKSES, RekamJalan::SEBAGIAN, RekamJalan::GAGAL], 0);

        foreach ($pemilik as $userId) {
            $pengguna->sebagai((int) $userId, function () use ($layanan, &$jumlah): void {
                foreach (Kanal::where('status', Kanal::AKTIF)->orderBy('id')->get() as $kanal) {
                    $lewati = ! $this->option('ulang') && $layanan->sudahDirekamHariIni($kanal);
                    $status = $lewati ? null : $layanan->rekam($kanal);

                    if ($status !== null) {
                        $jumlah[$status]++;
                    }
                }
            });
        }

        $this->info("Kanal direkam: {$jumlah[RekamJalan::SUKSES]}, sebagian: {$jumlah[RekamJalan::SEBAGIAN]}, gagal: {$jumlah[RekamJalan::GAGAL]}");

        return $jumlah[RekamJalan::GAGAL] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
