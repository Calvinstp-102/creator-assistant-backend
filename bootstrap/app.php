<?php

use App\Exceptions\GalatApi;
use App\Http\Middleware\PastikanModul;
use App\Http\Middleware\PastikanPengelola;
use App\Http\Middleware\PastikanSetuju;
use App\Http\Middleware\TolakTeksRusak;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Log;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->group('sesi', [
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            // Sesi yang menyimpan sandi lama berakhir (ganti sandi).
            AuthenticateSession::class,
            PreventRequestForgery::class,
        ]);
        $middleware->alias([
            'setuju' => PastikanSetuju::class,
            'modul' => PastikanModul::class,
            'pengelola' => PastikanPengelola::class,
        ]);
        // Tidak ada halaman masuk di backend: tamu dijawab 401.
        $middleware->redirectGuestsTo(fn () => null);
        $middleware->trimStrings(except: ['sandi', 'sandi_lama', 'sandi_baru']);
        $middleware->append(TolakTeksRusak::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(new GalatApi);
        // Pesan bawaan memuat nilai kueri (judul kanal, email), jadi tidak dicatat.
        $exceptions->report(function (QueryException $e): bool {
            Log::error('Kueri basis data gagal.', ['sqlstate' => $e->getCode(), 'sql' => $e->getSql()]);

            return false;
        });
    })->create();
