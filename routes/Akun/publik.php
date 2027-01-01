<?php

use App\Http\Controllers\Akun\AkunController;
use App\Http\Controllers\Akun\SesiController;
use App\Http\Controllers\Akun\UndanganController;
use Illuminate\Support\Facades\Route;

Route::get('/csrf', fn () => response()->noContent());

Route::post('/undangan/terima', [UndanganController::class, 'terima'])->middleware('throttle:undangan');
Route::post('/login', [SesiController::class, 'masuk'])->middleware('throttle:masuk');

// Tetap terbuka bagi yang menolak persetujuan.
Route::middleware('auth:web')->group(function (): void {
    Route::post('/logout', [SesiController::class, 'keluar']);
    Route::get('/saya', [SesiController::class, 'saya']);
    Route::delete('/akun', [AkunController::class, 'hapus'])->middleware('throttle:hapus-akun');
    Route::put('/sandi', [AkunController::class, 'gantiSandi'])->middleware('throttle:sandi');
    Route::post('/persetujuan', [AkunController::class, 'setujui']);
});
