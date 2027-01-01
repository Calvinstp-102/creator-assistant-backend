<?php

namespace Tests\Feature;

use App\Models\Akun\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/** Tanpa transaksi uji: proses lain harus melihat datanya. */
class AnggaranBersamaanTest extends TestCase
{
    use DatabaseMigrations;

    public function test_dua_proses_tidak_menembus_batas_global(): void
    {
        // Dua pengguna: yang menyatukan mereka hanya baris global.
        [$a, $b] = [User::factory()->create(), User::factory()->create()];
        $mulai = (string) (microtime(true) + 3);
        $perintah = fn (User $u) => [PHP_BINARY, base_path('tests/proses/pesan-biaya.php'), (string) $u->id, $mulai];

        $p1 = Process::env(['DB_DATABASE' => 'creator_assistant_test', 'APP_ENV' => 'testing'])->timeout(60)->start($perintah($a));
        $p2 = Process::env(['DB_DATABASE' => 'creator_assistant_test', 'APP_ENV' => 'testing'])->timeout(60)->start($perintah($b));
        [$h1, $h2] = [$p1->wait(), $p2->wait()];

        $this->assertTrue($h1->successful(), $h1->errorOutput().$h1->output());
        $this->assertTrue($h2->successful(), $h2->errorOutput().$h2->output());
        $this->assertSame(10, (int) $h1->output() + (int) $h2->output());
        $this->assertSame(1000, (int) DB::table('anggaran_ai')->where('cakupan', 'global')->value('dipesan'));
        $this->assertSame(1000, (int) DB::table('pemakaian_ai')->sum('biaya_mikro_usd'));
    }

    public function test_dua_pesan_chat_bersamaan_tidak_menembus_kuota(): void
    {
        $user = User::factory()->create();
        $mulai = (string) (microtime(true) + 3);
        $mulaiProses = fn () => Process::env(['DB_DATABASE' => 'creator_assistant_test', 'APP_ENV' => 'testing'])->timeout(60)
            ->start([PHP_BINARY, base_path('tests/proses/pesan-biaya.php'), (string) $user->id, $mulai, 'chat']);

        [$p1, $p2] = [$mulaiProses(), $mulaiProses()];
        [$h1, $h2] = [$p1->wait(), $p2->wait()];

        $this->assertTrue($h1->successful(), $h1->errorOutput().$h1->output());
        $this->assertTrue($h2->successful(), $h2->errorOutput().$h2->output());
        $this->assertSame(5, (int) $h1->output() + (int) $h2->output());
        $this->assertSame(5, DB::table('pemakaian_ai')->count());
    }
}
