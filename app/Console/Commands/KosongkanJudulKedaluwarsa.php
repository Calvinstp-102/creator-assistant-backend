<?php

namespace App\Console\Commands;

use App\Isolasi\PenggunaAktif;
use App\Models\Kanal;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class KosongkanJudulKedaluwarsa extends Command
{
    protected $signature = 'kanal:kosongkan-judul';

    protected $description = 'Mengosongkan judul kanal yang diambil lebih lama dari batas simpan';

    public function handle(PenggunaAktif $pengguna): int
    {
        $batas = now()->subDays(Kanal::HARI_SIMPAN_JUDUL);
        $lewat = fn (Builder $kueri) => $kueri->where('judul_diambil_pada', '<=', $batas);

        // Lintas pengguna hanya untuk daftar user_id; perubahannya per pengguna.
        $pemilik = Kanal::withoutGlobalScope('pengguna')->where($lewat)->distinct()->pluck('user_id');

        $jumlah = 0;
        foreach ($pemilik as $userId) {
            $jumlah += $pengguna->sebagai((int) $userId, fn () => Kanal::where($lewat)
                ->update(['judul' => null, 'judul_diambil_pada' => null]));
        }

        $this->info("Judul dikosongkan: {$jumlah}");

        return self::SUCCESS;
    }
}
