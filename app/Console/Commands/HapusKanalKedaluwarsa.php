<?php

namespace App\Console\Commands;

use App\Http\Controllers\Umum\Helper\LayananHapus;
use App\Isolasi\PenggunaAktif;
use App\Models\Kanal\Kanal;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class HapusKanalKedaluwarsa extends Command
{
    protected $signature = 'kanal:hapus-kedaluwarsa';

    protected $description = 'Menghapus data kanal yang terputus lebih lama dari masa simpan';

    public function handle(PenggunaAktif $pengguna, LayananHapus $hapus): int
    {
        $batas = now()->subDays(Kanal::HARI_SIMPAN);
        $kedaluwarsa = fn (Builder $kueri) => $kueri
            ->where('status', Kanal::TERPUTUS)
            ->where('terputus_pada', '<=', $batas);

        // Satu-satunya kueri lintas pengguna; hasilnya hanya daftar user_id.
        $pemilik = Kanal::withoutGlobalScope('pengguna')->where($kedaluwarsa)->distinct()->pluck('user_id');

        $jumlah = 0;
        foreach ($pemilik as $userId) {
            // Syarat diulang saat menghapus: kanal yang baru disambung ulang selamat.
            $jumlah += $pengguna->sebagai((int) $userId, fn () => Kanal::where($kedaluwarsa)->get()
                ->filter(fn (Kanal $kanal) => $hapus->kanal($kanal, $kedaluwarsa))->count());
        }

        $this->info("Kanal dihapus: {$jumlah}");

        return self::SUCCESS;
    }
}
