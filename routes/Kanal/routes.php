<?php

use App\Http\Controllers\Kanal\KanalController;
use Illuminate\Support\Facades\Route;

Route::get('/kanal', [KanalController::class, 'daftar']);
Route::delete('/kanal/{id}', [KanalController::class, 'putus'])->whereUuid('id');
