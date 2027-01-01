<?php

namespace Tests\Feature;

use App\Isolasi\PenggunaAktif;
use App\Models\Akun\User;
use App\Models\Umum\Menu;
use App\Models\Umum\Modul;
use App\Models\Umum\ModulPengguna;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ModulMenuDbTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRASI = 'migrations/2027_01_01_000027_create_modul_menu_tables.php';

    public function test_modul_bawaan(): void
    {
        $kode = Modul::pluck('kode', 'id');
        $modul = Modul::orderBy('urut')->get()->map(fn (Modul $m): array => [
            $m->kode, $m->nama, $m->wajib, $m->butuh_id === null ? null : $kode[$m->butuh_id], $m->bawaan, $m->aktif,
        ])->all();

        $this->assertSame([
            ['akun', 'Akun', true, null, true, true],
            ['kanal', 'Kanal', true, null, true, true],
            ['dashboard', 'Dashboard', false, null, true, true],
            ['laporan', 'Laporan', false, null, true, true],
            ['tanya', 'Tanya', false, null, true, true],
            ['rencana', 'Jadwal', false, null, true, true],
            ['episode', 'Episode', false, 'rencana', true, true],
        ], $modul);
    }

    public function test_menu_bawaan(): void
    {
        $this->assertSame([
            ['Beranda', 'dashboard', '/', 'hari', []],
            ['Kanal', null, null, 'kanal', [
                ['Angka', 'dashboard', '/angka'],
                ['Laporan mingguan', 'laporan', '/kanal?tab=laporan'],
                ['Sambungan', 'kanal', '/kanal?tab=sambungan'],
            ]],
            ['Episode', null, null, 'ide', [
                ['Daftar episode', 'episode', '/episode'],
                ['Ide tersimpan', 'episode', '/ide'],
            ]],
            ['Jadwal', null, null, 'jadwal', [
                ['Kalender', 'rencana', '/kalender'],
                ['Rencana minggu depan', 'rencana', '/rencana'],
            ]],
            ['Tanya', 'tanya', '/chat', 'tanya', []],
        ], $this->pohon());
    }

    public function test_migrasi_bisa_dibalik_dan_isinya_sama_sesudah_diulang(): void
    {
        $sebelum = $this->pohon();
        $migrasi = require database_path(self::MIGRASI);

        $migrasi->down();
        $this->assertFalse(Schema::hasTable('modul'));
        $this->assertFalse(Schema::hasColumn('users', 'pengelola'));
        $migrasi->up();

        $this->assertSame($sebelum, $this->pohon());
        $this->assertSame(7, Modul::count());
    }

    public function test_mengisi_ulang_tidak_menggandakan_atau_menimpa(): void
    {
        DB::table('modul')->where('kode', 'tanya')->update(['nama' => 'Obrolan']);
        $migrasi = require database_path(self::MIGRASI);

        (fn () => $this->isi())->call($migrasi);

        $this->assertSame(7, Modul::count());
        $this->assertSame(12, Menu::count());
        $this->assertSame('Obrolan', Modul::where('kode', 'tanya')->value('nama'));
    }

    /** @return array<string, array{string}> */
    public static function perubahan(): array
    {
        return [
            'sakelar akun' => ['sakelar'], 'pengelola' => ['pengelola'], 'modul baru' => ['modul'], 'menu diubah' => ['menu'],
            'isi menu beda, jumlah dan waktu sama' => ['isi'],
        ];
    }

    #[DataProvider('perubahan')]
    public function test_rollback_ditolak_bila_sudah_diubah(string $apa): void
    {
        $user = User::factory()->create();
        match ($apa) {
            'sakelar' => DB::table('modul_pengguna')->insert(['user_id' => $user->id, 'modul_id' => 1, 'aktif' => false]),
            'pengelola' => DB::table('users')->where('id', $user->id)->update(['pengelola' => true]),
            'modul' => DB::table('modul')->insert(['kode' => 'contoh', 'nama' => 'Contoh']),
            'isi' => DB::table('menu')->where('nama', 'Tanya')->update(['nama' => 'Obrolan']),
            default => DB::table('menu')->where('nama', 'Tanya')->update(['urut' => 9, 'updated_at' => now()->addMinute()]),
        };
        $migrasi = require database_path(self::MIGRASI);

        try {
            $migrasi->down();
            $this->fail('Rollback seharusnya ditolak.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Rollback ditolak', $e->getMessage());
        }

        $this->assertTrue(Schema::hasTable('modul_pengguna'));
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function barisDitolak(): array
    {
        $menu = ['nama' => 'x', 'modul_id' => 1, 'alamat' => '/x'];

        return [
            'kode kembar' => ['modul', ['kode' => 'akun', 'nama' => 'x']],
            'kode bukan nama folder' => ['modul', ['kode' => '../x', 'nama' => 'x']],
            'wajib tetapi mati' => ['modul', ['kode' => 'x', 'nama' => 'x', 'wajib' => true, 'aktif' => false]],
            'alamat luar' => ['menu', ['alamat' => 'https://contoh.test'] + $menu],
            'alamat tanpa skema' => ['menu', ['alamat' => '//contoh.test'] + $menu],
            'alamat garis miring terbalik' => ['menu', ['alamat' => '/\\contoh.test'] + $menu],
            'halaman tanpa modul' => ['menu', ['modul_id' => null] + $menu],
            'kepala kelompok sebagai sub menu' => ['menu', ['nama' => 'x', 'induk_id' => 2]],
        ];
    }

    /** @param  array<string, mixed>  $baris */
    #[DataProvider('barisDitolak')]
    public function test_baris_tidak_sah_ditolak(string $tabel, array $baris): void
    {
        $this->expectException(QueryException::class);
        DB::table($tabel)->insert($baris);
    }

    public function test_sakelar_hanya_milik_pengguna_aktif_dan_satu_per_modul(): void
    {
        [$a, $b] = [User::factory()->create(), User::factory()->create()];
        $aktif = app(PenggunaAktif::class);
        $modul = Modul::where('kode', 'tanya')->firstOrFail()->id;

        $aktif->sebagai($a->id, fn () => ModulPengguna::create(['modul_id' => $modul, 'aktif' => false]));

        $this->assertNull($aktif->sebagai($b->id, fn () => ModulPengguna::first()));
        $this->assertFalse($aktif->sebagai($a->id, fn () => ModulPengguna::firstOrFail()->aktif));

        $this->expectException(QueryException::class);
        DB::table('modul_pengguna')->insert(['user_id' => $a->id, 'modul_id' => $modul, 'aktif' => true]);
    }

    public function test_pengelola_bawaan_false_tidak_bisa_diisi_massal_dan_tersembunyi(): void
    {
        $user = User::factory()->create();

        $user->fill(['pengelola' => true])->save();
        $user->refresh();

        $this->assertFalse($user->pengelola);
        $this->assertArrayNotHasKey('pengelola', $user->toArray());
    }

    /**
     * Menu sebagai pohon, modul ditulis dengan kodenya.
     *
     * @return array<int, mixed>
     */
    private function pohon(): array
    {
        $kode = Modul::pluck('kode', 'id');
        $baris = fn (Menu $m): array => [$m->nama, $m->modul_id === null ? null : $kode[$m->modul_id], $m->alamat];

        return Menu::whereNull('induk_id')->orderBy('urut')->get()->map(fn (Menu $induk): array => [
            ...$baris($induk),
            $induk->ikon,
            Menu::where('induk_id', $induk->id)->orderBy('urut')->get()->map($baris)->all(),
        ])->values()->all();
    }
}
