<?php

namespace Tests\Feature;

use App\Http\Controllers\Kanal\Helper\LayananRekam;
use App\Isolasi\PenggunaAktif;
use App\Models\Akun\User;
use App\Models\Kanal\Kanal;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Tests\TestCase;

class RekamTest extends TestCase
{
    use RefreshDatabase;

    private const TABEL = ['video', 'statistik_kanal_harian', 'statistik_video_harian', 'ringkasan_periode', 'ringkasan_video', 'rekam_jalan'];

    /** Jawaban Google tiruan; diubah per uji. */
    private int $views = 100;

    private string $gambar = 'mqdefault';

    /** @var list<list<int|string>>|null Baris laporan harian kanal. */
    private ?array $harian = null;

    /** @var list<string> */
    private array $unggahan = ['vid-1', 'vid-2'];

    /** @var array<string, array{int, string}> langkah => [status, sebab] */
    private array $gagal = [];

    /** Kanal yang token aksesnya ditolak Google. */
    private ?string $rusak = null;

    /** @var list<array<string, mixed>>|null Jawaban playlistItems per pageToken. */
    private ?array $halaman = null;

    /** Langkah yang membuat jam melompat ke hari berikutnya. */
    private ?string $lompatSaat = null;

    /** @var list<string> Video yang muncul di laporan per periode. */
    private array $berangka = ['vid-1', 'vid-asing'];

    protected function setUp(): void
    {
        parent::setUp();

        // 12.00 UTC = 04.00 Pasifik, tanggal Pasifik 2026-12-30.
        $this->travelTo(CarbonImmutable::parse('2026-12-30 12:00:00', 'UTC'));
        Http::fake(fn (Request $permintaan) => $this->jawab($permintaan));
    }

    public function test_rekaman_pertama_menarik_seratus_hari_dan_menyimpan(): void
    {
        $a = User::factory()->create();
        $this->kanalMilik($a);

        $this->assertSame('Kanal direkam: 1, sebagian: 0, gagal: 0', $this->rekam());

        $this->assertSame(['2026-09-21', '2026-12-30'], $this->rentangHarian()[0]);
        $harian = DB::table('statistik_kanal_harian')->orderBy('tanggal')->get();
        $this->assertSame(['2026-12-27', '2026-12-28', '2026-12-30'], $harian->pluck('tanggal')->all());
        $this->assertSame([100, 0, null], $harian->pluck('views')->all());
        // Total subscriber hanya di baris tanggal ambil.
        $this->assertSame([null, null, 1234], $harian->pluck('sub_total')->all());
        $this->assertSame(
            [7 => '2026-12-28', 28 => '2026-12-28', 90 => '2026-12-28'],
            DB::table('ringkasan_periode')->orderBy('periode')->pluck('sampai_tanggal', 'periode')->all(),
        );
        $this->assertDatabaseHas('video', [
            'youtube_video_id' => 'vid-1', 'judul' => 'Video vid-1', 'durasi' => 3723, 'terbit_pada' => '2026-12-01 05:00:00',
            'thumbnail_url' => 'https://i.ytimg.com/vi/vid-1/mqdefault.jpg',
        ]);
        $this->assertSame(2, DB::table('statistik_video_harian')->count());
        $this->assertDatabaseHas('kanal', ['judul' => 'Judul Baru']);
        $this->assertDatabaseHas('rekam_jalan', ['status' => 'sukses', 'tanggal_target' => '2026-12-30', 'sebab' => null]);

        $this->actingAs($a)->getJson('/api/kanal')
            ->assertJsonPath('data.0.data_sampai', '2026-12-28')
            ->assertJsonPath('data.0.direkam_pada', '2026-12-30T12:00:00+00:00')
            ->assertJsonPath('data.0.rekam_gagal', null);
    }

    public function test_jalan_dua_kali_tidak_menggandakan_dan_revisi_menimpa(): void
    {
        $this->kanalMilik(User::factory()->create());
        $this->rekam();
        $sebelum = $this->jumlahBaris();

        // Sudah berhasil hari ini: tidak ada panggilan baru.
        $panggilan = count(Http::recorded());
        $this->assertSame('Kanal direkam: 0, sebagian: 0, gagal: 0', $this->rekam());
        $this->assertCount($panggilan, Http::recorded());

        $this->views = 150;
        $this->gambar = 'baru';
        DB::table('rekam_jalan')->delete();
        $this->rekam();

        $this->assertSame($sebelum, $this->jumlahBaris());
        $this->assertDatabaseHas('video', ['youtube_video_id' => 'vid-1', 'thumbnail_url' => 'https://i.ytimg.com/vi/vid-1/baru.jpg']);
        $this->assertDatabaseHas('statistik_kanal_harian', ['tanggal' => '2026-12-27', 'views' => 150]);
        $this->assertDatabaseHas('statistik_kanal_harian', ['tanggal' => '2026-12-30', 'sub_total' => 1234]);
    }

    public function test_angka_per_video_diambil_per_periode_dan_tampil_persis(): void
    {
        $a = User::factory()->create();
        $kanal = $this->kanalMilik($a);
        $this->rekam();

        // Video di luar laporan dan id yang tidak dikenal tidak punya baris.
        $this->assertSame(3, DB::table('ringkasan_video')->count());
        $permintaan = Http::recorded(fn (Request $p) => ($p->data()['dimensions'] ?? null) === 'video')
            ->map(fn (array $r) => $r[0]->data())->values()->all();
        $this->assertSame(['2026-12-22', '2026-12-01', '2026-09-30'], array_column($permintaan, 'startDate'));
        $this->assertSame(['2026-12-28', '2026-12-28', '2026-12-28'], array_column($permintaan, 'endDate'));
        $this->assertSame(['-views', '200'], [$permintaan[0]['sort'], $permintaan[0]['maxResults']]);

        $this->actingAs($a)->getJson("/api/kanal/{$this->uuid('kanal', $kanal->id)}/video?periode=7")
            ->assertOk()
            ->assertJsonPath('data.items.0.judul', 'Video vid-1')
            ->assertJsonPath('data.items.0.views', 107)
            ->assertJsonPath('data.items.0.menit_ditonton', 40)
            ->assertJsonPath('data.items.0.sub_masuk', 0)
            ->assertJsonPath('data.items.1.views', null);
        $this->getJson("/api/kanal/{$this->uuid('kanal', $kanal->id)}/ringkasan?periode=90")
            ->assertOk()
            ->assertJsonPath('data.agregat', ['views' => 700, 'menit_ditonton' => 70, 'sub_masuk' => 7, 'sub_keluar' => 1])
            ->assertJsonPath('meta.data_sampai', '2026-12-28');
    }

    public function test_ulang_merekam_walau_hari_ini_sudah_berhasil_dan_mengganti_baris_periode(): void
    {
        $this->kanalMilik(User::factory()->create());
        $this->rekam();
        $sebelum = $this->jumlahBaris();

        $this->views = 150;
        $this->berangka = ['vid-2'];
        $this->assertSame(0, Artisan::call('rekam:jalan', ['--ulang' => true]));
        $this->assertStringContainsString('Kanal direkam: 1', Artisan::output());

        $this->assertSame(['rekam_jalan' => 2] + $sebelum, ['rekam_jalan' => 2] + $this->jumlahBaris());
        $this->assertSame(2, DB::table('rekam_jalan')->count());
        $this->assertSame(
            ['vid-2'],
            DB::table('ringkasan_video')->join('video', 'video.id', '=', 'video_id')->distinct()->pluck('youtube_video_id')->all(),
        );
        $this->assertDatabaseHas('ringkasan_video', ['periode' => 7, 'views' => 157]);
    }

    public function test_akhir_periode_tidak_mundur_dari_data_tersimpan(): void
    {
        $a = User::factory()->create();
        $kanal = $this->kanalMilik($a);
        $this->rekam();

        // Jawaban harian berikutnya berhenti sehari lebih awal daripada yang sudah tersimpan.
        $this->travel(1)->days();
        $this->harian = [['2026-12-27', 100, 10, 2, 1]];
        $this->rekam();

        foreach (['ringkasan_periode', 'ringkasan_video'] as $tabel) {
            $this->assertSame(['2026-12-28'], DB::table($tabel)->distinct()->pluck('sampai_tanggal')->all(), $tabel);
        }
        $this->actingAs($a)->getJson("/api/kanal/{$this->uuid('kanal', $kanal->id)}/video?periode=7")
            ->assertJsonPath('meta.data_sampai', '2026-12-28')
            ->assertJsonPath('data.items.0.views', 107);
    }

    public function test_laporan_periode_per_video_gagal_membiarkan_baris_lama(): void
    {
        Exceptions::fake();
        $a = User::factory()->create();
        $kanal = $this->kanalMilik($a);
        $this->rekam();

        $this->travel(1)->days();
        $this->gagal = ['ringkasanVideo' => [400, 'badRequest']];
        $this->assertSame('Kanal direkam: 0, sebagian: 1, gagal: 0', $this->rekam());

        $this->assertSame(3, DB::table('ringkasan_video')->count());
        $this->assertSame(2, DB::table('statistik_video_harian')->count());
        $this->actingAs($a)->getJson('/api/kanal')->assertJsonPath('data.0.video_gagal', 'ditolak_google');
    }

    public function test_angka_analytics_dan_total_subscriber_tidak_saling_menimpa(): void
    {
        $a = User::factory()->create();
        $kanal = $this->kanalMilik($a);
        DB::table('statistik_kanal_harian')->insert([
            'user_id' => $a->id, 'kanal_id' => $kanal->id, 'tanggal' => '2026-12-27', 'sub_total' => 900, 'diambil_pada' => now(),
        ]);
        DB::table('statistik_kanal_harian')->insert([
            'user_id' => $a->id, 'kanal_id' => $kanal->id, 'tanggal' => '2026-12-30', 'views' => 5, 'diambil_pada' => now(),
        ]);

        $this->rekam();

        $this->assertDatabaseHas('statistik_kanal_harian', ['tanggal' => '2026-12-27', 'sub_total' => 900, 'views' => 100]);
        $this->assertDatabaseHas('statistik_kanal_harian', ['tanggal' => '2026-12-30', 'sub_total' => 1234, 'views' => 5]);
    }

    public function test_jeda_panjang_terisi_paling_jauh_seratus_hari(): void
    {
        $this->kanalMilik(User::factory()->create());
        $this->rekam();

        $this->travel(1)->days();
        $this->rekam();
        $this->travel(30)->days();
        $this->rekam();
        $this->travel(200)->days();
        $this->rekam();

        $this->assertSame(
            ['2026-09-21', '2026-12-20', '2026-12-21', '2027-05-10'],
            array_column($this->rentangHarian(), 0),
        );
    }

    public function test_gagal_di_satu_akun_tidak_menghentikan_yang_lain_dan_tanpa_data_setengah(): void
    {
        Exceptions::fake();
        [$a, $b] = [User::factory()->create(), User::factory()->create()];
        $kanalA = $this->kanalMilik($a);
        $this->kanalMilik($b);
        $this->rusak = 'UC-'.$a->id;

        $this->assertSame('Kanal direkam: 1, sebagian: 0, gagal: 1', $this->rekam(1));

        foreach (['video', 'statistik_kanal_harian', 'ringkasan_periode', 'ringkasan_video'] as $tabel) {
            $this->assertSame([$b->id], DB::table($tabel)->distinct()->pluck('user_id')->all(), $tabel);
        }
        $this->assertDatabaseHas('rekam_jalan', ['kanal_id' => $kanalA->id, 'status' => 'gagal', 'sebab' => 'ditolak_google']);
        $this->actingAs($a)->getJson('/api/kanal')
            ->assertJsonPath('data.0.rekam_gagal', 'ditolak_google')
            ->assertJsonPath('data.0.direkam_pada', null)
            ->assertJsonPath('data.0.data_sampai', null);
        $this->actingAs($b)->getJson('/api/kanal')->assertJsonPath('data.0.rekam_gagal', null);
    }

    public function test_gagal_saat_menyimpan_membatalkan_semua(): void
    {
        Exceptions::fake();
        $this->kanalMilik(User::factory()->create());
        // Lebih panjang dari kolom: upsert video gagal sesudah statistik kanal ditulis.
        $this->unggahan = [str_repeat('x', 40)];

        $this->assertSame('Kanal direkam: 0, sebagian: 0, gagal: 1', $this->rekam(1));

        $this->assertSame(0, DB::table('statistik_kanal_harian')->count());
        $this->assertDatabaseHas('kanal', ['direkam_pada' => null]);
        $this->assertDatabaseHas('rekam_jalan', ['status' => 'gagal', 'sebab' => 'galat_lain']);
    }

    public function test_sebab_kuota_dan_gangguan_dibedakan(): void
    {
        Exceptions::fake();
        $this->kanalMilik(User::factory()->create());

        $this->gagal = ['channels' => [403, 'quotaExceeded']];
        $this->rekam(1);
        $this->gagal = ['reports' => [500, 'backendError']];
        $this->rekam(1);

        $this->assertSame(['kuota_google', 'gagal_google'], DB::table('rekam_jalan')->orderBy('id')->pluck('sebab')->all());
    }

    public function test_laporan_per_video_gagal_tidak_menggagalkan_data_kanal(): void
    {
        Exceptions::fake();
        $a = User::factory()->create();
        $this->kanalMilik($a);
        $this->gagal = ['video' => [400, 'badRequest']];

        $this->assertSame('Kanal direkam: 0, sebagian: 1, gagal: 0', $this->rekam());

        $this->assertSame(2, DB::table('video')->count());
        $this->assertSame(3, DB::table('statistik_kanal_harian')->count());
        $this->assertSame(0, DB::table('statistik_video_harian')->count());
        $this->assertDatabaseHas('rekam_jalan', ['status' => 'sebagian', 'sebab' => 'ditolak_google']);
        $this->actingAs($a)->getJson('/api/kanal')
            ->assertJsonPath('data.0.rekam_gagal', null)
            ->assertJsonPath('data.0.video_gagal', 'ditolak_google');
        // Akun lain tidak melihat hasil rekam milik A.
        $b = User::factory()->create();
        $this->kanalMilik($b);
        $this->actingAs($b)->getJson('/api/kanal')->assertJsonPath('data.0.video_gagal', null);
        DB::table('kanal')->where('user_id', $b->id)->delete();

        // Hari yang sama tidak ditarik ulang.
        $panggilan = count(Http::recorded());
        $this->assertSame('Kanal direkam: 0, sebagian: 0, gagal: 0', $this->rekam());
        $this->assertCount($panggilan, Http::recorded());

        // Besoknya dicoba lagi, dengan rentang yang menutup celah angka video.
        $this->travel(1)->days();
        $this->gagal = [];
        $this->assertSame('Kanal direkam: 1, sebagian: 0, gagal: 0', $this->rekam());
        $this->assertSame(2, DB::table('statistik_video_harian')->count());
        $this->assertSame('2026-09-22', $this->rentangHarian()[1][0]);
        $this->actingAs($a)->getJson('/api/kanal')->assertJsonPath('data.0.video_gagal', null);
    }

    /**
     * @return array<string, array{list<array<string, mixed>>}>
     */
    public static function daftarTidakUtuh(): array
    {
        $satu = ['contentDetails' => ['videoId' => 'vid-1']];

        return [
            'kosong' => [[['items' => []]]],
            'item tanpa videoId' => [[['items' => [$satu, ['contentDetails' => []]]]]],
            'token halaman berulang' => [[
                ['items' => [$satu], 'nextPageToken' => '1'],
                ['items' => [$satu], 'nextPageToken' => '1'],
            ]],
            'token halaman berputar' => [[
                ['items' => [$satu], 'nextPageToken' => '1'],
                ['items' => [$satu], 'nextPageToken' => '2'],
                ['items' => [$satu], 'nextPageToken' => '1'],
            ]],
            'halaman lanjutan kosong' => [[['items' => [$satu], 'nextPageToken' => '1'], ['items' => []]]],
            'jumlah tidak cocok' => [[['items' => [$satu], 'pageInfo' => ['totalResults' => 2]]]],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $halaman
     */
    #[DataProvider('daftarTidakUtuh')]
    public function test_daftar_yang_tidak_bisa_dipercaya_tidak_menghapus_video(array $halaman): void
    {
        $this->kanalMilik(User::factory()->create());
        $this->rekam();

        $this->travel(1)->days();
        $this->halaman = $halaman;
        $this->rekam();

        $this->assertSame(2, DB::table('video')->count());
        $this->assertSame(2, DB::table('statistik_video_harian')->count());
    }

    public function test_daftar_dengan_jumlah_cocok_menghapus_video_yang_hilang(): void
    {
        $this->kanalMilik(User::factory()->create());
        $this->rekam();

        $this->travel(1)->days();
        $this->halaman = [['items' => [['contentDetails' => ['videoId' => 'vid-2']]], 'pageInfo' => ['totalResults' => 1]]];
        $this->rekam();

        $this->assertSame(['vid-2'], DB::table('video')->pluck('youtube_video_id')->all());
    }

    public function test_jawaban_sukses_yang_tidak_bisa_dipakai_bukan_galat_google(): void
    {
        Exceptions::fake();
        $a = User::factory()->create();
        $kanal = $this->kanalMilik($a);

        // Status 200 tanpa items.
        $this->gagal = ['channels' => [200, 'cacat']];
        $this->rekam(1);

        // Token milik kanal lain.
        $this->gagal = [];
        DB::table('kanal')->where('id', $kanal->id)->update(['youtube_channel_id' => 'UC-lain']);
        $this->rekam(1);

        $this->assertSame(['galat_lain', 'galat_lain'], DB::table('rekam_jalan')->orderBy('id')->pluck('sebab')->all());
    }

    public function test_tanggal_tetap_satu_walau_jalan_melewati_tengah_malam(): void
    {
        $this->kanalMilik(User::factory()->create());
        $this->lompatSaat = 'channels';

        $this->rekam();

        $this->assertDatabaseHas('rekam_jalan', ['tanggal_target' => '2026-12-30']);
        $this->assertDatabaseHas('statistik_kanal_harian', ['tanggal' => '2026-12-30', 'sub_total' => 1234]);
        $this->assertSame('2026-12-30', $this->rentangHarian()[0][1]);
    }

    public function test_satu_video_diminta_tanpa_dimensi_video(): void
    {
        $this->kanalMilik(User::factory()->create());
        $this->unggahan = ['vid-1'];

        $this->rekam();

        $this->assertSame(1, DB::table('statistik_video_harian')->count());
    }

    public function test_video_yang_hilang_dihapus_hanya_bila_daftar_utuh(): void
    {
        Exceptions::fake();
        $this->kanalMilik(User::factory()->create());
        $this->rekam();

        $this->travel(1)->days();
        $this->gagal = ['playlistItems' => [404, 'playlistNotFound']];
        $this->rekam();
        $this->assertSame(2, DB::table('video')->count());

        $this->travel(1)->days();
        $this->gagal = ['playlistItems' => [500, 'backendError']];
        $this->rekam(1);
        $this->assertSame(2, DB::table('video')->count());

        $this->gagal = [];
        $this->unggahan = ['vid-2'];
        $this->rekam();

        $this->assertSame(['vid-2'], DB::table('video')->pluck('youtube_video_id')->all());
        $this->assertSame(
            DB::table('video')->pluck('id')->all(),
            DB::table('statistik_video_harian')->distinct()->pluck('video_id')->all(),
        );
    }

    public function test_jalan_bersamaan_hanya_satu(): void
    {
        $this->kanalMilik(User::factory()->create());
        $kunci = Cache::lock('rekam:jalan', 60);
        $this->assertTrue($kunci->get());

        $this->assertSame('Rekaman lain sedang berjalan.', $this->rekam());
        Http::assertNothingSent();

        $kunci->release();
        $this->assertSame('Kanal direkam: 1, sebagian: 0, gagal: 0', $this->rekam());
    }

    public function test_token_mati_menghentikan_rekam(): void
    {
        Mail::fake();
        $a = User::factory()->create();
        $this->kanalMilik($a);
        $this->gagal = ['token' => [400, 'invalid_grant']];

        $this->assertSame('Kanal direkam: 0, sebagian: 0, gagal: 0', $this->rekam());

        $this->assertDatabaseHas('kanal', ['status' => 'terputus', 'status_sebab' => 'token_mati']);
        Http::assertSentCount(1);
        $this->assertSame(0, DB::table('rekam_jalan')->count());
    }

    public function test_rekam_atas_kanal_akun_lain_tidak_menulis_apa_pun(): void
    {
        [$a, $b] = [User::factory()->create(), User::factory()->create()];
        $kanalB = $this->kanalMilik($b);

        // Tidak ada foreign key: penjaganya pemeriksaan induk di kode, milik pengguna aktif saja.
        $this->assertNull(app(PenggunaAktif::class)->sebagai($a->id, fn () => app(LayananRekam::class)->rekam($kanalB)));

        foreach (array_diff(self::TABEL, ['kanal']) as $tabel) {
            $this->assertSame(0, DB::table($tabel)->count(), $tabel);
        }
    }

    public function test_putus_kanal_dan_hapus_akun_membersihkan_semua_tabel(): void
    {
        [$a, $b] = [User::factory()->create(), User::factory()->create()];
        $kanalA = $this->kanalMilik($a);
        $this->kanalMilik($b);
        $this->rekam();

        $this->actingAs($a)->deleteJson("/api/kanal/{$this->uuid('kanal', $kanalA->id)}")->assertOk();
        foreach (self::TABEL as $tabel) {
            $this->assertSame(0, $this->jumlahMilik($tabel, $a), $tabel);
            $this->assertGreaterThan(0, $this->jumlahMilik($tabel, $b), $tabel);
        }

        $this->actingAs($b)->deleteJson('/api/akun', ['sandi' => 'password'])->assertOk();
        $this->assertSame(array_fill_keys(self::TABEL, 0), $this->jumlahBaris());
    }

    public function test_metadata_video_dikosongkan_sesudah_tiga_puluh_hari(): void
    {
        $this->kanalMilik(User::factory()->create());
        $this->rekam();

        $this->travel(29)->days();
        Artisan::call('kanal:kosongkan-judul');
        $this->assertSame(2, DB::table('video')->whereNotNull('judul')->count());

        $this->travel(1)->days();
        Artisan::call('kanal:kosongkan-judul');

        $this->assertSame(2, DB::table('video')
            ->whereNull('judul')->whereNull('thumbnail_url')->whereNull('terbit_pada')->whereNull('durasi')->whereNull('metadata_diambil_pada')
            ->count());
        $this->assertSame(2, DB::table('statistik_video_harian')->count());
    }

    public function test_statistik_lebih_dari_tiga_puluh_enam_bulan_dihapus(): void
    {
        $a = User::factory()->create();
        $kanal = $this->kanalMilik($a);
        $milik = ['user_id' => $a->id, 'kanal_id' => $kanal->id];
        $video = DB::table('video')->insertGetId($milik + ['youtube_video_id' => 'lama']);

        // Batasnya 2023-12-30.
        foreach (['2023-12-29', '2023-12-30'] as $tanggal) {
            DB::table('statistik_kanal_harian')->insert($milik + ['tanggal' => $tanggal, 'diambil_pada' => now()]);
            DB::table('statistik_video_harian')->insert(['user_id' => $a->id, 'video_id' => $video, 'tanggal' => $tanggal, 'diambil_pada' => now()]);
            DB::table('ringkasan_periode')->insert($milik + ['periode' => 7, 'sampai_tanggal' => $tanggal, 'diambil_pada' => now()]);
            DB::table('ringkasan_video')->insert([
                'user_id' => $a->id, 'video_id' => $video, 'periode' => $tanggal === '2023-12-29' ? 7 : 28,
                'sampai_tanggal' => $tanggal, 'diambil_pada' => now(),
            ]);
        }
        $jalan = $milik + ['mulai_pada' => now()];
        foreach ([['2026-10-01', 'sukses'], ['2026-10-02', 'sukses'], ['2026-10-03', 'gagal'], ['2026-12-30', 'gagal']] as [$tanggal, $status]) {
            DB::table('rekam_jalan')->insert($jalan + ['tanggal_target' => $tanggal, 'status' => $status]);
        }

        Artisan::call('statistik:hapus-kedaluwarsa');

        $this->assertSame(['2023-12-30'], DB::table('statistik_kanal_harian')->pluck('tanggal')->all());
        $this->assertSame(['2023-12-30'], DB::table('statistik_video_harian')->pluck('tanggal')->all());
        $this->assertSame(['2023-12-30'], DB::table('ringkasan_periode')->pluck('sampai_tanggal')->all());
        $this->assertSame(['2023-12-30'], DB::table('ringkasan_video')->pluck('sampai_tanggal')->all());
        $this->assertSame(['2026-10-02', '2026-12-30'], DB::table('rekam_jalan')->orderBy('id')->pluck('tanggal_target')->all());
    }

    public function test_rawat_membersihkan_lalu_merekam(): void
    {
        $this->kanalMilik(User::factory()->create(), ['judul_diambil_pada' => now()->subDays(40)]);
        Log::shouldReceive('build')->once()->andReturn(Mockery::spy(LoggerInterface::class));

        $this->assertSame(0, Artisan::call('rawat'));

        $keluaran = Artisan::output();
        $this->assertStringContainsString('Judul dikosongkan: 1', $keluaran);
        $this->assertStringContainsString('Kanal direkam: 1', $keluaran);
    }

    public function test_rawat_tetap_menjalankan_langkah_lain_bila_satu_gagal(): void
    {
        Exceptions::fake();
        $this->kanalMilik(User::factory()->create(), ['judul_diambil_pada' => now()->subDays(40)]);
        DB::connection()->beforeExecuting(function (string $kueri): void {
            if (str_contains($kueri, '"undangan"')) {
                throw new RuntimeException('isi rahasia');
            }
        });
        $catatan = Mockery::spy(LoggerInterface::class);
        Log::shouldReceive('build')->once()->andReturn($catatan);

        $this->assertSame(1, Artisan::call('rawat'));

        $keluaran = Artisan::output();
        $this->assertStringContainsString('Gagal: undangan:hapus-kedaluwarsa', $keluaran);
        $this->assertStringContainsString('Baris statistik dihapus: 0', $keluaran);
        $this->assertStringContainsString('Kanal direkam: 1', $keluaran);
        Exceptions::assertReported(RuntimeException::class);
        $catatan->shouldHaveReceived('info')->once()->withArgs(
            fn (string $baris) => str_contains($baris, 'undangan:hapus-kedaluwarsa: gagal (RuntimeException)')
                && str_contains($baris, 'rekam:jalan: ok')
                && ! str_contains($baris, 'isi rahasia'),
        );
    }

    private function jawab(Request $permintaan): mixed
    {
        $alamat = $permintaan->url();
        $isian = $permintaan->data();

        $langkah = match (true) {
            str_contains($alamat, 'oauth2.googleapis.com/token') => 'token',
            str_contains($alamat, 'revoke') => 'cabut',
            str_contains($alamat, '/v3/channels') => 'channels',
            str_contains($alamat, '/v3/playlistItems') => 'playlistItems',
            str_contains($alamat, '/v3/videos') => 'videos',
            ($isian['dimensions'] ?? null) === 'video' => 'ringkasanVideo',
            default => str_starts_with((string) ($isian['filters'] ?? ''), 'video==') ? 'video' : 'reports',
        };

        if ($langkah === $this->lompatSaat) {
            $this->travel(1)->days();
        }

        if (isset($this->gagal[$langkah])) {
            [$status, $sebab] = $this->gagal[$langkah];
            $galat = $langkah === 'token' ? $sebab : ['errors' => [['reason' => $sebab]]];

            return Http::response(['error' => $galat], $status);
        }

        // Token akses memuat pemiliknya supaya jawaban kanal cocok.
        $kanal = str_replace('Bearer akses-', '', $permintaan->header('Authorization')[0] ?? '');

        if ($kanal === $this->rusak) {
            return Http::response(['error' => ['errors' => [['reason' => 'forbidden']]]], 403);
        }

        return Http::response(match ($langkah) {
            'token' => ['access_token' => 'akses-'.str_replace('segar-', '', $isian['refresh_token'])],
            'cabut' => [],
            'channels' => ['items' => [[
                'id' => $kanal,
                'snippet' => ['title' => 'Judul Baru'],
                'statistics' => ['subscriberCount' => '1234'],
                'contentDetails' => ['relatedPlaylists' => ['uploads' => 'UU-satu']],
            ]]],
            'playlistItems' => $this->halamanUnggahan($isian),
            'videos' => ['items' => array_map(fn (string $id) => [
                'id' => $id,
                'snippet' => [
                    'title' => "Video {$id}", 'publishedAt' => '2026-12-01T05:00:00Z',
                    'thumbnails' => ['medium' => ['url' => "https://i.ytimg.com/vi/{$id}/{$this->gambar}.jpg"]],
                ],
                'contentDetails' => ['duration' => 'PT1H2M3S'],
            ], explode(',', $isian['id']))],
            'video' => $this->laporanVideo($isian),
            'ringkasanVideo' => $this->laporanRingkasanVideo($isian),
            default => $this->laporanKanal($isian),
        });
    }

    /**
     * Satu video per halaman supaya penomoran halaman ikut teruji.
     *
     * @param  array<array-key, mixed>  $isian
     * @return array<string, mixed>
     */
    private function halamanUnggahan(array $isian): array
    {
        $ke = (int) ($isian['pageToken'] ?? 0);

        if ($this->halaman !== null) {
            return $this->halaman[$ke];
        }

        return array_filter([
            'items' => array_map(fn (string $id) => ['contentDetails' => ['videoId' => $id]], array_slice($this->unggahan, $ke, 1)),
            'nextPageToken' => $ke + 1 < count($this->unggahan) ? (string) ($ke + 1) : null,
        ], fn ($nilai) => $nilai !== null);
    }

    /**
     * @param  array<array-key, mixed>  $isian
     * @return array<string, mixed>
     */
    private function laporanKanal(array $isian): array
    {
        $kolom = ['views', 'estimatedMinutesWatched', 'subscribersGained', 'subscribersLost'];

        if (! isset($isian['dimensions'])) {
            return $this->laporan($kolom, [[700, 70, 7, 1]]);
        }

        return $this->laporan(['day', ...$kolom], $this->harian ?? [['2026-12-27', $this->views, 10, 2, 1], ['2026-12-28', 0, 0, 0, 0]]);
    }

    /**
     * @param  array<array-key, mixed>  $isian
     * @return array<string, mixed>
     */
    private function laporanVideo(array $isian): array
    {
        $id = explode(',', substr($isian['filters'], strlen('video==')));
        $metrik = ['views', 'estimatedMinutesWatched', 'subscribersGained'];

        if ($isian['dimensions'] === 'day') {
            return $this->laporan(['day', ...$metrik], [['2026-12-27', 9, 3, 0]]);
        }

        return $this->laporan(['day', 'video', ...$metrik], array_map(fn (string $v) => ['2026-12-27', $v, 9, 3, 0], $id));
    }

    /**
     * views = panjang rentang + views tiruan, supaya tiap periode bisa dibedakan.
     *
     * @param  array<array-key, mixed>  $isian
     * @return array<string, mixed>
     */
    private function laporanRingkasanVideo(array $isian): array
    {
        $hari = (int) CarbonImmutable::parse($isian['startDate'])->diffInDays($isian['endDate']) + 1;

        return $this->laporan(
            ['video', 'views', 'estimatedMinutesWatched', 'subscribersGained'],
            array_map(fn (string $v) => [$v, $hari + $this->views, 40, 0], $this->berangka),
        );
    }

    /**
     * @param  list<string>  $kolom
     * @param  list<list<int|string>>  $baris
     * @return array<string, mixed>
     */
    private function laporan(array $kolom, array $baris): array
    {
        return ['columnHeaders' => array_map(fn (string $nama) => ['name' => $nama], $kolom), 'rows' => $baris];
    }

    /**
     * Rentang tanggal tiap permintaan laporan harian kanal.
     *
     * @return list<array{string, string}>
     */
    private function rentangHarian(): array
    {
        $rentang = [];

        foreach (Http::recorded(fn (Request $p) => ($p->data()['dimensions'] ?? null) === 'day' && ! isset($p->data()['filters'])) as [$permintaan]) {
            $isian = $permintaan->data();
            $rentang[] = [(string) $isian['startDate'], (string) $isian['endDate']];
        }

        return $rentang;
    }

    private function rekam(int $kode = 0): string
    {
        $this->assertSame($kode, Artisan::call('rekam:jalan'));

        return trim(Artisan::output());
    }

    /**
     * @return array<string, int>
     */
    private function jumlahBaris(): array
    {
        return array_combine(self::TABEL, array_map(fn (string $t) => DB::table($t)->count(), self::TABEL));
    }

    private function jumlahMilik(string $tabel, User $user): int
    {
        return DB::table($tabel)->where('user_id', $user->id)->count();
    }

    /**
     * @param  array<string, mixed>  $isi
     */
    private function kanalMilik(User $user, array $isi = []): Kanal
    {
        return app(PenggunaAktif::class)->sebagai($user->id, fn () => Kanal::create($isi + [
            'youtube_channel_id' => 'UC-'.$user->id,
            'judul' => 'Judul Lama',
            'refresh_token' => 'segar-UC-'.$user->id,
            'status' => Kanal::AKTIF,
        ]));
    }
}
