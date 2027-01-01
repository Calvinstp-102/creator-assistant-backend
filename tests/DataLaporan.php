<?php

namespace Tests;

use App\Ai\PenyediaAi;
use App\Ai\PenyediaTiruan;
use App\Isolasi\PenggunaAktif;
use App\Models\Akun\User;
use App\Models\Kanal\Kanal;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Kanal dengan data tersimpan dan jawaban YouTube tiruan untuk laporan mingguan. */
trait DataLaporan
{
    protected function ai(): PenyediaTiruan
    {
        $ai = app(PenyediaAi::class);
        $this->assertInstanceOf(PenyediaTiruan::class, $ai);

        return $ai;
    }

    /** views = 1000 + tanggal awal minggu, supaya kedua minggu bisa dibedakan. */
    protected function palsukanRingkasan(): void
    {
        Http::fake(function (Request $p) {
            if (str_contains($p->url(), 'oauth2.googleapis.com/token')) {
                return Http::response(['access_token' => 'akses']);
            }

            $kolom = ['views', 'estimatedMinutesWatched', 'subscribersGained', 'subscribersLost'];
            $views = 1000 + (int) substr((string) $p->data()['startDate'], 8);

            return Http::response([
                'columnHeaders' => array_map(fn (string $n) => ['name' => $n], $kolom),
                'rows' => [[$views, 70, 7, 1]],
            ]);
        });
    }

    protected function akun(string $dataSampai = '2026-12-28'): User
    {
        $user = User::factory()->create();
        $kanal = app(PenggunaAktif::class)->sebagai($user->id, fn () => Kanal::create([
            'youtube_channel_id' => 'UC-'.$user->id,
            'judul' => 'Kanal',
            'refresh_token' => 'segar-'.$user->id,
            'status' => Kanal::AKTIF,
        ]));
        DB::table('statistik_kanal_harian')->insert([
            'user_id' => $user->id, 'kanal_id' => $kanal->id, 'tanggal' => $dataSampai, 'views' => 1, 'diambil_pada' => now(),
        ]);

        return $user;
    }

    protected function idKanal(User $user): int
    {
        return (int) DB::table('kanal')->where('user_id', $user->id)->value('id');
    }

    protected function video(User $user, string $judul, string $terbitUtc): int
    {
        return DB::table('video')->insertGetId([
            'user_id' => $user->id, 'kanal_id' => $this->idKanal($user), 'youtube_video_id' => md5($judul.$user->id),
            'judul' => $judul, 'terbit_pada' => $terbitUtc, 'metadata_diambil_pada' => now()->subDays(10),
        ]);
    }
}
