<?php

use App\Http\Controllers\Laporan\LaporanController;
use App\Http\Controllers\Laporan\NotifikasiController;
use Illuminate\Support\Facades\Route;

Route::middleware('modul:laporan')->group(function (): void {
    Route::get('/laporan', [LaporanController::class, 'daftar']);
    Route::get('/notifikasi', [NotifikasiController::class, 'daftar']);
    Route::post('/notifikasi/{id}/baca', [NotifikasiController::class, 'baca'])->whereUuid('id');
});
