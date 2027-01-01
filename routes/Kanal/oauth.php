<?php

use App\Http\Controllers\Kanal\OauthController;
use Illuminate\Support\Facades\Route;

// Tanpa sesi dialihkan ke halaman masuk, bukan 401.
Route::get('/kanal/oauth/kembali', [OauthController::class, 'kembali'])->middleware('setuju:alih');
// Navigasi peramban: tamu diperiksa di controller supaya bisa dialihkan.
Route::get('/kanal/oauth/mulai', [OauthController::class, 'mulai'])->middleware('setuju:alih');
