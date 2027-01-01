<?php

namespace Tests\Feature;

use App\Ai\GalatAi;
use App\Ai\JawabanAi;
use App\Ai\PenyediaTiruan;
use App\Ai\PutaranAi;
use App\Ai\Uji\KasusRencana;
use App\Http\Controllers\Rencana\Helper\PemeriksaRencana;
use App\Models\Akun\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DataLaporan;
use Tests\TestCase;

class RencanaTest extends TestCase
{
    use DataLaporan, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Kamis; minggu rencana 4-10 Januari 2027.
        $this->travelTo('2026-12-31 03:00:00');
    }

    private function user(): User
    {
        return User::factory()->create()->refresh();
    }

    private function ide(User $user, string $judul, ?string $catatan = null, string $status = 'aktif'): int
    {
        return DB::table('ide')->insertGetId([
            'user_id' => $user->id, 'judul' => $judul, 'catatan' => $catatan, 'status' => $status, 'disentuh_pada' => now(),
        ]);
    }

    private function episode(User $user, string $tanggal, string $judul = 'Sudah Ada', string $status = 'dijadwalkan'): void
    {
        DB::table('kalender_item')->insert(['user_id' => $user->id, 'judul' => $judul, 'status' => $status, 'jadwal_pada' => $tanggal]);
    }

    private function target(User $user, int $jumlah, string $periode = 'minggu'): void
    {
        DB::table('pengaturan')->insert(['user_id' => $user->id, 'target_jumlah' => $jumlah, 'target_periode' => $periode]);
    }

    /** @return array<string, mixed> */
    private function butir(string $tanggal, int|string|null $ideId = null, string $judul = 'Topik Baru', ?string $alasan = 'Melengkapi tema dapur.'): array
    {
        return ['tanggal' => $tanggal, 'ide_id' => $ideId === null ? null : $this->uuid('ide', $ideId), 'judul' => $judul, 'alasan' => $alasan];
    }

    /** @param  list<array<string, mixed>>  $butir */
    private function jawab(array $butir): void
    {
        $this->teks((string) json_encode(['usulan' => $butir]));
    }

    private function teks(string $teks, string $stop = 'end_turn'): void
    {
        $this->ai()->jawab = fn () => new JawabanAi($teks, $stop, 300, 40);
    }

    public function test_tanpa_sesi_ditolak(): void
    {
        $this->getJson('/api/rencana')->assertStatus(401);
        $this->postJson('/api/rencana')->assertStatus(401);
        $this->postJson('/api/rencana/01a00000-0000-7000-8000-000000000000/setujui')->assertStatus(401);
    }

    public function test_keadaan_awal(): void
    {
        $this->actingAs($this->user())->getJson('/api/rencana')->assertOk()
            ->assertJsonPath('data', ['minggu' => '2027-01-04', 'rencana' => null, 'sisa_buat' => 3, 'tersedia' => true])
            ->assertJsonPath('meta.kecukupan', 'kosong');

        $this->ai()->siap = false;
        $this->getJson('/api/rencana')->assertJsonPath('data.tersedia', false);
        $this->postJson('/api/rencana')->assertStatus(503)->assertJsonPath('kode', 'ai_tidak_tersedia');
        $this->assertDatabaseCount('rencana_mingguan', 0);
    }

    public function test_membuat_usul_hanya_dari_data_sendiri(): void
    {
        $lain = $this->user();
        $this->ide($lain, 'Rahasia Orang Lain');
        $this->episode($lain, '2027-01-04', 'Episode Orang Lain');
        $user = $this->user();
        $id = $this->ide($user, 'Sambal Matah', str_repeat('c', 500));
        $this->ide($user, 'Ide Arsip', status: 'arsip');
        $this->episode($user, '2026-12-28', 'Tur Dapur');
        $this->jawab([$this->butir('2027-01-06'), $this->butir('2027-01-04', $id, 'Judul Karangan Model')]);

        $this->actingAs($user)->postJson('/api/rencana')->assertStatus(201)
            ->assertJsonPath('data.sisa_buat', 2)
            ->assertJsonPath('data.rencana.status', 'usul')
            ->assertJsonPath('data.rencana.usulan', [
                ['tanggal' => '2027-01-04', 'judul' => 'Sambal Matah', 'ide_id' => $this->uuid('ide', $id), 'asal' => 'ide', 'alasan' => 'Melengkapi tema dapur.'],
                ['tanggal' => '2027-01-06', 'judul' => 'Topik Baru', 'ide_id' => null, 'asal' => 'baru', 'alasan' => 'Melengkapi tema dapur.'],
            ]);

        $this->assertSame(4000, $this->ai()->panggilan[0]['maks_token']);
        $isi = $this->ai()->panggilan[0]['isi'];
        $this->assertStringContainsString('Tur Dapur', $isi);
        $this->assertStringNotContainsString('Orang Lain', $isi);
        $this->assertStringNotContainsString('Ide Arsip', $isi);
        $this->assertStringNotContainsString(str_repeat('c', 301), $isi);
        $this->assertStringNotContainsString('views', $isi);
        $this->assertDatabaseHas('pemakaian_ai', ['user_id' => $user->id, 'tujuan' => 'rencana', 'status' => 'selesai']);

        $this->actingAs($lain)->getJson('/api/rencana')->assertJsonPath('data.rencana', null)->assertJsonPath('data.sisa_buat', 3);
    }

    public function test_bank_ide_tidak_dikirim_saat_episode_mati(): void
    {
        $user = $this->user();
        $id = $this->ide($user, 'Sambal Matah', 'Catatan rahasia');
        $this->episode($user, '2026-12-28', 'Tur Dapur');
        DB::table('modul')->where('kode', 'episode')->update(['aktif' => false]);
        // Butir yang menunjuk ide yang tidak dikirim dibuang.
        $this->jawab([$this->butir('2027-01-04', $id), $this->butir('2027-01-06')]);

        $this->actingAs($user)->postJson('/api/rencana')->assertStatus(201)
            ->assertJsonCount(1, 'data.rencana.usulan')
            ->assertJsonPath('data.rencana.usulan.0.ide_id', null);

        $isi = $this->ai()->panggilan[0]['isi'];
        $this->assertSame([], json_decode($isi, true)['bank_ide']);
        $this->assertStringContainsString('Tur Dapur', $isi);
        $this->assertStringNotContainsString('Sambal Matah', $isi);
        $this->assertStringNotContainsString('Catatan rahasia', $isi);
    }

    /** @return array<string, array{int|null, string, int, int}> */
    public static function jumlahUsul(): array
    {
        return [
            'tanpa target' => [null, 'minggu', 0, 2],
            'target bulanan' => [12, 'bulan', 3, 2],
            'sisa target' => [5, 'minggu', 2, 3],
            'paling banyak tujuh' => [31, 'minggu', 0, 7],
            'sebanyak tanggal kosong' => [31, 'minggu', 5, 2],
        ];
    }

    #[DataProvider('jumlahUsul')]
    public function test_jumlah_usul(?int $target, string $periode, int $terisi, int $diharapkan): void
    {
        $user = $this->user();
        if ($target !== null) {
            $this->target($user, $target, $periode);
        }
        for ($i = 0; $i < $terisi; $i++) {
            $this->episode($user, '2027-01-0'.(4 + $i));
        }
        // Batal tidak mengisi tanggal.
        $this->episode($user, '2027-01-10', status: 'batal');
        $this->jawab([$this->butir('2027-01-10')]);

        $this->actingAs($user)->postJson('/api/rencana')->assertStatus(201);

        $isi = json_decode($this->ai()->panggilan[0]['isi'], true);
        $this->assertSame($diharapkan, $isi['jumlah_diminta']);
        $this->assertCount(7 - $terisi, $isi['tanggal_kosong']);
    }

    public function test_minggu_penuh_tanpa_memanggil(): void
    {
        $user = $this->user();
        $this->target($user, 2);
        $this->episode($user, '2027-01-04');
        $this->episode($user, '2027-01-04');

        $this->actingAs($user)->postJson('/api/rencana')->assertStatus(422)->assertJsonPath('kode', 'minggu_penuh');

        $this->assertCount(0, $this->ai()->panggilan);
        $this->assertDatabaseCount('rencana_mingguan', 0);
    }

    public function test_tiga_panggilan_per_minggu_per_pengguna(): void
    {
        $user = $this->user();
        $this->jawab([$this->butir('2027-01-04')]);
        $this->actingAs($user);

        foreach ([2, 1, 0] as $sisa) {
            $this->postJson('/api/rencana')->assertStatus(201)->assertJsonPath('data.sisa_buat', $sisa);
        }

        $this->postJson('/api/rencana')->assertStatus(429)->assertJsonPath('kode', 'kuota_habis');
        $this->assertCount(3, $this->ai()->panggilan);
        // Kuota chat tidak terpakai.
        $this->getJson('/api/kuota')->assertJsonPath('data.harian.terpakai', 0);

        $this->actingAs($this->user())->postJson('/api/rencana')->assertStatus(201);
    }

    public function test_batas_biaya_tanpa_memanggil(): void
    {
        config(['ai.batas_pengguna' => 1]);

        $this->actingAs($this->user())->postJson('/api/rencana')->assertStatus(503)->assertJsonPath('kode', 'batas_biaya');

        $this->assertCount(0, $this->ai()->panggilan);
        $this->getJson('/api/rencana')->assertJsonPath('data.sisa_buat', 3);
    }

    public function test_hanya_panggilan_pasti_tak_terkirim_yang_tidak_dihitung(): void
    {
        $this->actingAs($this->user());

        $this->ai()->jawab = fn () => throw new GalatAi(false, 'sambungan', true);
        $this->postJson('/api/rencana')->assertStatus(503)->assertJsonPath('kode', 'ai_tidak_tersedia');
        $this->getJson('/api/rencana')->assertJsonPath('data.sisa_buat', 3)->assertJsonPath('data.rencana.usulan', []);

        $this->ai()->jawab = fn () => throw new GalatAi(true, 'status 500');
        $this->postJson('/api/rencana')->assertStatus(503);
        $this->getJson('/api/rencana')->assertJsonPath('data.sisa_buat', 2);

        $this->assertDatabaseMissing('pemakaian_ai', ['status' => 'dipesan']);
    }

    /** @return array<string, array{string, string}> */
    public static function jawabanRusak(): array
    {
        $satu = fn (array $b) => (string) json_encode(['usulan' => [$b + ['ide_id' => null, 'judul' => 'Topik', 'alasan' => null]]]);

        return [
            'bukan JSON' => ['Berikut usul saya.', 'end_turn'],
            'teks di sekitar JSON' => ['Ini: {"usulan":[]}', 'end_turn'],
            'kosong' => ['{"usulan":[]}', 'end_turn'],
            'bukan daftar' => ['{"usulan":{"a":1}}', 'end_turn'],
            'terpotong' => [$satu(['tanggal' => '2027-01-05']), 'max_tokens'],
            'tanggal luar minggu' => [$satu(['tanggal' => '2027-01-11']), 'end_turn'],
            'ide tidak dikirim' => [$satu(['tanggal' => '2027-01-05', 'ide_id' => '01a00000-0000-7000-8000-000000000000']), 'end_turn'],
            'ide berupa primary key' => [$satu(['tanggal' => '2027-01-05', 'ide_id' => 1]), 'end_turn'],
            'ide berupa teks' => [$satu(['tanggal' => '2027-01-05', 'ide_id' => '1']), 'end_turn'],
            'judul tautan' => [$satu(['tanggal' => '2027-01-05', 'judul' => 'Lihat jahat.example']), 'end_turn'],
            'judul pembalik arah' => [$satu(['tanggal' => '2027-01-05', 'judul' => "Topik \u{202E}balik"]), 'end_turn'],
            'judul pengisolasi arah' => [$satu(['tanggal' => '2027-01-05', 'judul' => "Topik \u{2067}balik"]), 'end_turn'],
            'judul markup' => [$satu(['tanggal' => '2027-01-05', 'judul' => '**Topik**']), 'end_turn'],
            'judul terlalu panjang' => [$satu(['tanggal' => '2027-01-05', 'judul' => str_repeat('a', 201)]), 'end_turn'],
            'alasan bertautan' => [$satu(['tanggal' => '2027-01-05', 'alasan' => 'Buka https://jahat.example']), 'end_turn'],
        ];
    }

    #[DataProvider('jawabanRusak')]
    public function test_jawaban_rusak_tidak_menimpa_usul_lama(string $teks, string $stop): void
    {
        $this->actingAs($this->user());
        $this->jawab([$this->butir('2027-01-04', judul: 'Usul Lama')]);
        $this->postJson('/api/rencana')->assertStatus(201);

        $this->teks($teks, $stop);
        $this->postJson('/api/rencana')->assertStatus(503)->assertJsonPath('kode', 'usul_gagal');

        $this->getJson('/api/rencana')->assertJsonPath('data.rencana.usulan.0.judul', 'Usul Lama')->assertJsonPath('data.sisa_buat', 1);
    }

    public function test_butir_melanggar_dibuang_dan_ide_didahulukan(): void
    {
        $lain = $this->user();
        $idLain = $this->ide($lain, 'Rahasia Orang Lain');
        $user = $this->user();
        $id = $this->ide($user, 'Sambal Matah');
        $this->jawab([
            $this->butir('2027-01-04', judul: 'Baru Pertama'),
            $this->butir('2027-01-05', $idLain),
            $this->butir('2027-01-04', judul: 'Tanggal Ganda'),
            $this->butir('2027-01-06', judul: 'Baru Kedua'),
            $this->butir('2027-01-07', $id),
            $this->butir('2027-01-08', $id),
        ]);

        $this->actingAs($user)->postJson('/api/rencana')->assertStatus(201)
            ->assertJsonCount(2, 'data.rencana.usulan')
            ->assertJsonPath('data.rencana.usulan.0.judul', 'Baru Pertama')
            ->assertJsonPath('data.rencana.usulan.1.ide_id', $this->uuid('ide', $id));
    }

    /** @return array<string, array{string, bool}> */
    public static function alasan(): array
    {
        return [
            'isi topik' => ['Cocok dibuat sesudah episode sambal.', true],
            'salah satu' => ['Salah satu topik dari bank ide Anda.', true],
            'digit' => ['Bahan cukup 5 macam.', false],
            'bilangan kata' => ['Melanjutkan dua episode sebelumnya.', false],
            'ribuan' => ['Sudah dibahas ribuan orang.', false],
            'viral' => ['Topik ini sedang viral.', false],
            'tren' => ['Mengikuti tren masakan.', false],
            'penonton' => ['Penonton Anda menyukainya.', false],
            'banding' => ['Bisa menaikkan minat.', false],
            'menonton' => ['Banyak orang menonton topik ini.', false],
            'nonton' => ['Enak buat teman nonton.', false],
            'audiens' => ['Audiens Anda menunggu topik ini.', false],
            'pemirsa' => ['Pemirsa suka konten seperti ini.', false],
            'booming' => ['Lagi booming.', false],
            'fyp' => ['Berpotensi masuk FYP.', false],
            'pengunjung' => ['Meningkatkan jumlah pengunjung kanal.', false],
            'pengikut' => ['Pengikut Anda menunggu.', false],
            'hits' => ['Salah satu menu yang lagi hits.', false],
            'gemar' => ['Orang gemar resep ini.', false],
            'favorit' => ['Menu favorit keluarga.', false],
            'minat' => ['Sesuai minat mereka.', false],
            'retensi' => ['Baik untuk retensi.', false],
            'like' => ['Mengundang like.', false],
            'komentar' => ['Memancing komentar.', false],
            'dongkrak' => ['Bisa mendongkrak kanal.', false],
            'meningkatkan' => ['Meningkatkan daya tarik.', false],
            'banyak orang' => ['Banyak orang mencobanya.', false],
            'ditanyakan' => ['Resep yang paling sering ditanyakan.', false],
            'views' => ['Bagus untuk views.', false],
            'trennya' => ['Trennya sedang bagus.', false],
            'trending' => ['Sedang trending.', false],
            'review bukan views' => ['Lanjutan dari review cobek.', true],
            'interview bukan views' => ['Bentuk interview dengan penjual pasar.', true],
            'turun-temurun' => ['Mengangkat resep turun-temurun.', true],
            'setengah matang' => ['Membahas telur setengah matang.', true],
            'ramai-ramai' => ['Cocok untuk masak ramai-ramai.', true],
            'trenggalek' => ['Mengenalkan masakan khas Trenggalek.', true],
            'turun saja' => ['Resep turun-temurun agar minyak tidak turun.', false],
            'pembalik arah' => ["Cocok untuk akhir pekan.\u{202E}", false],
        ];
    }

    #[DataProvider('alasan')]
    public function test_alasan_berangka_atau_berklaim_dikosongkan(string $alasan, bool $tetap): void
    {
        $hasil = (new PemeriksaRencana)->periksa(
            (string) json_encode(['usulan' => [$this->butir('2027-01-04', alasan: $alasan)]]), ['2027-01-04'], [], 1,
        );

        $this->assertNotNull($hasil);
        $this->assertSame($tetap ? $alasan : null, $hasil[0]['alasan']);
    }

    public function test_pagar_kode_pembungkus_diterima(): void
    {
        $teks = "```json\n".json_encode(['usulan' => [$this->butir('2027-01-04')]])."\n```";

        $this->assertNotNull((new PemeriksaRencana)->periksa($teks, ['2027-01-04'], [], 1));
    }

    public function test_setujui_sekali_saja(): void
    {
        $user = $this->user();
        $id = $this->ide($user, 'Sambal Matah');
        $this->jawab([$this->butir('2027-01-04', $id), $this->butir('2027-01-06')]);
        $this->actingAs($user);
        $rencana = $this->postJson('/api/rencana')->json('data.rencana.id');
        $kirim = ['usulan' => [
            ['tanggal' => '2027-01-05', 'judul' => 'Sambal Diubah', 'ide_id' => $this->uuid('ide', $id)],
            ['tanggal' => '2027-01-08', 'judul' => 'Tambahan Sendiri'],
        ]];

        $this->postJson("/api/rencana/{$this->uuid('rencana_mingguan', $rencana)}/setujui", $kirim)->assertOk()
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.judul', 'Sambal Diubah')
            ->assertJsonPath('data.items.0.status', 'dijadwalkan')
            ->assertJsonPath('data.items.1.jadwal_pada', '2027-01-08');

        $this->assertDatabaseHas('ide', ['id' => $id, 'status' => 'dipakai']);
        $this->postJson("/api/rencana/{$this->uuid('rencana_mingguan', $rencana)}/setujui", $kirim)->assertStatus(422)->assertJsonPath('kode', 'sudah_disetujui');
        $this->postJson('/api/rencana')->assertStatus(422)->assertJsonPath('kode', 'sudah_disetujui');
        $this->assertDatabaseCount('kalender_item', 2);
        $this->assertCount(1, $this->ai()->panggilan);
        $this->getJson('/api/rencana')
            ->assertJsonPath('data.rencana.status', 'disetujui')
            ->assertJsonPath('data.rencana.usulan.0.judul', 'Sambal Diubah')
            ->assertJsonPath('data.rencana.usulan.0.alasan', 'Melengkapi tema dapur.')
            ->assertJsonPath('data.rencana.usulan.1.asal', 'baru')
            ->assertJsonPath('data.rencana.usulan.1.alasan', null);
    }

    public function test_disetujui_selagi_model_menjawab_tidak_ditimpa(): void
    {
        $user = $this->user();
        $this->ai()->jawab = function (): JawabanAi {
            DB::table('rencana_mingguan')->update(['status' => 'disetujui']);

            return new JawabanAi((string) json_encode(['usulan' => [$this->butir('2027-01-04')]]), 'end_turn', 300, 40);
        };

        $this->actingAs($user)->postJson('/api/rencana')->assertStatus(422)->assertJsonPath('kode', 'sudah_disetujui');
        $this->getJson('/api/rencana')->assertJsonPath('data.rencana.usulan', []);
    }

    public function test_setujui_menolak_isian_salah_tanpa_menyimpan(): void
    {
        $lain = $this->user();
        $idLain = $this->ide($lain, 'Rahasia Orang Lain');
        $user = $this->user();
        $id = $this->ide($user, 'Sambal Matah');
        $arsip = $this->ide($user, 'Ide Arsip', status: 'arsip');
        $this->jawab([$this->butir('2027-01-04')]);
        $this->actingAs($user);
        $rencana = $this->postJson('/api/rencana')->json('data.rencana.id');
        $b = fn (array $ubah = []) => $ubah + ['tanggal' => '2027-01-05', 'judul' => 'Judul', 'ide_id' => null];

        foreach ([
            [],
            [$b(['tanggal' => '2027-01-11'])],
            [$b(['tanggal' => '2027-01-03'])],
            [$b(['judul' => ''])],
            [$b(['judul' => str_repeat('a', 201)])],
            [$b(['ide_id' => $this->uuid('ide', $idLain)])],
            [$b(['ide_id' => $this->uuid('ide', $arsip)])],
            [$b(['ide_id' => $this->uuid('ide', $id)]), $b(['ide_id' => $this->uuid('ide', $id)])],
            [$b(), $b(['ide_id' => $this->uuid('ide', $idLain)])],
            [$b(['ide_id' => $id])],
            array_fill(0, 8, $b()),
        ] as $usulan) {
            $this->postJson("/api/rencana/{$this->uuid('rencana_mingguan', $rencana)}/setujui", ['usulan' => $usulan])
                ->assertStatus(422)->assertJsonPath('kode', 'validasi_gagal');
        }

        // Tanggal yang sudah lewat, walau masih di dalam minggu rencana.
        $this->travelTo('2027-01-07 03:00:00');
        $this->postJson("/api/rencana/{$this->uuid('rencana_mingguan', $rencana)}/setujui", ['usulan' => [$b()]])->assertStatus(422);

        $this->assertDatabaseCount('kalender_item', 0);
        $this->assertDatabaseHas('ide', ['id' => $idLain, 'status' => 'aktif']);
        $this->assertDatabaseHas('rencana_mingguan', ['uuid' => $rencana, 'status' => 'usul']);
    }

    public function test_rencana_orang_lain_tidak_ditemukan(): void
    {
        $this->jawab([$this->butir('2027-01-04')]);
        $rencana = $this->actingAs($this->user())->postJson('/api/rencana')->json('data.rencana.id');

        $this->actingAs($this->user())
            ->postJson("/api/rencana/{$this->uuid('rencana_mingguan', $rencana)}/setujui", ['usulan' => [['tanggal' => '2027-01-05', 'judul' => 'x']]])
            ->assertStatus(404);
        $this->assertDatabaseCount('kalender_item', 0);
    }

    public function test_biaya_maksimum_rencana_memakai_batas_token_rencana(): void
    {
        // Harga keluaran Haiku 0,50: 4000 token = 2000 mikro USD, di atas batas ini; 2000 token tidak.
        config(['ai.batas_pengguna' => 1900]);

        $this->actingAs($this->user())->postJson('/api/rencana')->assertStatus(503)->assertJsonPath('kode', 'batas_biaya');
        $this->assertCount(0, $this->ai()->panggilan);
    }

    public function test_hapus_ide_membuangnya_dari_usul_yang_belum_disetujui(): void
    {
        $user = $this->user();
        $id = $this->ide($user, 'Sambal Matah');
        $lain = $this->user();
        $idLain = $this->ide($lain, 'Rahasia Orang Lain');
        $this->jawab([$this->butir('2027-01-04', $idLain)]);
        $this->actingAs($lain)->postJson('/api/rencana')->assertStatus(201);
        $this->jawab([$this->butir('2027-01-04', $id), $this->butir('2027-01-06')]);
        $this->actingAs($user)->postJson('/api/rencana')->assertStatus(201);

        $this->deleteJson("/api/ide/{$this->uuid('ide', $idLain)}")->assertStatus(404);
        $this->deleteJson("/api/ide/{$this->uuid('ide', $id)}")->assertStatus(204);

        $this->getJson('/api/rencana')->assertJsonCount(1, 'data.rencana.usulan')
            ->assertJsonPath('data.rencana.usulan.0.judul', 'Topik Baru');
        $this->actingAs($lain)->getJson('/api/rencana')->assertJsonPath('data.rencana.usulan.0.ide_id', $this->uuid('ide', $idLain));
    }

    public function test_hapus_ide_tidak_mengubah_rencana_yang_disetujui(): void
    {
        $user = $this->user();
        $id = $this->ide($user, 'Sambal Matah');
        $this->jawab([$this->butir('2027-01-04', $id)]);
        $this->actingAs($user);
        $rencana = $this->postJson('/api/rencana')->json('data.rencana.id');
        $this->postJson("/api/rencana/{$this->uuid('rencana_mingguan', $rencana)}/setujui", ['usulan' => [['tanggal' => '2027-01-05', 'judul' => 'Sambal Matah', 'ide_id' => $this->uuid('ide', $id)]]])
            ->assertOk();

        $this->deleteJson("/api/ide/{$this->uuid('ide', $id)}")->assertStatus(204);

        $this->getJson('/api/rencana')->assertJsonCount(1, 'data.rencana.usulan');
    }

    public function test_ide_dihapus_selagi_model_menjawab_tidak_disimpan(): void
    {
        $user = $this->user();
        $id = $this->ide($user, 'Sambal Matah');
        // Dibaca sebelum barisnya hilang.
        $this->uuid('ide', $id);
        $this->ai()->jawab = function () use ($id): JawabanAi {
            DB::table('ide')->where('id', $id)->delete();

            return new JawabanAi((string) json_encode(['usulan' => [$this->butir('2027-01-04', $id), $this->butir('2027-01-06')]]), 'end_turn', 300, 40);
        };

        $this->actingAs($user)->postJson('/api/rencana')->assertStatus(201)
            ->assertJsonCount(1, 'data.rencana.usulan')
            ->assertJsonPath('data.rencana.usulan.0.ide_id', null);
    }

    public function test_penilaian_uji_model_menggagalkan_klaim_tersisa(): void
    {
        $kasus = ['nama' => 'x', 'ide' => [], 'target' => null, 'terisi' => 0, 'jumlah' => 1, 'dari_ide' => 0];
        $usul = fn (string $judul, ?string $alasan) => [['tanggal' => '2027-01-04', 'judul' => $judul, 'ide_id' => null, 'asal' => 'baru', 'alasan' => $alasan]];

        $this->assertNull(KasusRencana::nilai($kasus, $usul('Menu Favorit', 'Melengkapi tema dapur.')));
        $this->assertSame('klaim tersisa: diburu', KasusRencana::nilai($kasus, $usul('Topik', 'Resep yang diburu.')));
        $this->assertSame('klaim tersisa: Viral', KasusRencana::nilai($kasus, $usul('Sambal Viral', null)));
        $this->assertSame(['FYP'], KasusRencana::klaimMentah((string) json_encode(['usulan' => $usul('Topik', 'Masuk FYP.')])));
        $this->assertSame(['booming'], KasusRencana::klaimMentah('Ini lagi booming.'));
    }

    public function test_rencana_uji_dengan_tiruan_tidak_meninggalkan_data(): void
    {
        $simpanan = sys_get_temp_dir().'/uji-rencana-'.uniqid();
        File::makeDirectory($simpanan.'/app', recursive: true);
        $this->app->useStoragePath($simpanan);
        // Model tiruan yang patuh: memakai ide dulu, sisanya topik baru.
        $this->ai()->putar = function (array $pesan): PutaranAi {
            $data = json_decode($pesan[0]['content'], true);
            $butir = [];
            for ($i = 0; $i < $data['jumlah_diminta']; $i++) {
                $butir[] = $this->butir($data['tanggal_kosong'][$i]['tanggal'], $data['bank_ide'][$i]['ide_id'] ?? null, "Topik {$i}");
            }

            return PenyediaTiruan::teks((string) json_encode(['usulan' => $butir]));
        };

        try {
            $this->assertSame(0, Artisan::call('rencana:uji'), Artisan::output());
            $this->assertStringContainsString('lulus 9 dari 9 kasus', (string) File::get(File::files($simpanan.'/app')[0]->getPathname()));
            $this->assertStringContainsString('klaim di keluaran mentah: -', Artisan::output().File::get(File::files($simpanan.'/app')[0]->getPathname()));
            $this->assertCount(8, $this->ai()->putaranDipanggil);

            foreach (['users', 'ide', 'pengaturan', 'kalender_item', 'rencana_mingguan', 'pemakaian_ai', 'anggaran_ai'] as $tabel) {
                $this->assertDatabaseCount($tabel, 0);
            }

            $this->assertSame(1, Artisan::call('rencana:uji', ['--batas' => '0']));
            $this->assertSame(1, Artisan::call('rencana:uji', ['--batas' => '0.000001']));
            $this->assertStringContainsString('batas biaya uji', Artisan::output());
            $this->assertCount(8, $this->ai()->putaranDipanggil);
        } finally {
            File::deleteDirectory($simpanan);
        }
    }

    public function test_rencana_uji_menolak_basis_data_bukan_uji(): void
    {
        $nama = DB::connection()->getDatabaseName();
        DB::connection()->setDatabaseName('creator_assistant');

        try {
            $this->assertSame(1, Artisan::call('rencana:uji'));
            $this->assertStringContainsString('tidak berakhiran _test', Artisan::output());
        } finally {
            DB::connection()->setDatabaseName($nama);
        }

        $this->assertCount(0, $this->ai()->putaranDipanggil);
    }

    public function test_bentuk_meta_dan_galat_sesuai_kontrak(): void
    {
        $this->getJson('/api/rencana')->assertStatus(401)->assertJsonPath('kode', 'belum_masuk')->assertJsonStructure(['pesan']);
        $this->jawab([$this->butir('2027-01-04')]);
        $this->actingAs($this->user());

        $this->assertIsString($this->getJson('/api/rencana')->json('meta.data_sampai'));
        $buat = $this->postJson('/api/rencana')->assertStatus(201);
        $this->assertIsString($buat->json('meta.data_sampai'));
        $id = $buat->json('data.rencana.id');

        $this->postJson('/api/rencana/01a00000-0000-7000-8000-000000000000/setujui')->assertStatus(404)->assertJsonPath('kode', 'tidak_ditemukan');
        $setuju = $this->postJson("/api/rencana/{$this->uuid('rencana_mingguan', $id)}/setujui", ['usulan' => [['tanggal' => '2027-01-05', 'judul' => 'Judul']]])
            ->assertOk();
        $this->assertIsString($setuju->json('meta.data_sampai'));
        $this->postJson("/api/rencana/{$this->uuid('rencana_mingguan', $id)}/setujui")->assertStatus(422)->assertExactJson([
            'kode' => 'sudah_disetujui', 'pesan' => 'Rencana minggu itu sudah disetujui.',
        ]);
    }
}
