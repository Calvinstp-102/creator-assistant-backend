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
        config(["modul.{$modul}" => false]);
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
        config(["modul.{$modul}" => false]);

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

    public function test_akun_dan_kanal_tidak_bisa_dimatikan(): void
    {
        config(['modul.akun' => false, 'modul.kanal' => false]);

        $this->assertTrue(Modul::aktif('akun'));
        $this->assertTrue(Modul::aktif('kanal'));
        $this->assertFalse(Modul::aktif('tidak-ada'));

        $this->actingAs(User::factory()->create());
        $this->getJson('/api/saya')->assertOk();
        $this->getJson('/api/kanal')->assertOk();
    }

    public function test_perintah_terjadwal_dilewati_dan_tercatat_perintah_hapus_tetap_jalan(): void
    {
        config([
            'modul.dashboard' => false, 'modul.laporan' => false, 'modul.tanya' => false,
            'modul.rencana' => false, 'modul.episode' => false, 'laporan.pengiriman_aktif' => true,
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

        $this->assertStringContainsString('laporan:kirim: ok (Modul laporan nonaktif, dilewati.)', $catatan);
        $this->assertStringContainsString('pengingat:jalan: ok (Modul rencana nonaktif, dilewati.)', $catatan);
    }

    public function test_pengingat_ide_dilewati_saat_episode_mati(): void
    {
        config(['modul.episode' => false, 'laporan.pengiriman_aktif' => true]);
        $user = User::factory()->create();
        DB::table('ide')->insert([
            'user_id' => $user->id, 'judul' => 'Ide lama', 'status' => Ide::AKTIF,
            'disentuh_pada' => now()->subDays(Ide::HARI_LAMA + 1),
        ]);

        $this->assertSame(0, Artisan::call('pengingat:jalan'));

        $this->assertDatabaseMissing('notifikasi', ['user_id' => $user->id, 'jenis' => Notifikasi::IDE_LAMA]);
        $this->assertDatabaseHas('ide', ['user_id' => $user->id]);

        config(['modul.episode' => true]);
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
}
