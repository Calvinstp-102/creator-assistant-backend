<?php

use App\Http\Controllers\Dashboard\DataKanalController;
use App\Http\Controllers\Dashboard\SusunanWidgetController;
use Illuminate\Support\Facades\Route;

Route::middleware('modul:dashboard')->group(function (): void {
    Route::get('/susunan-widget', [SusunanWidgetController::class, 'tampil']);
    Route::put('/susunan-widget', [SusunanWidgetController::class, 'simpan']);
    Route::delete('/susunan-widget', [SusunanWidgetController::class, 'hapus']);
    Route::get('/kanal/{id}/ringkasan', [DataKanalController::class, 'ringkasan'])->whereUuid('id');
    Route::get('/kanal/{id}/video', [DataKanalController::class, 'video'])->whereUuid('id');
});
