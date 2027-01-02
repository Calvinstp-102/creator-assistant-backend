<?php

namespace Tests\Feature;

use App\Google\KlienYoutube;
use App\Http\Controllers\Tanya\Helper\AlatChat;
use App\Isolasi\PenggunaAktif;
use App\Models\Akun\User;
use App\Models\Kanal\Kanal;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DataLaporan;
use Tests\TestCase;

class ThumbnailTest extends TestCase
{
    use DataLaporan, RefreshDatabase;

    /**
     * @return array<string, array{mixed, bool}> alamat dari YouTube, diterima
     */
    public static function alamat(): array
    {
        $awal = 'https://i.ytimg.com/vi/abc/';
        $pas = $awal.str_repeat('a', 255 - strlen($awal));

        return [
            'ytimg' => [$awal.'mqdefault.jpg', true],
            'subdomain lain' => ['https://i9.ytimg.com/vi/abc/mqdefault.jpg?sqp=x&rs=y', true],
            'pas 255' => [$pas, true],
            'lebih dari 255' => [$pas.'a', false],
            'http' => ['http://i.ytimg.com/vi/abc/mqdefault.jpg', false],
            'host lain' => ['https://jahat.example/vi/abc/mqdefault.jpg', false],
            'akhiran mirip' => ['https://jahatytimg.com/a.jpg', false],
            'ytimg sebagai awalan' => ['https://i.ytimg.com.jahat.example/a.jpg', false],
            'ytimg di jalur' => ['https://jahat.example/.ytimg.com/a.jpg', false],
            'ytimg di kueri' => ['https://jahat.example?h=i.ytimg.com', false],
            'userinfo' => ['https://i.ytimg.com@jahat.example/a.jpg', false],
            'garis miring terbalik' => ['https://jahat.example\\@i.ytimg.com/a.jpg', false],
            'port' => ['https://i.ytimg.com:8443/a.jpg', false],
            'baris baru' => ["https://i.ytimg.com/a.jpg\n", false],
            'tanpa skema' => ['//i.ytimg.com/a.jpg', false],
            'bukan string' => [['x'], false],
            'tidak ada' => [null, false],
        ];
    }

    #[DataProvider('alamat')]
    public function test_hanya_alamat_https_ytimg_yang_disimpan(mixed $alamat, bool $diterima): void
    {
        Http::fake(['*' => Http::response(['items' => [
            ['id' => 'abc', 'snippet' => ['title' => 'x', 'thumbnails' => ['medium' => ['url' => $alamat]]]],
        ]])]);

        $this->assertSame($diterima ? $alamat : null, app(KlienYoutube::class)->detailVideo('akses', ['abc'])[0]['thumbnail_url']);
    }

    public function test_tiga_tempat_mengirim_gambar_dan_tautan_hanya_ke_pemiliknya(): void
    {
        [$a, $video] = $this->dataTampil();
        $gambar = ['thumbnail' => 'https://i.ytimg.com/vi/vidA/mqdefault.jpg', 'tautan' => 'https://www.youtube.com/watch?v=vidA'];
        $kanal = $this->uuid('kanal', $this->idKanal($a));
        $item = $this->uuid('kalender_item', (int) DB::table('kalender_item')->value('id'));

        $this->actingAs($a);
        foreach ([
            "/api/kanal/{$kanal}/video" => 'data.items.0',
            "/api/kalender/{$item}/angka" => 'data.video',
            '/api/laporan' => 'data.items.0.video_terbit.0',
        ] as $jalur => $letak) {
            $hasil = $this->getJson($jalur)->assertOk()->json($letak);
            $this->assertSame($gambar, ['thumbnail' => $hasil['thumbnail'], 'tautan' => $hasil['tautan']], $jalur);
        }

        // Belum direkam atau sudah dikosongkan: gambar null, tautan tetap.
        DB::table('video')->where('id', $video)->update(['thumbnail_url' => null]);
        $this->getJson("/api/kanal/{$kanal}/video")
            ->assertJsonPath('data.items.0.thumbnail', null)
            ->assertJsonPath('data.items.0.tautan', $gambar['tautan']);

        $this->actingAs($b = $this->akun());
        $this->getJson("/api/kanal/{$kanal}/video")->assertNotFound();
        $this->getJson("/api/kalender/{$item}/angka")->assertNotFound();
        $this->assertStringNotContainsString('vidA', (string) $this->getJson('/api/laporan')->getContent());
        $this->assertStringNotContainsString('vidA', (string) $this->getJson("/api/kanal/{$this->uuid('kanal', $this->idKanal($b))}/video")->getContent());
    }

    public function test_gambar_dan_tautan_tidak_masuk_bahan_ai(): void
    {
        [$a, $video] = $this->dataTampil();

        $bahan = app(PenggunaAktif::class)->sebagai($a->id, function () use ($video): array {
            $alat = app(AlatChat::class);
            $kanal = Kanal::firstOrFail();

            return [
                $alat->jalankan('daftar_video', [], $kanal, 'Asia/Jakarta'),
                $alat->jalankan('detail_video', ['id' => $this->uuid('video', $video)], $kanal, 'Asia/Jakarta'),
            ];
        });
        // Narasi laporan yang dikirim ke model sudah ditulis di dataTampil().
        $this->assertCount(1, $this->ai()->panggilan);

        $semua = (string) json_encode([$bahan, $this->ai()->panggilan], JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Episode bergambar', $semua);

        // Nama field, bukan kata "tautan": prompt sistem memang memuat kata itu.
        foreach (['ytimg', 'youtube.com', 'vidA', 'thumbnail', '"tautan":'] as $terlarang) {
            $this->assertStringNotContainsString($terlarang, $semua);
        }
    }

    /**
     * Satu akun dengan video bergambar yang terbit di minggu laporan dan dipilih di kalender.
     *
     * @return array{User, int}
     */
    private function dataTampil(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-30 12:00:00', 'UTC'));
        config(['laporan.pengiriman_aktif' => true]);
        Mail::fake();
        $this->palsukanRingkasan();

        $a = $this->akun();
        $video = $this->video($a, 'Episode bergambar', '2026-12-22 08:00:00');
        DB::table('video')->where('id', $video)->update([
            'youtube_video_id' => 'vidA', 'thumbnail_url' => 'https://i.ytimg.com/vi/vidA/mqdefault.jpg',
        ]);
        DB::table('kalender_item')->insert([
            'user_id' => $a->id, 'judul' => 'Episode', 'status' => 'terbit', 'terbit_pada' => '2026-12-22', 'video_id' => $video,
        ]);
        Artisan::call('laporan:kirim');

        return [$a, $video];
    }
}
