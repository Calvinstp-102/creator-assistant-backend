<?php

use App\Http\Controllers\Akun\PengaturanController;
use Illuminate\Support\Facades\Route;

Route::get('/pengaturan', [PengaturanController::class, 'tampil']);
Route::put('/pengaturan', [PengaturanController::class, 'simpan']);
