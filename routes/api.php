<?php

use App\Http\Controllers\Umum\KesehatanController;
use Illuminate\Support\Facades\Route;

// Tanpa sesi: harus tetap menjawab 503 saat basis data mati.
Route::get('/kesehatan', KesehatanController::class);

Route::middleware('sesi')->group(function (): void {
    // Di luar grup persetujuan.
    require __DIR__.'/Akun/publik.php';
    require __DIR__.'/Kanal/oauth.php';

    // routes/<Modul>/routes.php dimuat sendiri di sini, jadi otomatis terlindung login dan persetujuan
    // (PersetujuanTest). Sakelarnya dipasang di berkas modul itu: middleware modul:<kode>.
    Route::middleware(['auth:web', 'setuju'])->group(function (): void {
        foreach (glob(__DIR__.'/*/routes.php') ?: [] as $berkas) {
            require $berkas;
        }
    });
});
