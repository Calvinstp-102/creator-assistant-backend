<?php

namespace Tests\Feature;

use App\Http\Controllers\Umum\Helper\Modul;
use App\Models\Akun\User;
use App\Models\Episode\Ide;
use App\Models\Kanal\Kanal;
use App\Models\Laporan\Notifikasi;
use App\Models\Rencana\KalenderItem;
use App\Models\Rencana\RencanaMingguan;
use App\Models\Tanya\Percakapan;
use App\Policies\IdePolicy;
use App\Policies\KalenderItemPolicy;
use App\Policies\KanalPolicy;
use App\Policies\NotifikasiPolicy;
use App\Policies\PercakapanPolicy;
use App\Policies\RencanaMingguanPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ModulTest extends TestCase
{
    use RefreshDatabase;

    private const ID = '00000000-0000-4000-8000-000000000000';

    /** Satu GET per modul opsional. */
    private const CONTOH = [
        'dashboard' => '/api/kanal/'.self::ID.'/ringkasan',
        'laporan' => '/api/laporan',
        'tanya' => '/api/percakapan',
        'rencana' => '/api/kalender',
        'episode' => '/api/ide',
    ];

    private const RUTE = [
        'dashboard' => ['kanal/{id}/ringkasan', 'kanal/{id}/video', 'susunan-widget'],
        'laporan' => ['laporan', 'notifikasi'],
        'tanya' => ['percakapan', 'kuota'],
        'rencana' => ['rencana'],
        'episode' => ['ide', 'kalender/{id}/tahap', 'kalender/{id}/angka', 'kalender/{id}/draf'],
    ];

    /** @return array<string, array{string, list<string>}> */
    public static function modulOpsional(): array
    {
        return [
            'dashboard' => ['dashboard', ['dashboard']],
            'laporan' => ['laporan', ['laporan']],
            'tanya' => ['tanya', ['tanya']],
            'rencana ikut mematikan episode' => ['rencana', ['rencana', 'episode']],
            'episode' => ['episode', ['episode']],
        ];
    }

    /** @param list<string> $mati */
    #[DataProvider('modulOpsional')]
    public function test_modul_mati_menjawab_404_dan_yang_lain_tetap(string $modul, array $mati): void
    {
        $this->matikan($modul);
        $this->actingAs(User::factory()->create());

        foreach (self::CONTOH as $nama => $url) {
            $jawaban = $this->getJson($url);

            if (in_array($nama, $mati, true)) {
                $jawaban->assertNotFound()->assertJsonPath('kode', 'modul_nonaktif');
            } else {
                $this->assertNotSame('modul_nonaktif', $jawaban->json('kode'), $nama);
            }
        }

        $this->getJson('/api/kanal')->assertOk();
        $this->getJson('/api/pengaturan')->assertOk();
    }

    /** @param list<string> $mati */
    #[DataProvider('modulOpsional')]
    public function test_modul_mati_tamu_tetap_401_dan_belum_setuju_tetap_ditolak(string $modul, array $mati): void
    {
        $this->matikan($modul);

        $this->getJson(self::CONTOH[$modul])->assertUnauthorized();

        $this->actingAs(User::factory()->belumSetuju()->create());
        $this->getJson(self::CONTOH[$modul])->assertForbidden();
    }

    public function test_tiap_rute_modul_memakai_sakelarnya(): void
    {
        $rute = collect(app('router')->getRoutes()->getRoutes());

        foreach (self::RUTE as $modul => $daftar) {
            foreach ($daftar as $uri) {
                $cocok = $rute->filter(fn ($r): bool => $r->uri() === "api/{$uri}");
                $this->assertNotEmpty($cocok, $uri);

                foreach ($cocok as $r) {
                    $this->assertContains("modul:{$modul}", $r->gatherMiddleware(), $uri);
                }
            }
        }
    }

    /** Rute baru wajib ber-sakelar, atau masuk daftar pengecualian ini dengan sengaja. */
    public function test_semua_rute_bersakelar_kecuali_yang_wajib_dan_publik(): void
    {
        $tanpa = [];

        foreach (app('router')->getRoutes()->getRoutes() as $rute) {
            $sakelar = array_filter($rute->gatherMiddleware(), fn ($m): bool => is_string($m) && str_starts_with($m, 'modul:'));

            if (str_starts_with($rute->uri(), 'api/') && $sakelar === []) {
                $tanpa[] = substr($rute->uri(), 4);
            }
        }

        $tanpa = array_values(array_unique($tanpa));
        sort($tanpa);

        $this->assertSame([
            // Publik dan akun.
            'akun', 'csrf',
            // Sakelar modul sendiri dan kelolanya.
            'kanal', 'kanal/oauth/kembali', 'kanal/oauth/mulai', 'kanal/{id}',
            'kelola/menu', 'kelola/menu/urutan', 'kelola/menu/{id}', 'kelola/modul', 'kelola/modul/{id}',
            'kesehatan', 'login', 'logout', 'modul', 'modul/{id}', 'pengaturan', 'persetujuan', 'sandi', 'saya',
            'undangan/terima',
        ], $tanpa);
    }

    public function test_kalender_tanpa_tahap_saat_episode_mati(): void
    {
        $this->travelTo('2026-12-31 03:00:00');
        $user = User::factory()->create();
        // Jadwalnya belum lewat; hanya tenggat tahapnya.
        $item = DB::table('kalender_item')->insertGetId([
            'user_id' => $user->id, 'judul' => 'Tur Dapur', 'status' => 'dijadwalkan', 'jadwal_pada' => '2027-01-05',
        ]);
        DB::table('tahap_persiapan')->insert([
            'user_id' => $user->id, 'kalender_item_id' => $item, 'tahap' => 'riset', 'tenggat' => '2026-12-28', 'daftar_periksa' => '[]',
        ]);
        $this->actingAs($user);

        $this->getJson('/api/kalender/bulan?bulan=2027-01')->assertOk()->assertJsonCount(1, 'data.items.0.tahap');
        $this->getJson('/api/kalender/tertunggak')->assertOk()->assertJsonCount(1, 'data.items');

        $this->matikan('episode');

        $this->getJson('/api/kalender/bulan?bulan=2027-01')->assertOk()->assertJsonPath('data.items.0.tahap', []);
        $this->getJson('/api/kalender/tertunggak')->assertOk()->assertJsonCount(0, 'data.items');
    }

    public function test_akun_dan_kanal_tidak_bisa_dimatikan(): void
    {
        $user = User::factory()->create();

        // Pilihan pengguna yang tersimpan untuk modul wajib pun diabaikan.
        foreach (DB::table('modul')->whereIn('kode', ['akun', 'kanal'])->pluck('id') as $id) {
            DB::table('modul_pengguna')->insert(['user_id' => $user->id, 'modul_id' => $id, 'aktif' => false]);
        }

        $this->actingAs($user);
        $this->assertTrue(Modul::aktif('akun'));
        $this->assertTrue(Modul::aktif('kanal'));
        $this->assertFalse(Modul::aktif('tidak-ada'));

        $this->getJson('/api/saya')->assertOk();
        $this->getJson('/api/kanal')->assertOk();
    }

    public function test_perintah_terjadwal_dilewati_dan_tercatat_perintah_hapus_tetap_jalan(): void
    {
        config(['laporan.pengiriman_aktif' => true]);
        $this->matikan('dashboard', 'laporan', 'tanya', 'rencana', 'episode');
        $user = User::factory()->create();
        DB::table('kanal')->insert([
            'user_id' => $user->id, 'youtube_channel_id' => 'UC-uji', 'judul' => 'Kanal uji', 'status' => Kanal::AKTIF,
        ]);

        $catatan = '';
        $log = Mockery::mock();
        $log->shouldReceive('info')->once()->andReturnUsing(function (string $teks) use (&$catatan): void {
            $catatan = $teks;
        });
        Log::partialMock()->shouldReceive('build')->once()->andReturn($log);

        $this->assertSame(0, Artisan::call('rawat'));

        foreach (['kanal:hapus-kedaluwarsa', 'kanal:kosongkan-judul', 'undangan:hapus-kedaluwarsa', 'statistik:hapus-kedaluwarsa', 'rekam:jalan'] as $langkah) {
            $this->assertStringContainsString("{$langkah}: ok", $catatan);
        }

        $this->assertStringContainsString('(modul laporan nonaktif, akun dilewati: 1)', $catatan);
        $this->assertStringContainsString('(modul rencana nonaktif, akun dilewati: 1)', $catatan);
    }

    public function test_pengingat_ide_dilewati_saat_episode_mati(): void
    {
        config(['laporan.pengiriman_aktif' => true]);
        $this->matikan('episode');
        $user = User::factory()->create();
        DB::table('ide')->insert([
            'user_id' => $user->id, 'judul' => 'Ide lama', 'status' => Ide::AKTIF,
            'disentuh_pada' => now()->subDays(Ide::HARI_LAMA + 1),
        ]);

        $this->assertSame(0, Artisan::call('pengingat:jalan'));

        $this->assertDatabaseMissing('notifikasi', ['user_id' => $user->id, 'jenis' => Notifikasi::IDE_LAMA]);
        $this->assertDatabaseHas('ide', ['user_id' => $user->id]);

        DB::table('modul')->where('kode', 'episode')->update(['aktif' => true]);
        $this->assertSame(0, Artisan::call('pengingat:jalan'));

        $this->assertDatabaseHas('notifikasi', ['user_id' => $user->id, 'jenis' => Notifikasi::IDE_LAMA]);
    }

    /** Model di folder modul masih menemukan policy-nya; tanpa itu milik orang lain tidak dijawab 404. */
    public function test_tiap_model_menemukan_policy(): void
    {
        $pasangan = [
            Ide::class => IdePolicy::class,
            KalenderItem::class => KalenderItemPolicy::class,
            Kanal::class => KanalPolicy::class,
            Notifikasi::class => NotifikasiPolicy::class,
            Percakapan::class => PercakapanPolicy::class,
            RencanaMingguan::class => RencanaMingguanPolicy::class,
        ];

        foreach ($pasangan as $model => $policy) {
            $this->assertInstanceOf($policy, Gate::getPolicyFor($model), $model);
        }
    }

    /** Untuk semua akun. */
    private function matikan(string ...$modul): void
    {
        DB::table('modul')->whereIn('kode', $modul)->update(['aktif' => false]);
    }
}
