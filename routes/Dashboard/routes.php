<?php

use App\Http\Controllers\Dashboard\DataKanalController;
use Illuminate\Support\Facades\Route;

Route::middleware('modul:dashboard')->group(function (): void {
    Route::get('/kanal/{id}/ringkasan', [DataKanalController::class, 'ringkasan'])->whereUuid('id');
    Route::get('/kanal/{id}/video', [DataKanalController::class, 'video'])->whereUuid('id');
});
