<?php

namespace App\Http\Controllers\Kanal;

use App\Google\GalatGoogle;
use App\Google\KlienGoogle;
use App\Http\Controllers\Kanal\Helper\LayananKanal;
use App\Http\Controllers\Umum\Controller;
use App\Models\Akun\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class OauthController extends Controller
{
    private const KUNCI = 'oauth_google';

    public function __construct(private readonly KlienGoogle $google) {}

    public function mulai(Request $request): RedirectResponse
    {
        // Permintaan JSON tetap dijawab 401/503; peramban dikembalikan ke frontend.
        if ($request->user() === null) {
            if ($request->expectsJson()) {
                throw new AuthenticationException;
            }

            return $this->keFrontend('/masuk?hasil=belum_masuk');
        }

        if (! $this->google->siap()) {
            abort_if($request->expectsJson(), 503);

            return $this->hasil('belum_siap');
        }

        $state = Str::random(40);
        $verifier = Str::random(64);

        $request->session()->put(self::KUNCI, [
            'state' => $state,
            'verifier' => $verifier,
            'user_id' => $request->user()->getAuthIdentifier(),
        ]);

        return redirect()->away($this->google->urlIzin($state, $verifier));
    }

    public function kembali(Request $request, LayananKanal $layanan): RedirectResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return $this->keFrontend('/masuk');
        }

        // pull: state hanya bisa dipakai sekali.
        $simpanan = $request->session()->pull(self::KUNCI);
        $state = $request->query('state');

        if (! is_array($simpanan) || ! is_string($state)
            || ! hash_equals((string) $simpanan['state'], $state)
            || $simpanan['user_id'] !== $user->id) {
            return $this->hasil('state_tidak_sah');
        }

        $galat = $request->query('error');

        if ($galat !== null) {
            return $this->hasil($galat === 'access_denied' ? 'ditolak_pengguna' : 'gagal_google');
        }

        $kode = $request->query('code');

        if (! is_string($kode) || $kode === '') {
            return $this->hasil('gagal_google');
        }

        // try-catch: ini navigasi peramban, kegagalan Google harus kembali ke halaman kanal.
        try {
            $token = $this->google->tukarKode($kode, (string) $simpanan['verifier']);

            return $this->hasil($layanan->sambungkan($user, $token));
        } catch (GalatGoogle $e) {
            report($e);

            return $this->hasil('gagal_google');
        }
    }

    private function hasil(string $kode): RedirectResponse
    {
        return $this->keFrontend("/kanal?hasil={$kode}");
    }

    private function keFrontend(string $jalur): RedirectResponse
    {
        return redirect()->away(rtrim((string) config('services.frontend.url'), '/').$jalur);
    }
}
