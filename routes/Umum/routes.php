<?php

use App\Http\Controllers\Umum\KelolaMenuController;
use App\Http\Controllers\Umum\KelolaModulController;
use App\Http\Controllers\Umum\ModulController;
use Illuminate\Support\Facades\Route;

Route::get('/modul', [ModulController::class, 'tampil']);
Route::put('/modul/{id}', [ModulController::class, 'atur'])->whereUuid('id');

Route::prefix('kelola')->middleware('pengelola')->group(function (): void {
    Route::get('/modul', [KelolaModulController::class, 'tampil']);
    Route::post('/modul', [KelolaModulController::class, 'tambah']);
    Route::patch('/modul/{id}', [KelolaModulController::class, 'ubah'])->whereUuid('id');
    Route::delete('/modul/{id}', [KelolaModulController::class, 'hapus'])->whereUuid('id');
    Route::get('/menu', [KelolaMenuController::class, 'tampil']);
    Route::post('/menu', [KelolaMenuController::class, 'tambah']);
    Route::put('/menu/urutan', [KelolaMenuController::class, 'urutkan']);
    Route::patch('/menu/{id}', [KelolaMenuController::class, 'ubah'])->whereUuid('id');
    Route::delete('/menu/{id}', [KelolaMenuController::class, 'hapus'])->whereUuid('id');
});
