<?php

use App\Http\Controllers\AkunController;
use App\Http\Controllers\DataKanalController;
use App\Http\Controllers\DrafController;
use App\Http\Controllers\EpisodeController;
use App\Http\Controllers\IdeController;
use App\Http\Controllers\KalenderController;
use App\Http\Controllers\KanalController;
use App\Http\Controllers\KesehatanController;
use App\Http\Controllers\LaporanController;
use App\Http\Controllers\NotifikasiController;
use App\Http\Controllers\OauthController;
use App\Http\Controllers\PengaturanController;
use App\Http\Controllers\PercakapanController;
use App\Http\Controllers\RencanaController;
use App\Http\Controllers\SesiController;
use App\Http\Controllers\UndanganController;
use Illuminate\Support\Facades\Route;

// Tanpa sesi: harus tetap menjawab 503 saat basis data mati.
Route::get('/kesehatan', KesehatanController::class);

Route::middleware('sesi')->group(function (): void {
    Route::get('/csrf', fn () => response()->noContent());

    Route::post('/undangan/terima', [UndanganController::class, 'terima'])->middleware('throttle:undangan');
    Route::post('/login', [SesiController::class, 'masuk'])->middleware('throttle:masuk');

    // Tanpa sesi dialihkan ke halaman masuk, bukan 401.
    Route::get('/kanal/oauth/kembali', [OauthController::class, 'kembali'])->middleware('setuju:alih');
    // Navigasi peramban: tamu diperiksa di controller supaya bisa dialihkan.
    Route::get('/kanal/oauth/mulai', [OauthController::class, 'mulai'])->middleware('setuju:alih');

    Route::middleware('auth:web')->group(function (): void {
        Route::post('/logout', [SesiController::class, 'keluar']);
        Route::get('/saya', [SesiController::class, 'saya']);
        Route::delete('/akun', [AkunController::class, 'hapus'])->middleware('throttle:hapus-akun');
        Route::put('/sandi', [AkunController::class, 'gantiSandi'])->middleware('throttle:sandi');
        Route::post('/persetujuan', [AkunController::class, 'setujui']);

        // Rute baru masuk grup ini, kecuali yang harus tetap terbuka bagi yang menolak (PersetujuanTest).
        Route::middleware('setuju')->group(function (): void {
            Route::get('/kanal', [KanalController::class, 'daftar']);
            Route::get('/kanal/{id}/ringkasan', [DataKanalController::class, 'ringkasan'])->whereUuid('id');
            Route::get('/kanal/{id}/video', [DataKanalController::class, 'video'])->whereUuid('id');
            Route::delete('/kanal/{id}', [KanalController::class, 'putus'])->whereUuid('id');
            Route::get('/laporan', [LaporanController::class, 'daftar']);
            Route::get('/notifikasi', [NotifikasiController::class, 'daftar']);
            Route::post('/notifikasi/{id}/baca', [NotifikasiController::class, 'baca'])->whereUuid('id');
            Route::get('/pengaturan', [PengaturanController::class, 'tampil']);
            Route::put('/pengaturan', [PengaturanController::class, 'simpan']);
            Route::get('/kalender', [KalenderController::class, 'daftar']);
            Route::post('/kalender', [KalenderController::class, 'buat']);
            Route::get('/kalender/bulan', [KalenderController::class, 'bulan']);
            Route::get('/kalender/tertunggak', [KalenderController::class, 'tertunggak']);
            Route::get('/kalender/{id}', [KalenderController::class, 'tampil'])->whereUuid('id');
            Route::patch('/kalender/{id}', [KalenderController::class, 'ubah'])->whereUuid('id');
            Route::delete('/kalender/{id}', [KalenderController::class, 'hapus'])->whereUuid('id');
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
            Route::get('/rencana', [RencanaController::class, 'tampil']);
            Route::post('/rencana', [RencanaController::class, 'buat']);
            Route::post('/rencana/{id}/setujui', [RencanaController::class, 'setujui'])->whereUuid('id');
            Route::get('/percakapan', [PercakapanController::class, 'daftar']);
            Route::post('/percakapan', [PercakapanController::class, 'buat'])->middleware('throttle:percakapan');
            Route::delete('/percakapan/{id}', [PercakapanController::class, 'hapus'])->whereUuid('id');
            Route::get('/percakapan/{id}/pesan', [PercakapanController::class, 'pesan'])->whereUuid('id');
            Route::post('/percakapan/{id}/pesan', [PercakapanController::class, 'kirim'])->whereUuid('id');
            Route::get('/kuota', [PercakapanController::class, 'kuota']);
        });
    });
});
