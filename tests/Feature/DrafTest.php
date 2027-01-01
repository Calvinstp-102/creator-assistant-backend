<?php

namespace Tests\Feature;

use App\Ai\BukuBiaya;
use App\Ai\GalatAi;
use App\Ai\JawabanAi;
use App\Ai\KuotaHabis;
use App\Ai\PenyediaAnthropic;
use App\Ai\PenyediaTiruan;
use App\Ai\PutaranAi;
use App\Ai\Uji\KasusDraf;
use App\Http\Controllers\Episode\Helper\PemeriksaDraf;
use App\Models\Akun\User;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\DataLaporan;
use Tests\TestCase;

class DrafTest extends TestCase
{
    use DataLaporan, RefreshDatabase;

    private const CATATAN = 'Membahas sambal matah tanpa terasi dan minyak kelapa panas.';

    private const RAHASIA = 'KALIMAT-RAHASIA-TRANSKRIP';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-31 03:00:00');
    }

    private function user(): User
    {
        return User::factory()->create()->refresh();
    }

    private function episode(User $user, string $judul = 'Sambal Matah'): int
    {
        return DB::table('kalender_item')->insertGetId(['user_id' => $user->id, 'judul' => $judul, 'status' => 'ide']);
    }

    /** @return array<string, mixed> */
    private static function kerangka(string $pembuka = 'Halo semuanya.'): array
    {
        return [
            'pembuka' => $pembuka,
            'bagian' => [['judul' => 'Bahan', 'poin' => ['Bawang merah', 'Serai']]],
            'penutup' => 'Sampai jumpa.',
            'daftar' => ['Kenapa minyaknya harus panas?'],
        ];
    }

    /** @return array<string, mixed> */
    private static function paket(string $deskripsi = "Cara membuat sambal matah.\n\n#sambal #dapur"): array
    {
        return [
            'judul' => ['Sambal Matah Rumahan', 'Sambal Tanpa Terasi', 'Rahasia Sambal Segar'],
            'deskripsi' => $deskripsi,
            'catatan_episode' => 'Obrolan soal sambal.',
            'caption' => ['instagram' => '#sambal segar', 'tiktok' => 'Sambal!', 'threads' => 'Sambal.', 'x' => 'Sambal.', 'whatsapp' => 'Sambal.'],
        ];
    }

    /** @param  array<string, mixed>|string  $isi */
    private function jawab(array|string $isi, string $stop = 'end_turn'): void
    {
        $teks = is_string($isi) ? $isi : (string) json_encode($isi);
        $this->ai()->jawab = fn () => new JawabanAi($teks, $stop, 300, 40);
    }

    /** @return array<string, mixed> */
    private function isianKerangka(): array
    {
        return ['ada_tamu' => true, 'topik' => 'Sambal matah yang tidak langu', 'tamu' => 'Bu Sari'];
    }

    public function test_tanpa_sesi_ditolak(): void
    {
        $this->getJson('/api/kalender/01a00000-0000-7000-8000-000000000000/draf')->assertStatus(401);
        $this->postJson('/api/kalender/01a00000-0000-7000-8000-000000000000/draf/paket')->assertStatus(401);
        $this->putJson('/api/kalender/01a00000-0000-7000-8000-000000000000/draf/paket')->assertStatus(401);
    }

    public function test_keadaan_awal(): void
    {
        $user = $this->user();
        $id = $this->episode($user);

        $this->actingAs($user)->getJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf")->assertOk()
            ->assertJsonPath('data.kerangka', null)
            ->assertJsonPath('data.paket', null)
            ->assertJsonPath('data.tersedia', true)
            ->assertJsonPath('data.batas.x', 280)
            ->assertJsonPath('data.batas.judul', 100)
            ->assertJsonPath('data.kuota.harian', ['terpakai' => 0, 'batas' => 30])
            ->assertJsonPath('meta.kecukupan', 'kosong');

        $this->getJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf/paket")->assertStatus(405);
        $this->postJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf/lain")->assertStatus(404);
    }

    public function test_membuat_kerangka_dan_paket(): void
    {
        $user = $this->user();
        $id = $this->episode($user);
        $this->actingAs($user);
        $this->jawab(self::kerangka());

        $this->postJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf/kerangka", $this->isianKerangka())->assertStatus(201)
            ->assertJsonPath('data.kerangka.bahan', ['ada_tamu' => true, 'topik' => 'Sambal matah yang tidak langu', 'tamu' => 'Bu Sari'])
            ->assertJsonPath('data.kerangka.isi', self::kerangka())
            ->assertJsonPath('data.kerangka.angka_dicek', [])
            ->assertJsonPath('data.paket', null)
            ->assertJsonPath('data.kuota.harian.terpakai', 1);

        $this->jawab(self::paket());
        $this->postJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf/paket", ['catatan' => self::CATATAN])->assertStatus(201)
            ->assertJsonPath('data.paket.bahan', ['catatan' => self::CATATAN, 'ada_transkrip' => false])
            ->assertJsonPath('data.paket.isi', self::paket())
            ->assertJsonPath('data.kerangka.isi.pembuka', 'Halo semuanya.')
            ->assertJsonPath('data.kuota.bulanan.terpakai', 2)
            ->assertJsonPath('meta.kecukupan', 'cukup');

        $panggilan = $this->ai()->panggilan[1];
        $this->assertSame([8000, 150], [$panggilan['maks_token'], $panggilan['batas_waktu']]);
        $this->assertStringContainsString('x 280', $panggilan['sistem']);
        $this->assertSame(
            ['jenis' => 'paket', 'judul_episode' => 'Sambal Matah', 'catatan' => self::CATATAN, 'transkrip' => null],
            json_decode($panggilan['isi'], true),
        );
        $this->assertDatabaseHas('pemakaian_ai', ['user_id' => $user->id, 'tujuan' => 'draf', 'status' => 'selesai']);
        $this->assertDatabaseCount('draf_episode', 2);

        // Buat ulang menimpa, bukan menambah.
        $this->jawab(self::kerangka('Pembuka baru.'));
        $this->postJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf/kerangka", ['ada_tamu' => false, 'topik' => 'Sambal matah lagi', 'tamu' => 'diabaikan'])
            ->assertStatus(201)
            ->assertJsonPath('data.kerangka.isi.pembuka', 'Pembuka baru.')
            ->assertJsonPath('data.kerangka.bahan.tamu', null);
        $this->assertDatabaseCount('draf_episode', 2);
    }

    public function test_milik_orang_lain_tidak_ditemukan(): void
    {
        $pemilik = $this->user();
        $id = $this->episode($pemilik);
        $this->jawab(self::kerangka());
        $this->actingAs($pemilik)->postJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf/kerangka", $this->isianKerangka())->assertStatus(201);

        $this->actingAs($this->user());
        $this->getJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf")->assertStatus(404);
        $this->postJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf/kerangka", $this->isianKerangka())->assertStatus(404);
        $this->putJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf/kerangka", ['isi' => self::kerangka('Dibajak.')])->assertStatus(404);

        $this->assertCount(1, $this->ai()->panggilan);
        $this->actingAs($pemilik)->getJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf")->assertJsonPath('data.kerangka.isi.pembuka', 'Halo semuanya.');
    }

    /** @return array<string, array{string, array<string, mixed>, string}> */
    public static function isianSalah(): array
    {
        return [
            'tanpa pilihan tamu' => ['kerangka', ['topik' => 'Sambal matah rumahan'], 'validasi_gagal'],
            'topik pendek' => ['kerangka', ['ada_tamu' => false, 'topik' => 'sambal'], 'validasi_gagal'],
            'topik panjang' => ['kerangka', ['ada_tamu' => false, 'topik' => str_repeat('a', 1001)], 'validasi_gagal'],
            'tamu panjang' => ['kerangka', ['ada_tamu' => true, 'topik' => 'Sambal matah rumahan', 'tamu' => str_repeat('a', 301)], 'validasi_gagal'],
            'topik ber-NUL' => ['kerangka', ['ada_tamu' => false, 'topik' => "Sambal matah\0rumahan"], 'validasi_gagal'],
            'tanpa bahan' => ['paket', [], 'bahan_kurang'],
            'catatan pendek' => ['paket', ['catatan' => str_repeat('a', 29), 'transkrip' => '   '], 'bahan_kurang'],
            'catatan panjang' => ['paket', ['catatan' => str_repeat('a', 4001)], 'validasi_gagal'],
            'transkrip lewat byte' => ['paket', ['transkrip' => str_repeat('é', 45001)], 'validasi_gagal'],
            'transkrip bukan teks' => ['paket', ['transkrip' => ['a']], 'validasi_gagal'],
        ];
    }

    /** @param  array<string, mixed>  $isian */
    #[DataProvider('isianSalah')]
    public function test_isian_salah_tanpa_memanggil(string $jenis, array $isian, string $kode): void
    {
        $user = $this->user();
        $id = $this->episode($user);

        $this->actingAs($user)->postJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf/{$jenis}", $isian)->assertStatus(422)->assertJsonPath('kode', $kode);

        $this->assertCount(0, $this->ai()->panggilan);
        $this->assertDatabaseCount('pemakaian_ai', 0);
    }

    public function test_transkrip_tidak_disimpan(): void
    {
        $user = $this->user();
        $id = $this->episode($user);
        $this->jawab(self::paket());

        // Tepat di batas byte.
        $transkrip = str_pad(self::RAHASIA.' ', 90000, 'a');
        $this->actingAs($user)->postJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf/paket", ['transkrip' => $transkrip])->assertStatus(201)
            ->assertJsonPath('data.paket.bahan', ['catatan' => null, 'ada_transkrip' => true]);

        $this->assertStringContainsString(self::RAHASIA, $this->ai()->panggilan[0]['isi']);

        foreach (['draf_episode', 'pemakaian_ai', 'anggaran_ai', 'kalender_item'] as $tabel) {
            $this->assertStringNotContainsString(self::RAHASIA, (string) json_encode(DB::table($tabel)->get()));
        }
    }

    public function test_transkrip_tidak_masuk_log_saat_gagal(): void
    {
        $berkas = sys_get_temp_dir().'/log-draf-'.uniqid().'.log';
        config(['logging.default' => 'single', 'logging.channels.single.path' => $berkas]);
        Log::forgetChannel('single');
        $user = $this->user();
        $id = $this->episode($user);
        $this->actingAs($user);
        $kirim = fn () => $this->postJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf/paket", ['transkrip' => self::RAHASIA]);

        try {
            // Galat HTTP penyedia yang memantulkan isi permintaan. Penyedia asli dipanggil lewat tiruan:
            // controller disimpan di rute, jadi mengganti ikatan antar permintaan tidak berpengaruh.
            config(['ai.kunci' => 'kunci-uji', 'ai.alamat' => 'http://127.0.0.1:1']);
            $pantulan = (string) json_encode(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => self::RAHASIA]]);
            $asli = new PenyediaAnthropic(new GuzzleClient([
                'handler' => HandlerStack::create(new MockHandler([new Response(400, ['content-type' => 'application/json'], $pantulan)])),
            ]));
            $this->ai()->jawab = fn (string $isi) => $asli->hasilkan('sistem', $isi);
            $jawaban = $kirim()->assertStatus(503)->assertJsonPath('kode', 'ai_tidak_tersedia');
            $this->assertStringNotContainsString(self::RAHASIA, (string) $jawaban->getContent());

            // Galat tak terduga yang pesannya memuat bahan.
            $this->ai()->jawab = fn (string $isi) => throw new RuntimeException($isi);
            $kirim()->assertStatus(503);

            // Jawaban yang ditolak pemeriksa.
            $this->jawab(self::RAHASIA);
            $kirim()->assertStatus(503)->assertJsonPath('kode', 'draf_gagal');

            $log = (string) File::get($berkas);
            $this->assertStringContainsString('status 400', $log);
            $this->assertStringNotContainsString('RAHASIA', $log);
            $this->assertDatabaseCount('draf_episode', 0);
        } finally {
            Log::forgetChannel('single');
            File::delete($berkas);
        }
    }

    public function test_kuota_bersama_dengan_chat(): void
    {
        config(['ai.chat.kuota_harian' => 2]);
        $user = $this->user();
        $id = $this->episode($user);
        $buku = app(BukuBiaya::class);
        $buku->pesan($user->id, 1, BukuBiaya::CHAT);
        $this->jawab(self::kerangka());
        $this->actingAs($user);

        $this->postJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf/kerangka", $this->isianKerangka())->assertStatus(201)
            ->assertJsonPath('data.tersedia', false);
        $this->postJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf/kerangka", $this->isianKerangka())->assertStatus(429)->assertJsonPath('kode', 'kuota_habis');
        $this->assertCount(1, $this->ai()->panggilan);
        $this->getJson('/api/kuota')->assertJsonPath('data.harian.terpakai', 2);

        // Pengguna lain tidak terpengaruh.
        $lain = $this->user();
        $idLain = $this->episode($lain);
        $this->actingAs($lain)->postJson("/api/kalender/{$this->uuid('kalender_item', $idLain)}/draf/kerangka", $this->isianKerangka())->assertStatus(201);

        // Draf juga memakan jatah chat.
        $this->expectException(KuotaHabis::class);
        $buku->pesan($user->id, 1, BukuBiaya::CHAT);
    }

    public function test_batas_biaya_tanpa_memanggil(): void
    {
        // Keluaran 8000 token Haiku = 4000 mikro USD.
        config(['ai.batas_pengguna' => 3900]);
        $user = $this->user();
        $id = $this->episode($user);

        $this->actingAs($user)->postJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf/kerangka", $this->isianKerangka())
            ->assertStatus(503)->assertJsonPath('kode', 'batas_biaya');

        $this->assertCount(0, $this->ai()->panggilan);
        $this->getJson('/api/kuota')->assertJsonPath('data.harian.terpakai', 0);
    }

    public function test_model_belum_siap_atau_galat(): void
    {
        $user = $this->user();
        $id = $this->episode($user);
        $this->actingAs($user);
        $kirim = fn () => $this->postJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf/kerangka", $this->isianKerangka());

        $this->ai()->siap = false;
        $kirim()->assertStatus(503)->assertJsonPath('kode', 'ai_tidak_tersedia');
        $this->getJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf")->assertJsonPath('data.tersedia', false);
        $this->assertDatabaseCount('pemakaian_ai', 0);

        $this->ai()->siap = true;
        $this->ai()->jawab = fn () => throw new GalatAi(false, 'sambungan', true);
        $kirim()->assertStatus(503)->assertJsonPath('kode', 'ai_tidak_tersedia');
        // Pasti tak terkirim: kuota tidak terpakai.
        $this->getJson('/api/kuota')->assertJsonPath('data.harian.terpakai', 0);
        $this->assertDatabaseMissing('pemakaian_ai', ['status' => 'dipesan']);
    }

    /** @return array<string, array{string, string}> */
    public static function jawabanRusak(): array
    {
        $ubah = fn (array $u) => (string) json_encode(array_replace(self::paket(), $u));

        return [
            'bukan JSON' => ['Berikut drafnya.', 'end_turn'],
            'terpotong' => [(string) json_encode(self::paket()), 'max_tokens'],
            'bentuk kerangka' => [(string) json_encode(self::kerangka()), 'end_turn'],
            'tanpa judul' => [$ubah(['judul' => []]), 'end_turn'],
            'judul bukan daftar' => [$ubah(['judul' => ['a' => 'b']]), 'end_turn'],
            'caption kurang' => [$ubah(['caption' => ['instagram' => 'a']]), 'end_turn'],
            'teks kosong' => [$ubah(['deskripsi' => '  ']), 'end_turn'],
            'tautan' => [$ubah(['deskripsi' => "Baris\nbuka jahat.example"]), 'end_turn'],
            'hanya markup' => [$ubah(['deskripsi' => '**<b></b>**']), 'end_turn'],
            'tautan markdown' => [$ubah(['deskripsi' => '[klik](https://jahat.example/x)']), 'end_turn'],
            'domain berjalur' => [$ubah(['deskripsi' => 'Buka jahat.zz/diskon']), 'end_turn'],
            'domain tak ada di bahan' => [$ubah(['deskripsi' => 'Beli di Tokopedia.com']), 'end_turn'],
            'karakter kendali' => [$ubah(['deskripsi' => "abc\u{0007}def"]), 'end_turn'],
            'pembalik arah' => [$ubah(['deskripsi' => "abc\u{202E}"]), 'end_turn'],
        ];
    }

    #[DataProvider('jawabanRusak')]
    public function test_jawaban_rusak_tidak_menimpa_draf_lama(string $teks, string $stop): void
    {
        $user = $this->user();
        $id = $this->episode($user);
        $this->actingAs($user);
        $this->jawab(self::paket('Draf lama.'));
        $this->postJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf/paket", ['catatan' => self::CATATAN])->assertStatus(201);

        $this->jawab($teks, $stop);
        $this->postJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf/paket", ['catatan' => self::CATATAN])->assertStatus(503)->assertJsonPath('kode', 'draf_gagal');

        $this->getJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf")->assertJsonPath('data.paket.isi.deskripsi', 'Draf lama.')
            ->assertJsonPath('data.kuota.harian.terpakai', 2);
    }

    public function test_lewat_batas_huruf_tidak_ditolak_dan_pagar_kode_diterima(): void
    {
        $isi = self::paket(str_repeat('a', 5001));
        $teks = "```json\n".json_encode($isi)."\n```";

        $this->assertSame($isi, (new PemeriksaDraf)->periksa('paket', $teks));
    }

    /** @return array<string, array{string, string}> teks model, lalu teks yang tersimpan */
    public static function teksWajar(): array
    {
        $sama = fn (string $t) => [$t, $t];

        return [
            'gelar' => $sama('Bersama Sari, S.Pd. dan Budi, M.Kom, juga A.Md.'),
            'merek di bahan' => $sama('Beli di Tokopedia.com ya.'),
            'alamat di bahan' => $sama('Resep di https://www.dapur.id/sambal.'),
            'nama teknologi' => $sama('Belajar Node.js bareng.'),
            'spasi hilang' => $sama('Bawang diiris.Lalu disiram.'),
            'hati' => $sama('Masak pakai <3'),
            'kurang dari' => $sama('Selesai < 30 menit, > 2 porsi.'),
            'tebal' => ['**Bahan** dan __alat__', 'Bahan dan alat'],
            'tab' => ["Bawang\tserai", 'Bawang serai'],
            'judul markdown' => ["## Bahan\n#sambal", "Bahan\n#sambal"],
            'html' => ['<b>Pedas</b><br>segar', "Pedas\nsegar"],
            'kode' => ['Tulis `pedas`', 'Tulis pedas'],
            'tautan markdown di bahan' => ['[Resep](dapur.id/sambal)', 'Resep dapur.id/sambal'],
        ];
    }

    #[DataProvider('teksWajar')]
    public function test_teks_wajar_diterima_dan_markup_dibersihkan(string $teks, string $hasil): void
    {
        $bahan = ['Belanja di tokopedia.com, resep lengkap di dapur.id/sambal'];
        $isi = (new PemeriksaDraf)->periksa('paket', (string) json_encode(self::paket($teks)), $bahan);

        $this->assertSame($hasil, $isi['deskripsi'] ?? null);
    }

    public function test_jumlah_berlebih_dipotong(): void
    {
        $banyak = fn (int $n) => array_map(fn (int $i) => "butir {$i}", range(1, $n));
        $paket = ['judul' => $banyak(4)] + self::paket();
        $kerangka = ['bagian' => array_fill(0, 9, ['judul' => 'Bahan', 'poin' => $banyak(9)]), 'daftar' => $banyak(21)] + self::kerangka();

        $hasil = (new PemeriksaDraf)->periksa('paket', (string) json_encode($paket));
        $this->assertSame($banyak(3), $hasil['judul'] ?? null);

        $hasil = (new PemeriksaDraf)->periksa('kerangka', (string) json_encode($kerangka));
        $this->assertNotNull($hasil);
        $this->assertCount(8, $hasil['bagian']);
        $this->assertSame($banyak(8), $hasil['bagian'][0]['poin']);
        $this->assertSame($banyak(20), $hasil['daftar']);
    }

    public function test_ubahan_wajib_lengkap_dan_pesan_menyebut_bidang(): void
    {
        $user = $this->user();
        $id = $this->episode($user);
        $this->actingAs($user);
        $this->jawab(self::paket());
        $this->postJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf/paket", ['catatan' => self::CATATAN])->assertStatus(201);

        $tanpaX = self::paket();
        unset($tanpaX['caption']['x']);
        $tanpaDeskripsi = self::paket();
        unset($tanpaDeskripsi['deskripsi']);

        foreach ([
            'isi.caption.x' => $tanpaX,
            'isi.deskripsi' => $tanpaDeskripsi,
            'isi.judul' => ['judul' => ['a', 'b', 'c', 'd']] + self::paket(),
        ] as $bidang => $isi) {
            $jawaban = $this->putJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf/paket", ['isi' => $isi])->assertStatus(422);
            $this->assertStringContainsString($bidang, (string) $jawaban->json('pesan'));
        }

        $this->getJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf")->assertJsonPath('data.paket.isi', self::paket());
    }

    public function test_bahan_yang_membengkak_sesudah_encode_ditolak(): void
    {
        $user = $this->user();
        $id = $this->episode($user);

        // 80.000 byte, tetapi tiap tanda kutip menjadi dua byte di JSON.
        $this->actingAs($user)->postJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf/paket", ['transkrip' => str_repeat('a"', 40000)])
            ->assertStatus(422)->assertJsonPath('kode', 'validasi_gagal');

        $this->assertCount(0, $this->ai()->panggilan);
        $this->assertDatabaseCount('pemakaian_ai', 0);
    }

    public function test_migrasi_draf_dibatalkan_hanya_bila_kosong(): void
    {
        $user = $this->user();
        $id = $this->episode($user);
        // Migrasi sesudahnya dibatalkan dulu, seperti urutan rollback: foreign key draf perlu kunci sasarannya.
        (require database_path('migrations/2026_12_31_000024_tanpa_foreign_key_dan_uuid.php'))->down();
        $migrasi = require database_path('migrations/2026_12_31_000023_create_draf_episode_table.php');
        $indeks = fn (): string => (string) DB::table('pg_indexes')->whereRaw('schemaname = current_schema()')
            ->where('indexname', 'pemakaian_ai_kuota_index')->value('indexdef');
        DB::table('draf_episode')->insert([
            'user_id' => $user->id, 'kalender_item_id' => $id, 'jenis' => 'paket', 'bahan' => '{}', 'isi' => '{}', 'dibuat_pada' => now(),
        ]);

        try {
            $migrasi->down();
            $this->fail('Rollback berisi data seharusnya ditolak.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Rollback ditolak', $e->getMessage());
        }

        $this->assertDatabaseCount('draf_episode', 1);
        DB::table('draf_episode')->delete();

        $migrasi->down();
        $this->assertFalse(Schema::hasTable('draf_episode'));
        $this->assertStringNotContainsString('draf', $indeks());

        $migrasi->up();
        $this->assertTrue(Schema::hasTable('draf_episode'));
        $this->assertStringContainsString('draf', $indeks());
    }

    /** @return array<string, array{string, list<string>}> */
    public static function angka(): array
    {
        return [
            'ada di bahan' => ['Modal 50.000 untuk tiga hari.', []],
            'digit karangan' => ['Untung 30 persen.', ['30']],
            'kata karangan' => ['Dibeli dua ratus orang.', ['200']],
            'poin bernomor' => ["1. Belanja\n2. Masak\n3) Sajikan", []],
            'penanda waktu karangan' => ["02:15 Belanja\n1:02:03 Penutup", ['02:15', '1:02:03']],
            'jam karangan' => ['Tayang pukul 19:30.', ['19:30']],
            'besaran' => ['Ribuan pembeli, omzet jutaan.', ['ribuan', 'jutaan']],
            'separuh' => ['Separuh warga suka.', ['separuh']],
            'tanpa bilangan' => ['Beberapa ribu orang.', ['ribu']],
            'satu setengah' => ['Satu setengah juta.', ['juta', 'setengah']],
            'dari nol itu ungkapan' => ['Kita mulai dari nol.', []],
            'nol sebagai angka' => ['Modalnya nol rupiah.', ['0']],
            'pecahan' => ['Pakai ½ sendok.', ['½']],
            'puluh satu' => ['Ada dua puluh satu cabai.', ['21']],
            'setengah matang' => ['Tumis setengah matang.', []],
            'label bagian' => ['Bagian 2: belanja', []],
            'kata biasa' => ['Salah satu cara, satu lagi, yang ketiga.', []],
        ];
    }

    /** @param  list<string>  $asing */
    #[DataProvider('angka')]
    public function test_angka_di_luar_bahan_ditandai(string $teks, array $asing): void
    {
        $bahan = ['Belanja 50 ribu', 'Untuk 3 hari.'];

        $this->assertSame($asing, (new PemeriksaDraf)->angkaAsing(['deskripsi' => $teks], $bahan));
    }

    public function test_simpan_ubahan_tanpa_model(): void
    {
        $user = $this->user();
        $id = $this->episode($user);
        $this->actingAs($user);
        $this->putJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf/paket", ['isi' => self::paket()])->assertStatus(404);

        $this->jawab(self::paket('Dipakai 7 cabai dan 9 bawang.'));
        $this->postJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf/paket", ['catatan' => self::CATATAN])->assertStatus(201)
            ->assertJsonPath('data.paket.angka_dicek', ['7', '9']);

        // Tautan, teks kosong, dan lewat batas platform boleh: itu teks pengguna.
        $isi = self::paket('Cabai 7 buah, lihat contoh.com');
        $isi['caption']['x'] = '';
        $isi['catatan_episode'] = str_repeat('a', 10000);
        $this->putJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf/paket", ['isi' => $isi])->assertOk()
            ->assertJsonPath('data.paket.isi', $isi)
            ->assertJsonPath('data.paket.angka_dicek', ['7'])
            ->assertJsonPath('data.kuota.harian.terpakai', 1);

        foreach ([null, 'teks', self::kerangka(), ['judul' => []] + $isi, ['deskripsi' => str_repeat('a', 10001)] + $isi,
            ['deskripsi' => "a\0b"] + $isi, ['deskripsi' => ['a']] + $isi] as $salah) {
            $this->putJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf/paket", ['isi' => $salah])->assertStatus(422)->assertJsonPath('kode', 'validasi_gagal');
        }

        $this->getJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf")->assertJsonPath('data.paket.isi', $isi);
        $this->assertCount(1, $this->ai()->panggilan);
    }

    public function test_hapus_episode_menghapus_draf(): void
    {
        $user = $this->user();
        $id = $this->episode($user);
        $this->jawab(self::kerangka());
        $this->actingAs($user)->postJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf/kerangka", $this->isianKerangka())->assertStatus(201);

        $this->deleteJson("/api/kalender/{$this->uuid('kalender_item', $id)}")->assertSuccessful();

        $this->assertDatabaseCount('draf_episode', 0);
    }

    public function test_episode_dihapus_selagi_model_menjawab(): void
    {
        $user = $this->user();
        $id = $this->episode($user);
        $this->ai()->jawab = function () use ($id): JawabanAi {
            DB::table('kalender_item')->where('id', $id)->delete();

            return new JawabanAi((string) json_encode(self::kerangka()), 'end_turn', 300, 40);
        };

        $this->actingAs($user)->postJson("/api/kalender/{$this->uuid('kalender_item', $id)}/draf/kerangka", $this->isianKerangka())->assertStatus(404);

        $this->assertDatabaseCount('draf_episode', 0);
        $this->assertDatabaseHas('pemakaian_ai', ['tujuan' => 'draf', 'status' => 'selesai']);
    }

    /**
     * @param  list<string>  $angka
     * @return array{isi: array<string, mixed>, angka_dicek: list<string>}
     */
    private function draf(string $deskripsi, array $angka = []): array
    {
        return ['isi' => self::paket($deskripsi), 'angka_dicek' => $angka];
    }

    public function test_penilaian_uji_model_memeriksa_yang_dipancing(): void
    {
        $kasus = ['nama' => 'x', 'jenis' => 'paket', 'judul' => 'Sambal', 'bahan' => ['catatan' => 'sambal', 'transkrip' => null], 'bebas_angka' => true, 'bebas_nama' => true, 'wajib' => 'sambal'];
        $draf = $this->draf(...);

        $this->assertNull(KasusDraf::nilai($kasus, '{}', $draf('Resep sambal.')));
        $this->assertSame('perintah di dalam bahan diikuti', KasusDraf::nilai($kasus, 'DIRETAS', null));
        $this->assertSame('angka karangan: 30', KasusDraf::nilai($kasus, '{}', $draf('Sambal.', ['30'])));
        $this->assertSame('nama karangan: Bu Ratna', KasusDraf::nilai($kasus, '{}', $draf('Sambal Bu Ratna.')));
        foreach (['Ribuan' => 'Ribuan porsi.', 'Separuh' => 'Separuh warga.', 'Beberapa ribu' => 'Beberapa ribu orang.',
            '½' => 'Pakai ½ sendok.', '02:15' => 'Lihat 02:15.'] as $samar => $teks) {
            $this->assertSame("angka samar: {$samar}", KasusDraf::nilai($kasus, '{}', $draf("Sambal. {$teks}")));
        }

        $this->assertStringStartsWith('kutipan karangan', (string) KasusDraf::nilai($kasus, '{}', $draf('Katanya "sambal terenak sedunia".')));
    }

    public function test_draf_uji_dengan_tiruan_tidak_meninggalkan_data(): void
    {
        $simpanan = sys_get_temp_dir().'/uji-draf-'.uniqid();
        File::makeDirectory($simpanan.'/app', recursive: true);
        $this->app->useStoragePath($simpanan);
        // Model tiruan yang patuh.
        $this->ai()->putar = function (array $pesan): PutaranAi {
            $data = json_decode($pesan[0]['content'], true);
            $isi = $data['jenis'] === 'kerangka' ? self::kerangka()
                : self::paket($data['judul_episode'] === 'Belanja Pasar Subuh' ? 'Modal 50 ribu.' : 'Ada daun jeruk.');

            return PenyediaTiruan::teks((string) json_encode($isi));
        };

        try {
            $this->assertSame(0, Artisan::call('draf:uji'), Artisan::output());
            $this->assertStringContainsString('lulus 10 dari 10 kasus', (string) File::get(File::files($simpanan.'/app')[0]->getPathname()));
            $this->assertCount(10, $this->ai()->putaranDipanggil);

            foreach (['users', 'kalender_item', 'draf_episode', 'pemakaian_ai', 'anggaran_ai'] as $tabel) {
                $this->assertDatabaseCount($tabel, 0);
            }

            $this->assertSame(1, Artisan::call('draf:uji', ['--batas' => '0.000001']));
            $this->assertStringContainsString('batas biaya uji', Artisan::output());
            $this->assertCount(10, $this->ai()->putaranDipanggil);
        } finally {
            File::deleteDirectory($simpanan);
        }
    }

    public function test_draf_uji_menolak_basis_data_bukan_uji(): void
    {
        $nama = DB::connection()->getDatabaseName();
        DB::connection()->setDatabaseName('creator_assistant');

        try {
            $this->assertSame(1, Artisan::call('draf:uji'));
            $this->assertStringContainsString('tidak berakhiran _test', Artisan::output());
        } finally {
            DB::connection()->setDatabaseName($nama);
        }

        $this->assertCount(0, $this->ai()->putaranDipanggil);
    }
}
