<?php

namespace Tests;

use App\Google\KlienGoogle;
use Illuminate\Support\Facades\Http;

trait GooglePalsu
{
    /**
     * @param  array<string, mixed>  $ubah  kunci: token, kanal, cabut
     */
    protected function palsukanGoogle(array $ubah = []): void
    {
        $jawaban = $ubah + [
            'token' => Http::response($this->isiToken()),
            'kanal' => Http::response($this->isiKanal('UC-satu', 'Kanal Satu')),
            'cabut' => Http::response([]),
        ];

        Http::fake([
            'oauth2.googleapis.com/token' => $jawaban['token'],
            'oauth2.googleapis.com/revoke' => $jawaban['cabut'],
            'www.googleapis.com/youtube/v3/channels*' => $jawaban['kanal'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $ubah
     * @return array<string, mixed>
     */
    protected function isiToken(array $ubah = []): array
    {
        return array_filter($ubah + [
            'access_token' => 'akses-rahasia',
            'refresh_token' => 'segar-rahasia',
            'scope' => implode(' ', KlienGoogle::SCOPE),
        ], fn ($nilai) => $nilai !== null);
    }

    /**
     * @return array<string, mixed>
     */
    protected function isiKanal(string $id, string $judul): array
    {
        return ['items' => [['id' => $id, 'snippet' => ['title' => $judul]]]];
    }
}
