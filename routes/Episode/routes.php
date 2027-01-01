<?php

use App\Http\Controllers\Episode\DrafController;
use App\Http\Controllers\Episode\EpisodeController;
use App\Http\Controllers\Episode\IdeController;
use Illuminate\Support\Facades\Route;

Route::middleware('modul:episode')->group(function (): void {
    Route::get('/kalender/{id}/tahap', [EpisodeController::class, 'tahap'])->whereUuid('id');
    Route::post('/kalender/{id}/tahap', [EpisodeController::class, 'siapkan'])->whereUuid('id');
    Route::patch('/kalender/{id}/tahap/{tahap}', [EpisodeController::class, 'ubahTahap'])
        ->whereUuid('id')->whereIn('tahap', ['riset', 'rekam', 'edit', 'unggah', 'klip', 'bagikan']);
    Route::get('/kalender/{id}/angka', [EpisodeController::class, 'angka'])->whereUuid('id');
    Route::get('/kalender/{id}/draf', [DrafController::class, 'tampil'])->whereUuid('id');
    Route::post('/kalender/{id}/draf/{jenis}', [DrafController::class, 'buat'])
        ->whereUuid('id')->whereIn('jenis', ['kerangka', 'paket']);
    Route::put('/kalender/{id}/draf/{jenis}', [DrafController::class, 'simpan'])
        ->whereUuid('id')->whereIn('jenis', ['kerangka', 'paket']);
    Route::get('/ide', [IdeController::class, 'daftar']);
    Route::post('/ide', [IdeController::class, 'buat']);
    Route::patch('/ide/{id}', [IdeController::class, 'ubah'])->whereUuid('id');
    Route::delete('/ide/{id}', [IdeController::class, 'hapus'])->whereUuid('id');
    Route::post('/ide/{id}/jadikan-episode', [IdeController::class, 'jadikanEpisode'])->whereUuid('id');
});
