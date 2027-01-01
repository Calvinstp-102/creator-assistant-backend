<?php

namespace Tests\Feature;

use App\Mail\LaporanMingguanSurat;
use App\Mail\PengingatGabungan;
use App\Models\Akun\User;
use App\Models\Episode\Ide;
use App\Models\Kanal\Kanal;
use App\Models\Umum\Menu;
use App\Models\Umum\Modul;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\DataLaporan;
use Tests\TestCase;

class ModulMenuApiTest extends TestCase
{
    use DataLaporan, RefreshDatabase;

    private const ID = '00000000-0000-4000-8000-000000000000';

    public function test_bawaan_untuk_saya(): void
    {
        $data = $this->actingAs(User::factory()->create())->getJson('/api/modul')->assertOk()->json('data');

        $this->assertFalse($data['pengelola']);
        $this->assertSame(
            ['akun', 'kanal', 'dashboard', 'laporan', 'tanya', 'rencana', 'episode'],
            array_column($data['modul'], 'kode'),
        );
        $this->assertSame([
            'id' => $this->idModul('episode'), 'kode' => 'episode', 'nama' => 'Episode', 'wajib' => false,
            'butuh' => 'rencana', 'aktif_semua' => true, 'aktif_saya' => true, 'nyala' => true,
        ], $data['modul'][6]);
        $this->assertSame(['Beranda', 'Kanal', 'Episode', 'Jadwal', 'Tanya'], array_column($data['menu'], 'nama'));
        $this->assertSame(['Angka', 'Laporan mingguan', 'Sambungan'], array_column($data['menu'][1]['anak'], 'nama'));
        $this->assertSame([
            'id' => Menu::where('nama', 'Beranda')->value('uuid'), 'nama' => 'Beranda', 'alamat' => '/', 'ikon' => 'hari',
            'modul' => 'dashboard', 'anak' => [],
        ], $data['menu'][0]);
        $this->assertNull($data['menu'][1]['alamat']);
        $this->assertNull($data['menu'][1]['modul']);
    }

    public function test_mematikan_hanya_berlaku_untuk_akun_sendiri_dan_bisa_dinyalakan_lagi(): void
    {
        [$a, $b] = [User::factory()->create(), User::factory()->create()];
        DB::table('ide')->insert(['user_id' => $a->id, 'judul' => 'Ide A', 'status' => Ide::AKTIF, 'disentuh_pada' => now()]);
        $rencana = $this->idModul('rencana');

        $data = $this->actingAs($a)->putJson("/api/modul/{$rencana}", ['aktif' => false])->assertOk()->json('data');
        $this->actingAs($a)->putJson("/api/modul/{$rencana}", ['aktif' => false])->assertOk();

        $modul = array_column($data['modul'], null, 'kode');
        $this->assertSame([false, false], [$modul['rencana']['aktif_saya'], $modul['rencana']['nyala']]);
        // Episode butuh Jadwal: ikut mati, tetapi pilihannya sendiri tidak berubah.
        $this->assertSame([true, false], [$modul['episode']['aktif_saya'], $modul['episode']['nyala']]);
        $this->assertSame(['Beranda', 'Kanal', 'Tanya'], array_column($data['menu'], 'nama'));
        $this->assertSame(1, DB::table('modul_pengguna')->count());
        $this->getJson('/api/ide')->assertNotFound()->assertJsonPath('kode', 'modul_nonaktif');
        $this->getJson('/api/kalender')->assertNotFound()->assertJsonPath('kode', 'modul_nonaktif');

        $this->actingAs($b)->getJson('/api/ide')->assertOk();
        $this->getJson('/api/modul')->assertJsonPath('data.modul.5.nyala', true)->assertJsonCount(5, 'data.menu');

        $this->actingAs($a)->putJson("/api/modul/{$rencana}", ['aktif' => true])->assertOk()->assertJsonCount(5, 'data.menu');
        $this->getJson('/api/ide')->assertOk()->assertJsonPath('data.items.0.judul', 'Ide A');
    }

    public function test_modul_mati_untuk_semua_akun(): void
    {
        $this->actingAs($this->pengelola())
            ->patchJson('/api/kelola/modul/'.$this->idModul('tanya'), ['aktif' => false])->assertOk();

        $this->actingAs(User::factory()->create())->getJson('/api/percakapan')
            ->assertNotFound()->assertJsonPath('kode', 'modul_nonaktif');
        $this->getJson('/api/modul')->assertJsonPath('data.modul.4.aktif_semua', false)
            ->assertJsonPath('data.modul.4.aktif_saya', true)->assertJsonPath('data.modul.4.nyala', false)
            ->assertJsonCount(4, 'data.menu');
    }

    public function test_sakelar_menolak_modul_wajib_isian_salah_dan_id_tak_dikenal(): void
    {
        $this->actingAs(User::factory()->create());

        foreach (['akun', 'kanal'] as $kode) {
            $this->putJson('/api/modul/'.$this->idModul($kode), ['aktif' => false])->assertUnprocessable();
        }

        $this->putJson('/api/modul/'.$this->idModul('tanya'))->assertUnprocessable();
        $this->putJson('/api/modul/'.$this->idModul('tanya'), ['aktif' => 'mati'])->assertUnprocessable();
        $this->putJson('/api/modul/'.self::ID, ['aktif' => false])->assertNotFound();
        $this->putJson('/api/modul/1', ['aktif' => false])->assertNotFound();
        $this->assertSame(0, DB::table('modul_pengguna')->count());
    }

    public function test_email_laporan_hanya_berhenti_untuk_yang_mematikan(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-30 12:00:00', 'UTC'));
        config(['laporan.pengiriman_aktif' => true]);
        $this->palsukanRingkasan();
        Mail::fake();
        [$a, $b] = [$this->akun(), $this->akun()];
        $this->actingAs($a)->putJson('/api/modul/'.$this->idModul('laporan'), ['aktif' => false])->assertOk();

        $this->assertSame(0, Artisan::call('laporan:kirim'));

        Mail::assertSentCount(1);
        Mail::assertSent(LaporanMingguanSurat::class, fn (LaporanMingguanSurat $s): bool => $s->hasTo($b->email));
        $this->assertSame(0, DB::table('laporan_mingguan')->where('user_id', $a->id)->count());
    }

    public function test_galat_satu_akun_tidak_menghentikan_laporan_akun_lain(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-30 12:00:00', 'UTC'));
        config(['laporan.pengiriman_aktif' => true]);
        $this->palsukanRingkasan();
        Mail::fake();
        Exceptions::fake();
        [$a, $b] = [$this->akun(), $this->akun()];
        // Galat di luar pemrosesan kanal: saat daftar kanal akun pertama dibaca.
        Kanal::retrieved(function (Kanal $kanal) use ($a): void {
            // pluck daftar pemilik juga memicu retrieved, tanpa id.
            if (isset($kanal->getAttributes()['id']) && $kanal->user_id === $a->id) {
                throw new RuntimeException('rusak');
            }
        });

        $this->assertSame(1, Artisan::call('laporan:kirim'));

        Exceptions::assertReported(RuntimeException::class);
        Mail::assertSentCount(1);
        Mail::assertSent(LaporanMingguanSurat::class, fn (LaporanMingguanSurat $s): bool => $s->hasTo($b->email));
    }

    public function test_pengingat_memeriksa_modul_tiap_akun(): void
    {
        config(['laporan.pengiriman_aktif' => true, 'momen.daftar' => []]);
        Mail::fake();
        [$a, $b, $c] = [User::factory()->create(), User::factory()->create(), User::factory()->create()];

        foreach ([$a, $b, $c] as $user) {
            DB::table('ide')->insert([
                'user_id' => $user->id, 'judul' => 'Ide lama', 'status' => Ide::AKTIF,
                'disentuh_pada' => now()->subDays(Ide::HARI_LAMA + 1),
            ]);
        }

        $this->actingAs($a)->putJson('/api/modul/'.$this->idModul('episode'), ['aktif' => false])->assertOk();
        $this->actingAs($b)->putJson('/api/modul/'.$this->idModul('rencana'), ['aktif' => false])->assertOk();

        $this->assertSame(0, Artisan::call('pengingat:jalan'));

        $this->assertSame([$c->id], DB::table('notifikasi')->pluck('user_id')->all());
        Mail::assertSentCount(1);
        Mail::assertSent(PengingatGabungan::class, fn (PengingatGabungan $s): bool => $s->hasTo($c->email));
    }

    /** Daftarnya dari router, supaya rute /kelola baru ikut diperiksa. */
    public function test_bukan_pengelola_ditolak_di_semua_rute_kelola(): void
    {
        $rute = [];

        foreach (Route::getRoutes()->getRoutes() as $r) {
            if (str_starts_with($r->uri(), 'api/kelola/')) {
                $rute[] = [$r->methods()[0], '/'.str_replace('{id}', self::ID, $r->uri())];
            }
        }

        $this->assertCount(9, $rute);

        foreach ($rute as [$metode, $url]) {
            $this->json($metode, $url)->assertUnauthorized();
        }

        $this->actingAs(User::factory()->create());

        foreach ($rute as [$metode, $url]) {
            $this->json($metode, $url, ['kode' => 'x', 'nama' => 'x', 'aktif' => false])
                ->assertForbidden()->assertJsonPath('kode', 'ditolak');
        }

        $this->assertSame([7, 12], [Modul::count(), Menu::count()]);
    }

    public function test_pengelola_tidak_bisa_diisi_lewat_api(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->putJson('/api/modul/'.$this->idModul('tanya'), ['aktif' => false, 'pengelola' => true])->assertOk();
        $this->putJson('/api/pengaturan', ['pengelola' => true]);

        $this->assertFalse($user->fresh()?->pengelola);
        $this->getJson('/api/saya')->assertJsonMissingPath('data.pengelola');
    }

    public function test_pengelola_menambah_mengubah_dan_menghapus_modul(): void
    {
        $this->actingAs($this->pengelola());
        $this->getJson('/api/modul')->assertJsonPath('data.pengelola', true);

        $this->postJson('/api/kelola/modul', ['kode' => 'contoh', 'nama' => 'Contoh'])
            ->assertCreated()->assertJsonCount(8, 'data.modul')
            ->assertJsonPath('data.modul.7.kode', 'contoh')->assertJsonPath('data.modul.7.bawaan', false)
            ->assertJsonPath('data.modul.7.urut', 8)->assertJsonPath('data.modul.6.butuh', 'rencana');

        foreach (['contoh', 'akun', 'Besar', '../x', '1x', "a\nb"] as $kode) {
            $this->postJson('/api/kelola/modul', ['kode' => $kode, 'nama' => 'x'])->assertUnprocessable();
        }

        $id = $this->idModul('contoh');
        $this->patchJson("/api/kelola/modul/{$id}", ['nama' => 'Baru', 'urut' => 0])->assertOk()
            ->assertJsonPath('data.modul.0.nama', 'Baru')->assertJsonPath('data.modul.0.aktif', true);
        $this->patchJson("/api/kelola/modul/{$id}", ['urut' => 40000])->assertUnprocessable();
        $this->patchJson("/api/kelola/modul/{$id}", ['nama' => "a\u{2028}b"])->assertUnprocessable();
        $this->patchJson('/api/kelola/modul/'.$this->idModul('akun'), ['aktif' => false])->assertUnprocessable();
        $this->patchJson('/api/kelola/modul/'.self::ID, ['nama' => 'x'])->assertNotFound();
        $this->deleteJson('/api/kelola/modul/'.$this->idModul('tanya'))->assertUnprocessable();

        // Halaman modul baru muncul di menu tanpa ubah berkas pusat.
        $this->postJson('/api/kelola/menu', ['nama' => 'Halaman contoh', 'modul' => 'contoh', 'alamat' => '/contoh'])
            ->assertCreated();
        $this->getJson('/api/modul')->assertJsonPath('data.menu.5.nama', 'Halaman contoh');
        $this->putJson("/api/modul/{$id}", ['aktif' => false])->assertOk();

        $this->deleteJson("/api/kelola/modul/{$id}")->assertOk()->assertJsonCount(7, 'data.modul');

        $this->assertSame(12, Menu::count());
        $this->tanpaYatim();
    }

    public function test_pengelola_menambah_mengubah_mengurutkan_dan_menghapus_menu(): void
    {
        $this->actingAs($this->pengelola());

        $this->postJson('/api/kelola/menu', ['nama' => 'Lain', 'ikon' => 'atur'])->assertCreated()
            ->assertJsonPath('data.menu.5.nama', 'Lain')->assertJsonPath('data.menu.5.urut', 6);
        $lain = $this->idMenu('Lain');
        // Kepala kelompok kosong tidak tampil bagi pengguna.
        $this->getJson('/api/modul')->assertJsonCount(5, 'data.menu');

        $this->postJson('/api/kelola/menu', ['nama' => 'Satu', 'induk_id' => $lain, 'modul' => 'tanya', 'alamat' => '/satu?tab=a'])
            ->assertCreated()->assertJsonPath('data.menu.5.anak.0.alamat', '/satu?tab=a');
        $this->patchJson('/api/kelola/menu/'.$this->idMenu('Sambungan'), ['induk_id' => $lain])
            ->assertOk()->assertJsonPath('data.menu.5.anak.1.nama', 'Sambungan')->assertJsonPath('data.menu.5.anak.1.urut', 2);

        $this->putJson('/api/kelola/menu/urutan', ['induk_id' => $lain, 'urutan' => [$this->idMenu('Sambungan'), $this->idMenu('Satu')]])
            ->assertOk()->assertJsonPath('data.menu.5.anak.0.nama', 'Sambungan');
        $atas = Menu::whereNull('induk_id')->orderByDesc('urut')->pluck('uuid')->all();
        $this->putJson('/api/kelola/menu/urutan', ['induk_id' => null, 'urutan' => $atas])
            ->assertOk()->assertJsonPath('data.menu.0.nama', 'Lain');

        foreach ([array_slice($atas, 1), [...array_slice($atas, 1), $this->idMenu('Satu')], [...$atas, $atas[0]]] as $salah) {
            $this->putJson('/api/kelola/menu/urutan', ['induk_id' => null, 'urutan' => $salah])->assertUnprocessable();
        }

        $this->patchJson('/api/kelola/menu/'.$this->idMenu('Satu'), ['nama' => 'Dua', 'aktif' => false])->assertOk();
        $this->getJson('/api/modul')->assertJsonPath('data.menu.0.anak.0.nama', 'Sambungan')->assertJsonCount(1, 'data.menu.0.anak');

        $this->deleteJson("/api/kelola/menu/{$lain}")->assertOk()->assertJsonCount(5, 'data.menu');

        $this->assertSame(11, Menu::count());
        $this->tanpaYatim();
        $this->deleteJson("/api/kelola/menu/{$lain}")->assertNotFound();
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function menuDitolak(): array
    {
        $halaman = ['nama' => 'x', 'modul' => 'tanya', 'alamat' => '/x'];

        return [
            'tanpa nama' => [['nama' => '']],
            'alamat luar' => [['alamat' => 'https://contoh.test'] + $halaman],
            'dua garis miring' => [['alamat' => '//contoh.test'] + $halaman],
            'garis miring terbalik di awal' => [['alamat' => '/\\contoh.test'] + $halaman],
            'garis miring terbalik di tengah' => [['alamat' => '/a\\b'] + $halaman],
            'tab sesudah garis miring' => [['alamat' => "/\t/contoh.test"] + $halaman],
            'baris baru' => [['alamat' => "/a\nb"] + $halaman],
            'bukan jalur' => [['alamat' => 'x'] + $halaman],
            'halaman tanpa modul' => [['modul' => null] + $halaman],
            'modul tanpa alamat' => [['alamat' => null] + $halaman],
            'modul tak dikenal' => [['modul' => 'hantu'] + $halaman],
            'ikon tak dikenal' => [['ikon' => 'roket'] + $halaman],
            'induk bukan uuid' => [['induk_id' => 1] + $halaman],
            'induk tak dikenal' => [['induk_id' => self::ID] + $halaman],
        ];
    }

    /** @param  array<string, mixed>  $isi */
    #[DataProvider('menuDitolak')]
    public function test_menu_tidak_sah_ditolak(array $isi): void
    {
        $this->actingAs($this->pengelola())->postJson('/api/kelola/menu', $isi)
            ->assertUnprocessable()->assertJsonPath('kode', 'validasi_gagal');

        $this->assertSame(12, Menu::count());
    }

    public function test_menu_tetap_dua_tingkat(): void
    {
        $this->actingAs($this->pengelola());
        [$kanal, $angka, $tanya] = [$this->idMenu('Kanal'), $this->idMenu('Angka'), $this->idMenu('Tanya')];
        $halaman = ['nama' => 'x', 'modul' => 'tanya', 'alamat' => '/x'];

        // Sub menu dan menu berhalaman tidak bisa jadi induk; sub menu wajib berhalaman.
        $this->postJson('/api/kelola/menu', ['induk_id' => $angka] + $halaman)->assertUnprocessable();
        $this->postJson('/api/kelola/menu', ['induk_id' => $tanya] + $halaman)->assertUnprocessable();
        $this->postJson('/api/kelola/menu', ['nama' => 'x', 'induk_id' => $kanal])->assertUnprocessable();
        // Kepala yang punya sub menu tidak bisa dipindah ke bawah atau diberi halaman.
        $this->patchJson("/api/kelola/menu/{$kanal}", ['induk_id' => $this->idMenu('Episode')])->assertUnprocessable();
        $this->patchJson("/api/kelola/menu/{$kanal}", ['modul' => 'tanya', 'alamat' => '/x'])->assertUnprocessable();
        $this->patchJson("/api/kelola/menu/{$kanal}", ['induk_id' => $kanal])->assertUnprocessable();
        $this->patchJson("/api/kelola/menu/{$angka}", ['alamat' => null])->assertUnprocessable();

        $this->assertSame(12, Menu::count());
        $this->assertNull(Menu::where('uuid', $kanal)->value('induk_id'));
    }

    public function test_perintah_pengelola_menandai_mencabut_dan_menyamarkan_email(): void
    {
        $user = User::factory()->create(['email' => 'rahasia@contoh.test']);

        $this->assertSame(0, Artisan::call('pengelola:atur'));
        $this->assertStringContainsString('Jumlah akun: 1, pengelola: 0.', Artisan::output());

        $this->assertSame(0, Artisan::call('pengelola:atur', ['email' => 'Rahasia@Contoh.test']));
        $keluaran = Artisan::output();
        $this->assertStringContainsString('r***@c*** sekarang pengelola.', $keluaran);
        $this->assertStringNotContainsString('rahasia', $keluaran);
        $this->assertTrue($user->fresh()?->pengelola);

        $this->assertSame(0, Artisan::call('pengelola:atur', ['email' => $user->email, '--cabut' => true]));
        $this->assertFalse($user->refresh()->pengelola);

        $this->assertSame(1, Artisan::call('pengelola:atur', ['email' => 'lain@contoh.test']));
    }

    private function pengelola(): User
    {
        $user = User::factory()->create();
        DB::table('users')->where('id', $user->id)->update(['pengelola' => true]);

        return $user->refresh();
    }

    private function idModul(string $kode): string
    {
        return (string) Modul::where('kode', $kode)->value('uuid');
    }

    private function idMenu(string $nama): string
    {
        return (string) Menu::where('nama', $nama)->value('uuid');
    }

    private function tanpaYatim(): void
    {
        $this->assertSame(0, Menu::whereNotNull('induk_id')->whereNotIn('induk_id', DB::table('menu')->select('id'))->count());
        $this->assertSame(0, Menu::whereNotNull('modul_id')->whereNotIn('modul_id', DB::table('modul')->select('id'))->count());
        $this->assertSame(0, DB::table('modul_pengguna')->whereNotIn('modul_id', DB::table('modul')->select('id'))->count());
    }
}
