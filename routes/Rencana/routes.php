<?php

use App\Http\Controllers\Rencana\KalenderController;
use App\Http\Controllers\Rencana\RencanaController;
use Illuminate\Support\Facades\Route;

Route::middleware('modul:rencana')->group(function (): void {
    Route::get('/kalender', [KalenderController::class, 'daftar']);
    Route::post('/kalender', [KalenderController::class, 'buat']);
    Route::get('/kalender/bulan', [KalenderController::class, 'bulan']);
    Route::get('/kalender/tertunggak', [KalenderController::class, 'tertunggak']);
    Route::get('/kalender/{id}', [KalenderController::class, 'tampil'])->whereUuid('id');
    Route::patch('/kalender/{id}', [KalenderController::class, 'ubah'])->whereUuid('id');
    Route::delete('/kalender/{id}', [KalenderController::class, 'hapus'])->whereUuid('id');
    Route::get('/rencana', [RencanaController::class, 'tampil']);
    Route::post('/rencana', [RencanaController::class, 'buat']);
    Route::post('/rencana/{id}/setujui', [RencanaController::class, 'setujui'])->whereUuid('id');
});
