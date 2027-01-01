<?php

use App\Http\Controllers\Umum\KesehatanController;
use Illuminate\Support\Facades\Route;

// Tanpa sesi: harus tetap menjawab 503 saat basis data mati.
Route::get('/kesehatan', KesehatanController::class);

Route::middleware('sesi')->group(function (): void {
    // Di luar grup persetujuan.
    require __DIR__.'/Akun/publik.php';
    require __DIR__.'/Kanal/oauth.php';

    // Rute modul baru dimuat di sini supaya otomatis terlindung login dan persetujuan (PersetujuanTest).
    Route::middleware(['auth:web', 'setuju'])->group(function (): void {
        require __DIR__.'/Akun/routes.php';
        require __DIR__.'/Kanal/routes.php';
        require __DIR__.'/Dashboard/routes.php';
        require __DIR__.'/Laporan/routes.php';
        require __DIR__.'/Rencana/routes.php';
        require __DIR__.'/Episode/routes.php';
        require __DIR__.'/Tanya/routes.php';
    });
});
