<?php

namespace App\Providers;

use App\Ai\PenyediaAi;
use App\Ai\PenyediaAnthropic;
use App\Isolasi\PenggunaAktif;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(PenggunaAktif::class);
        $this->app->bind(PenyediaAi::class, fn () => new PenyediaAnthropic);
    }

    public function boot(): void
    {
        RateLimiter::for('masuk', function (Request $request) {
            // Berjalan sebelum validasi: email bisa berupa array.
            $email = $request->input('email');

            return [
                Limit::perMinute(5)->by((is_string($email) ? Str::lower($email) : '').'|'.$request->ip()),
                Limit::perMinute(20)->by((string) $request->ip()),
            ];
        });
        RateLimiter::for('undangan', fn (Request $request) => Limit::perMinute(10)->by((string) $request->ip()));
        RateLimiter::for('percakapan', fn (Request $request) => Limit::perMinute(30)->by((string) $request->user()?->getAuthIdentifier()));
        RateLimiter::for('hapus-akun', fn (Request $request) => Limit::perMinute(5)->by((string) $request->user()?->getAuthIdentifier()));
    }
}
