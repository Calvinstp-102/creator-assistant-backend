<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class VideoThumbnailDbTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRASI = 'migrations/2027_01_02_000028_add_thumbnail_url_to_video_table.php';

    public function test_kolom_boleh_kosong_dan_menampung_alamat(): void
    {
        $id = $this->video();
        $this->assertNull(DB::table('video')->where('id', $id)->value('thumbnail_url'));

        $alamat = 'https://i.ytimg.com/vi/dQw4w9WgXcQ/mqdefault.jpg';
        DB::table('video')->where('id', $id)->update(['thumbnail_url' => $alamat]);

        $this->assertSame($alamat, DB::table('video')->where('id', $id)->value('thumbnail_url'));
    }

    public function test_migrasi_bisa_dibalik_tanpa_menghapus_baris_video(): void
    {
        $id = $this->video();
        $migrasi = require database_path(self::MIGRASI);

        $migrasi->down();
        $this->assertFalse(Schema::hasColumn('video', 'thumbnail_url'));
        $migrasi->up();

        $this->assertTrue(Schema::hasColumn('video', 'thumbnail_url'));
        $this->assertSame('Judul', DB::table('video')->where('id', $id)->value('judul'));
    }

    private function video(): int
    {
        return DB::table('video')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'user_id' => 1,
            'kanal_id' => 1,
            'youtube_video_id' => 'dQw4w9WgXcQ',
            'judul' => 'Judul',
        ]);
    }
}
