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
    Route::get('/kanal/oauth/kembali', [OauthController::class, 'kembali']);
    // Navigasi peramban: tamu diperiksa di controller supaya bisa dialihkan.
    Route::get('/kanal/oauth/mulai', [OauthController::class, 'mulai']);

    Route::middleware('auth:web')->group(function (): void {
        Route::post('/logout', [SesiController::class, 'keluar']);
        Route::get('/saya', [SesiController::class, 'saya']);
        Route::delete('/akun', [AkunController::class, 'hapus'])->middleware('throttle:hapus-akun');
        Route::put('/sandi', [AkunController::class, 'gantiSandi'])->middleware('throttle:sandi');
        Route::get('/kanal', [KanalController::class, 'daftar']);
        Route::get('/kanal/{id}/ringkasan', [DataKanalController::class, 'ringkasan'])->where('id', '[0-9]{1,18}');
        Route::get('/kanal/{id}/video', [DataKanalController::class, 'video'])->where('id', '[0-9]{1,18}');
        Route::delete('/kanal/{id}', [KanalController::class, 'putus'])->where('id', '[0-9]{1,18}');
        Route::get('/laporan', [LaporanController::class, 'daftar']);
        Route::get('/notifikasi', [NotifikasiController::class, 'daftar']);
        Route::post('/notifikasi/{id}/baca', [NotifikasiController::class, 'baca'])->where('id', '[0-9]{1,18}');
        Route::get('/pengaturan', [PengaturanController::class, 'tampil']);
        Route::put('/pengaturan', [PengaturanController::class, 'simpan']);
        Route::get('/kalender', [KalenderController::class, 'daftar']);
        Route::post('/kalender', [KalenderController::class, 'buat']);
        Route::get('/kalender/bulan', [KalenderController::class, 'bulan']);
        Route::get('/kalender/tertunggak', [KalenderController::class, 'tertunggak']);
        Route::get('/kalender/{id}', [KalenderController::class, 'tampil'])->where('id', '[0-9]{1,18}');
        Route::patch('/kalender/{id}', [KalenderController::class, 'ubah'])->where('id', '[0-9]{1,18}');
        Route::delete('/kalender/{id}', [KalenderController::class, 'hapus'])->where('id', '[0-9]{1,18}');
        Route::get('/kalender/{id}/tahap', [EpisodeController::class, 'tahap'])->where('id', '[0-9]{1,18}');
        Route::post('/kalender/{id}/tahap', [EpisodeController::class, 'siapkan'])->where('id', '[0-9]{1,18}');
        Route::patch('/kalender/{id}/tahap/{tahap}', [EpisodeController::class, 'ubahTahap'])
            ->where(['id' => '[0-9]{1,18}', 'tahap' => 'riset|rekam|edit|unggah|klip|bagikan']);
        Route::get('/kalender/{id}/angka', [EpisodeController::class, 'angka'])->where('id', '[0-9]{1,18}');
        Route::get('/kalender/{id}/draf', [DrafController::class, 'tampil'])->where('id', '[0-9]{1,18}');
        Route::post('/kalender/{id}/draf/{jenis}', [DrafController::class, 'buat'])
            ->where(['id' => '[0-9]{1,18}', 'jenis' => 'kerangka|paket']);
        Route::put('/kalender/{id}/draf/{jenis}', [DrafController::class, 'simpan'])
            ->where(['id' => '[0-9]{1,18}', 'jenis' => 'kerangka|paket']);
        Route::get('/ide', [IdeController::class, 'daftar']);
        Route::post('/ide', [IdeController::class, 'buat']);
        Route::patch('/ide/{id}', [IdeController::class, 'ubah'])->where('id', '[0-9]{1,18}');
        Route::delete('/ide/{id}', [IdeController::class, 'hapus'])->where('id', '[0-9]{1,18}');
        Route::post('/ide/{id}/jadikan-episode', [IdeController::class, 'jadikanEpisode'])->where('id', '[0-9]{1,18}');
        Route::get('/rencana', [RencanaController::class, 'tampil']);
        Route::post('/rencana', [RencanaController::class, 'buat']);
        Route::post('/rencana/{id}/setujui', [RencanaController::class, 'setujui'])->where('id', '[0-9]{1,18}');
        Route::get('/percakapan', [PercakapanController::class, 'daftar']);
        Route::post('/percakapan', [PercakapanController::class, 'buat'])->middleware('throttle:percakapan');
        Route::delete('/percakapan/{id}', [PercakapanController::class, 'hapus'])->where('id', '[0-9]{1,18}');
        Route::get('/percakapan/{id}/pesan', [PercakapanController::class, 'pesan'])->where('id', '[0-9]{1,18}');
        Route::post('/percakapan/{id}/pesan', [PercakapanController::class, 'kirim'])->where('id', '[0-9]{1,18}');
        Route::get('/kuota', [PercakapanController::class, 'kuota']);
    });
});
