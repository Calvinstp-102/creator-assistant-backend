<?php

namespace App\Console\Commands;

use App\Isolasi\PenggunaAktif;
use App\Models\Kanal;
use App\Models\Video;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class KosongkanJudulKedaluwarsa extends Command
{
    protected $signature = 'kanal:kosongkan-judul';

    protected $description = 'Mengosongkan judul kanal dan metadata video yang diambil lebih lama dari batas simpan';

    public function handle(PenggunaAktif $pengguna): int
    {
        $batas = now()->subDays(Kanal::HARI_SIMPAN_JUDUL);
        $lewat = fn (Builder $kueri) => $kueri->where('judul_diambil_pada', '<=', $batas);
        $videoLewat = fn (Builder $kueri) => $kueri->where('metadata_diambil_pada', '<=', $batas);

        // Lintas pengguna hanya untuk daftar user_id; perubahannya per pengguna.
        $pemilik = Kanal::withoutGlobalScope('pengguna')->where($lewat)->distinct()->pluck('user_id')
            ->merge(Video::withoutGlobalScope('pengguna')->where($videoLewat)->distinct()->pluck('user_id'))
            ->unique();

        $jumlah = 0;
        $jumlahVideo = 0;
        foreach ($pemilik as $userId) {
            $pengguna->sebagai((int) $userId, function () use ($lewat, $videoLewat, &$jumlah, &$jumlahVideo): void {
                $jumlah += Kanal::where($lewat)->update(['judul' => null, 'judul_diambil_pada' => null]);
                // Baris video tetap supaya angkanya tidak ikut terhapus.
                $jumlahVideo += Video::where($videoLewat)->update([
                    'judul' => null,
                    'terbit_pada' => null,
                    'durasi' => null,
                    'metadata_diambil_pada' => null,
                ]);
            });
        }

        $this->info("Judul dikosongkan: {$jumlah}, video: {$jumlahVideo}");

        return self::SUCCESS;
    }
}
