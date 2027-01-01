<?php

namespace Tests;

use App\Ai\PenyediaTiruan;
use App\Ai\PutaranAi;
use App\Models\Akun\User;
use Illuminate\Support\Facades\DB;

/** Kanal, angka, dan jawaban model tiruan untuk uji chat. */
trait DataChat
{
    use DataLaporan;

    protected function pengguna(int $views = 15872, string $judul = 'Resep Sambal Matah Rumahan'): User
    {
        $user = $this->akun();
        $kanalId = $this->idKanal($user);
        DB::table('statistik_kanal_harian')->where('user_id', $user->id)->update(['views' => 5]);
        DB::table('ringkasan_periode')->insert([
            'user_id' => $user->id, 'kanal_id' => $kanalId, 'periode' => 28, 'sampai_tanggal' => '2026-12-28',
            'views' => $views, 'menit_ditonton' => 40233, 'sub_masuk' => 187, 'sub_keluar' => 22, 'diambil_pada' => now(),
        ]);
        $videoId = $this->video($user, $judul, '2026-12-01 03:00:00');
        DB::table('ringkasan_video')->insert([
            'user_id' => $user->id, 'video_id' => $videoId, 'periode' => 28, 'sampai_tanggal' => '2026-12-28',
            'views' => 5210, 'menit_ditonton' => 13040, 'sub_masuk' => 61, 'diambil_pada' => now(),
        ]);

        return $user->refresh();
    }

    /** Model tiruan menjawab berurutan. */
    protected function model(PutaranAi ...$balasan): PenyediaTiruan
    {
        $ai = $this->ai();
        $ai->putar = function () use (&$balasan): PutaranAi {
            $satu = array_shift($balasan);
            $this->assertNotNull($satu, 'Model dipanggil lebih dari yang disiapkan.');

            return $satu;
        };

        return $ai;
    }
}
