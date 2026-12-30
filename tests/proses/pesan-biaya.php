<?php

// Dijalankan AnggaranBersamaanTest sebagai proses terpisah: php pesan-biaya.php <user_id> <mulai_unix>

use App\Ai\BukuBiaya;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! str_ends_with((string) DB::connection()->getDatabaseName(), '_test')) {
    fwrite(STDERR, 'Bukan basis data uji.');
    exit(1);
}

config(['ai.batas_global' => 1000, 'ai.batas_pengguna' => 1000]);
$buku = $app->make(BukuBiaya::class);

[, $userId, $mulai] = $_SERVER['argv'];

while (microtime(true) < (float) $mulai) {
    usleep(1000);
}

$berhasil = 0;

for ($i = 0; $i < 15; $i++) {
    $berhasil += $buku->pesan((int) $userId, 100) === null ? 0 : 1;
}

echo $berhasil;
