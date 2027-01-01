<?php

namespace Tests\Feature;

use App\Isolasi\PenggunaAktif;
use App\Models\Akun\User;
use App\Models\Dashboard\SusunanWidget;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class SusunanWidgetDbTest extends TestCase
{
    use RefreshDatabase;

    public function test_model_hanya_melihat_milik_pengguna_aktif(): void
    {
        [$a, $b] = [User::factory()->create(), User::factory()->create()];
        $aktif = app(PenggunaAktif::class);

        $uuid = $aktif->sebagai($a->id, fn () => SusunanWidget::create(['isi' => [['jenis' => 'x']]])->uuid);

        $this->assertDatabaseHas('susunan_widget', ['user_id' => $a->id, 'uuid' => $uuid]);
        $this->assertNull($aktif->sebagai($b->id, fn () => SusunanWidget::first()));
        $this->assertSame([['jenis' => 'x']], $aktif->sebagai($a->id, fn () => SusunanWidget::firstOrFail()->isi));
    }

    public function test_satu_susunan_per_pengguna(): void
    {
        $baris = ['user_id' => User::factory()->create()->id, 'isi' => '[]'];
        DB::table('susunan_widget')->insert($baris);

        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('susunan_widget')->insert($baris);
    }

    public function test_rollback_ditolak_bila_ada_isian_dan_bisa_dibalik_bila_kosong(): void
    {
        $migrasi = require database_path('migrations/2027_01_01_000026_create_susunan_widget_table.php');
        DB::table('susunan_widget')->insert(['user_id' => User::factory()->create()->id, 'isi' => '[]']);

        try {
            $migrasi->down();
            $this->fail('Rollback seharusnya ditolak.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Rollback ditolak', $e->getMessage());
        }

        DB::table('susunan_widget')->delete();
        $migrasi->down();
        $this->assertFalse(Schema::hasTable('susunan_widget'));
        $migrasi->up();
        $this->assertTrue(Schema::hasTable('susunan_widget'));
    }
}
