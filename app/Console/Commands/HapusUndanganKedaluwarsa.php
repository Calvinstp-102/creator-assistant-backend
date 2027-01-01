<?php

namespace App\Console\Commands;

use App\Models\Akun\Undangan;
use Illuminate\Console\Command;

class HapusUndanganKedaluwarsa extends Command
{
    protected $signature = 'undangan:hapus-kedaluwarsa';

    protected $description = 'Menghapus undangan kedaluwarsa beserta email di dalamnya';

    public function handle(): int
    {
        // Yang sudah dipakai ikut terhapus setelah masa berlakunya lewat.
        $jumlah = Undangan::where('kedaluwarsa_pada', '<=', now())->delete();

        $this->info("Undangan dihapus: {$jumlah}");

        return self::SUCCESS;
    }
}
