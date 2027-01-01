<?php

use App\Http\Controllers\Tanya\PercakapanController;
use Illuminate\Support\Facades\Route;

Route::middleware('modul:tanya')->group(function (): void {
    Route::get('/percakapan', [PercakapanController::class, 'daftar']);
    Route::post('/percakapan', [PercakapanController::class, 'buat'])->middleware('throttle:percakapan');
    Route::delete('/percakapan/{id}', [PercakapanController::class, 'hapus'])->whereUuid('id');
    Route::get('/percakapan/{id}/pesan', [PercakapanController::class, 'pesan'])->whereUuid('id');
    Route::post('/percakapan/{id}/pesan', [PercakapanController::class, 'kirim'])->whereUuid('id');
    Route::get('/kuota', [PercakapanController::class, 'kuota']);
});
