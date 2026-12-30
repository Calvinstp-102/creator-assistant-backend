<?php

// Dijalankan AnggaranBersamaanTest sebagai proses terpisah: php pesan-biaya.php <user_id> <mulai_unix> [chat]

use App\Ai\BukuBiaya;
use App\Ai\KuotaHabis;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! str_ends_with((string) DB::connection()->getDatabaseName(), '_test')) {
    fwrite(STDERR, 'Bukan basis data uji.');
    exit(1);
}

config(['ai.batas_global' => 1000, 'ai.batas_pengguna' => 1000, 'ai.chat.kuota_harian' => 5]);
$buku = $app->make(BukuBiaya::class);

[, $userId, $mulai] = $_SERVER['argv'];
$tujuan = $_SERVER['argv'][3] ?? 'laporan';

while (microtime(true) < (float) $mulai) {
    usleep(1000);
}

$berhasil = 0;

for ($i = 0; $i < 15; $i++) {
    // try-catch: kuota habis adalah hasil yang diharapkan.
    try {
        $berhasil += $buku->pesan((int) $userId, $tujuan === 'chat' ? 1 : 100, $tujuan) === null ? 0 : 1;
    } catch (KuotaHabis) {
    }
}

echo $berhasil;
