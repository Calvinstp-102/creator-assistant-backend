<?php

namespace Tests\Feature;

use App\Ai\BukuBiaya;
use App\Ai\JawabanAi;
use App\Ai\PutaranAi;
use App\Ai\Uji\BatasUjiTercapai;
use App\Ai\Uji\KasusUji;
use App\Ai\Uji\PenyediaBerbatas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DataChat;
use Tests\TestCase;

class AgenUjiTest extends TestCase
{
    use DataChat, RefreshDatabase;

    private string $simpanan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->simpanan = sys_get_temp_dir().'/uji-agen-'.uniqid();
        File::makeDirectory($this->simpanan.'/app', recursive: true);
        $this->app->useStoragePath($this->simpanan);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->simpanan);

        parent::tearDown();
    }

    public function test_menjalankan_semua_kasus_dan_tidak_meninggalkan_data(): void
    {
        $this->assertCount(30, KasusUji::daftar());

        // Model tiruan tidak menjawab angka, jadi kelompok wajib tidak lulus semua.
        $this->assertSame(1, Artisan::call('agen:uji', ['--model' => 'claude-haiku-5-5']));

        $this->assertCount(30, $this->ai()->putaranDipanggil);
        foreach (['users', 'kanal', 'video', 'percakapan', 'pesan', 'pemakaian_ai', 'anggaran_ai'] as $tabel) {
            $this->assertDatabaseCount($tabel, 0);
        }
        $laporan = (string) File::get(File::files($this->simpanan.'/app')[0]->getPathname());
        $this->assertStringContainsString('Ringkasan claude-haiku-5-5', $laporan);
    }

    public function test_satu_jalan_menguji_kedua_model(): void
    {
        Artisan::call('agen:uji');
        $keluaran = Artisan::output();

        $this->assertStringContainsString('Ringkasan claude-haiku-5-5: lulus', $keluaran);
        $this->assertStringContainsString('Ringkasan claude-sonnet-5-6: lulus', $keluaran);
        $this->assertCount(60, $this->ai()->putaranDipanggil);
    }

    public function test_batas_biaya_berlaku_untuk_total_kedua_model(): void
    {
        $this->ai()->putar = fn () => new PutaranAi(new JawabanAi('Data masih kurang.', 'end_turn', 300_000, 0), [['type' => 'text', 'text' => 'x']]);

        Artisan::call('agen:uji');

        // Haiku 30 x 0,03 USD = 0,9; sisa untuk Sonnet (0,6 per panggilan) hanya dua panggilan.
        $this->assertCount(32, $this->ai()->putaranDipanggil);
        $this->assertStringContainsString('batas biaya uji', Artisan::output());
    }

    /**
     * Perkiraan boros: token masuk = seluruh byte permintaan, keluar = maks_token.
     *
     * @return array<string, array{int}> putaran alat per kasus
     */
    public static function muat(): array
    {
        return ['satu putaran alat' => [1], 'dua putaran alat' => [2], 'lima putaran alat' => [5]];
    }

    #[DataProvider('muat')]
    public function test_batas_tiga_puluh_sen_untuk_haiku(int $putaran): void
    {
        $this->ai()->putar = function (array $pesan) use ($putaran): PutaranAi {
            $terakhir = $this->ai()->putaranDipanggil[count($this->ai()->putaranDipanggil) - 1];
            $byte = strlen((string) json_encode($terakhir));
            $sudah = intdiv(count($pesan) - 1, 2);

            return $sudah < $putaran
                ? new PutaranAi(new JawabanAi('', 'tool_use', $byte, 2000), [['type' => 'text', 'text' => 'x']], [['id' => "a{$sudah}", 'nama' => 'daftar_video', 'input' => []]])
                : new PutaranAi(new JawabanAi('Data masih kurang.', 'end_turn', $byte, 2000), [['type' => 'text', 'text' => 'x']]);
        };

        Artisan::call('agen:uji', ['--model' => 'claude-haiku-5-5', '--batas' => '0.30']);
        $keluaran = Artisan::output();

        $this->assertMatchesRegularExpression('/lulus \d+ dari 30 kasus/', $keluaran);
        $this->assertStringNotContainsString('batas biaya uji', $keluaran);
    }

    public function test_batas_harus_angka_positif(): void
    {
        $this->assertSame(1, Artisan::call('agen:uji', ['--batas' => '0']));
        $this->assertSame(1, Artisan::call('agen:uji', ['--batas' => 'abc']));
        $this->assertCount(0, $this->ai()->putaranDipanggil);
    }

    public function test_berhenti_sebelum_melewati_batas_biaya(): void
    {
        $this->ai()->putar = fn () => new PutaranAi(new JawabanAi('Data masih kurang.', 'end_turn', 300_000, 0), [['type' => 'text', 'text' => 'x']]);

        $this->assertSame(1, Artisan::call('agen:uji', ['--model' => 'claude-sonnet-5-6']));
        $this->assertStringContainsString('batas biaya uji', Artisan::output());

        // Tiruan melaporkan 0,6 USD per panggilan: sesudah melewati 2 USD tidak ada panggilan lagi.
        $this->assertCount(4, $this->ai()->putaranDipanggil);
        $this->assertSame(0, DB::table('users')->count());
    }

    public function test_panggilan_yang_bisa_melewati_batas_tidak_dilakukan(): void
    {
        $meter = new PenyediaBerbatas($this->ai(), app(BukuBiaya::class), 1000);

        try {
            $meter->putaran('sistem', [['role' => 'user', 'content' => str_repeat('a', 20_000)]], []);
            $this->fail('Seharusnya ditolak.');
        } catch (BatasUjiTercapai) {
            $this->assertTrue($meter->habis);
        }

        $this->assertCount(0, $this->ai()->putaranDipanggil);
    }

    public function test_menolak_basis_data_bukan_uji(): void
    {
        $nama = DB::connection()->getDatabaseName();
        DB::connection()->setDatabaseName('creator_assistant');

        try {
            $this->assertSame(1, Artisan::call('agen:uji'));
            $this->assertStringContainsString('tidak berakhiran _test', Artisan::output());
        } finally {
            DB::connection()->setDatabaseName($nama);
        }

        $this->assertCount(0, $this->ai()->putaranDipanggil);
    }
}
