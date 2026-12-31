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

            $email = is_string($email) ? Str::lower($email) : '';
            $batas = [
                Limit::perMinute(5)->by($email.'|'.$request->ip()),
                Limit::perMinute(20)->by((string) $request->ip()),
            ];

            // Dari alamat mana pun; jedanya habis sendiri, akun tidak terkunci permanen.
            if ($email !== '') {
                $batas[] = Limit::perHour(20)->by('email|'.$email);
            }

            return $batas;
        });
        RateLimiter::for('sandi', fn (Request $request) => Limit::perMinute(5)->by((string) $request->user()?->getAuthIdentifier()));
        RateLimiter::for('undangan', fn (Request $request) => Limit::perMinute(10)->by((string) $request->ip()));
        RateLimiter::for('percakapan', fn (Request $request) => Limit::perMinute(30)->by((string) $request->user()?->getAuthIdentifier()));
        RateLimiter::for('hapus-akun', fn (Request $request) => Limit::perMinute(5)->by((string) $request->user()?->getAuthIdentifier()));
    }
}
