<?php

namespace App\Google;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;

class KlienGoogle
{
    public const SCOPE = [
        'https://www.googleapis.com/auth/youtube.readonly',
        'https://www.googleapis.com/auth/yt-analytics.readonly',
    ];

    private const ALAMAT_IZIN = 'https://accounts.google.com/o/oauth2/v2/auth';

    private const ALAMAT_TOKEN = 'https://oauth2.googleapis.com/token';

    private const ALAMAT_CABUT = 'https://oauth2.googleapis.com/revoke';

    private const ALAMAT_KANAL = 'https://www.googleapis.com/youtube/v3/channels';

    public function siap(): bool
    {
        return filled(config('services.google.client_id'))
            && filled(config('services.google.client_secret'))
            && filled(config('services.google.redirect'));
    }

    public function urlIzin(string $state, #[SensitiveParameter] string $verifier): string
    {
        return self::ALAMAT_IZIN.'?'.http_build_query([
            'client_id' => config('services.google.client_id'),
            'redirect_uri' => config('services.google.redirect'),
            'response_type' => 'code',
            'scope' => implode(' ', self::SCOPE),
            'access_type' => 'offline',
            'prompt' => 'consent',
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]);
    }

    public function tukarKode(#[SensitiveParameter] string $kode, #[SensitiveParameter] string $verifier): TokenGoogle
    {
        $jawaban = $this->mintaToken('tukar_kode', [
            'grant_type' => 'authorization_code',
            'code' => $kode,
            'code_verifier' => $verifier,
            'redirect_uri' => config('services.google.redirect'),
        ]);

        $refresh = $jawaban->json('refresh_token');
        $scope = $jawaban->json('scope');

        return new TokenGoogle(
            $this->tokenAksesDari('tukar_kode', $jawaban),
            is_string($refresh) && $refresh !== '' ? $refresh : null,
            is_string($scope) ? explode(' ', $scope) : [],
        );
    }

    /**
     * Access token baru. Izin yang sudah mati ditandai kodeGoogle "invalid_grant".
     */
    public function segarkan(#[SensitiveParameter] string $refreshToken): string
    {
        $jawaban = $this->mintaToken('segarkan', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
        ]);

        return $this->tokenAksesDari('segarkan', $jawaban);
    }

    /**
     * @return array{id: string, judul: string|null}|null null bila akun tidak punya kanal
     */
    public function kanalSaya(#[SensitiveParameter] string $tokenAkses): ?array
    {
        $jawaban = $this->kirim('kanal_saya', fn (PendingRequest $http) => $http
            ->withToken($tokenAkses)
            ->get(self::ALAMAT_KANAL, ['part' => 'snippet', 'mine' => 'true']));

        if ($jawaban->json('error.errors.0.reason') === 'youtubeSignupRequired') {
            return null;
        }

        if (! $jawaban->successful()) {
            throw new GalatGoogle('kanal_saya', $jawaban->status());
        }

        $id = $jawaban->json('items.0.id');
        $judul = $jawaban->json('items.0.snippet.title');

        return is_string($id) && $id !== ''
            ? ['id' => $id, 'judul' => is_string($judul) ? $judul : null]
            : null;
    }

    /**
     * Gagal mencabut tidak boleh menahan penghapusan data, jadi hasilnya hanya ya atau tidak.
     */
    public function cabut(#[SensitiveParameter] string $token): bool
    {
        // try-catch: pemanggil harus tetap lanjut walau Google tidak bisa dihubungi.
        try {
            $jawaban = $this->kirim('cabut', fn (PendingRequest $http) => $http
                ->asForm()
                ->post(self::ALAMAT_CABUT, ['token' => $token]));

            if (! $jawaban->successful()) {
                throw new GalatGoogle('cabut', $jawaban->status());
            }
        } catch (GalatGoogle $e) {
            report($e);

            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $isian
     */
    private function mintaToken(string $langkah, #[SensitiveParameter] array $isian): Response
    {
        $jawaban = $this->kirim($langkah, fn (PendingRequest $http) => $http
            ->asForm()
            ->post(self::ALAMAT_TOKEN, $isian + [
                'client_id' => config('services.google.client_id'),
                'client_secret' => config('services.google.client_secret'),
            ]));

        if (! $jawaban->successful()) {
            $kode = $jawaban->json('error');

            throw new GalatGoogle($langkah, $jawaban->status(), is_string($kode) ? $kode : null);
        }

        return $jawaban;
    }

    private function tokenAksesDari(string $langkah, Response $jawaban): string
    {
        $token = $jawaban->json('access_token');

        if (! is_string($token) || $token === '') {
            throw new GalatGoogle($langkah, $jawaban->status());
        }

        return $token;
    }

    /**
     * @param  Closure(PendingRequest): mixed  $panggil
     */
    private function kirim(string $langkah, Closure $panggil): Response
    {
        // try-catch: pengecualian bawaan membawa permintaan berisi token.
        try {
            /** @var Response $jawaban */
            $jawaban = $panggil(Http::acceptJson()->connectTimeout(5)->timeout(10));
        } catch (ConnectionException) {
            throw new GalatGoogle($langkah);
        }

        return $jawaban;
    }
}
