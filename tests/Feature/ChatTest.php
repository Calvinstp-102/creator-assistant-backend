<?php

namespace Tests\Feature;

use App\Ai\BukuBiaya;
use App\Ai\GalatAi;
use App\Ai\JawabanAi;
use App\Ai\KuotaHabis;
use App\Ai\PenyediaTiruan;
use App\Ai\PutaranAi;
use App\Http\Controllers\Tanya\Helper\AlatChat;
use App\Http\Controllers\Tanya\Helper\LayananChat;
use App\Http\Controllers\Tanya\Helper\PemeriksaChat;
use App\Http\Controllers\Umum\Helper\LayananHapus;
use App\Isolasi\PenggunaAktif;
use App\Models\Akun\User;
use App\Models\Kanal\Kanal;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\DataChat;
use Tests\TestCase;

class ChatTest extends TestCase
{
    use DataChat, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-30 12:00:00', 'UTC'));
    }

    public function test_tanya_jawab_memakai_alat_lalu_tersimpan(): void
    {
        $user = $this->pengguna();
        $id = $this->percakapan($user);
        $ai = $this->model(
            PenyediaTiruan::alat('ringkasan_kanal', ['periode' => 28]),
            PenyediaTiruan::teks('Views 28 hari terakhir: 15.872.'),
        );

        $this->kirim($user, $id, 'Berapa views saya?')->assertCreated()
            ->assertJsonPath('data.pertanyaan.peran', 'pengguna')
            ->assertJsonPath('data.jawaban.isi', 'Views 28 hari terakhir: 15.872.')
            ->assertJsonPath('data.jawaban.ditolak', false)
            ->assertJsonPath('data.jawaban.data_mentah', null)
            ->assertJsonPath('data.kuota.harian', ['terpakai' => 1, 'batas' => 30])
            ->assertJsonMissingPath('data.jawaban.teks_ditolak');

        $hasil = $ai->putaranDipanggil[1]['pesan'][2]['content'][0];
        $this->assertSame(['tool_result', 'alat_1'], [$hasil['type'], $hasil['toolUseID']]);
        $data = json_decode($hasil['content'], true);
        $this->assertSame(['2026-12-28', '2026-12-30', '2027-01-13', 15872], [$data['data_sampai'], $data['hari_ini'], $data['tanggal_nilai_usulan'], $data['angka']['views']]);

        // Satu pesanan untuk seluruh loop, dengan token semua putaran.
        $this->assertDatabaseCount('pemakaian_ai', 1);
        $this->assertDatabaseHas('pemakaian_ai', ['tujuan' => 'chat', 'status' => 'selesai', 'token_masuk' => 600, 'token_keluar' => 80]);
        $this->assertDatabaseHas('percakapan', ['id' => $id, 'judul' => 'Berapa views saya?']);
        $this->actingAs($user)->getJson("/api/percakapan/{$this->uuid('percakapan', $id)}/pesan")->assertOk()->assertJsonCount(2, 'data.items')->assertJsonPath('meta.kecukupan', 'cukup');
        $this->actingAs($user)->getJson('/api/percakapan')->assertOk()->assertJsonPath('data.items.0.judul', 'Berapa views saya?');
    }

    public function test_jawaban_ditolak_diulang_sekali_dengan_alasan(): void
    {
        $user = $this->pengguna();
        $id = $this->percakapan($user);
        $ai = $this->model(
            PenyediaTiruan::alat('ringkasan_kanal'),
            PenyediaTiruan::teks('Views Anda naik menjadi 99999.'),
            PenyediaTiruan::teks('Views: 15872.'),
        );

        $this->kirim($user, $id)->assertCreated()->assertJsonPath('data.jawaban.isi', 'Views: 15872.')->assertJsonPath('data.jawaban.ditolak', false);

        $ulang = $ai->putaranDipanggil[2]['pesan'];
        $this->assertStringContainsString('naik', $ulang[count($ulang) - 1]['content']);
        $this->assertDatabaseHas('pesan', ['peran' => 'asisten', 'teks_ditolak' => 'Views Anda naik menjadi 99999.', 'alasan_ditolak' => 'kata terlarang: naik']);
    }

    public function test_dua_kali_ditolak_menjadi_pesan_baku_dengan_data_mentah(): void
    {
        $user = $this->pengguna();
        $id = $this->percakapan($user);
        $this->model(
            PenyediaTiruan::alat('ringkasan_kanal'),
            PenyediaTiruan::teks('Views Anda 99999.'),
            PenyediaTiruan::teks('Lihat https://contoh.id'),
        );

        $this->kirim($user, $id)->assertCreated()
            ->assertJsonPath('data.jawaban.ditolak', true)
            ->assertJsonPath('data.jawaban.isi', LayananChat::BAKU)
            ->assertJsonPath('data.jawaban.data_mentah.0.kolom', ['Metrik', 'Nilai'])
            ->assertJsonPath('data.jawaban.data_mentah.0.baris.0', ['views', 15872]);
    }

    public function test_putaran_alat_dibatasi(): void
    {
        $user = $this->pengguna();
        $id = $this->percakapan($user);
        $ai = $this->model(...array_fill(0, 6, PenyediaTiruan::alat('jadwal_konten')));

        $this->kirim($user, $id)->assertCreated()->assertJsonPath('data.jawaban.ditolak', true);

        $this->assertCount(6, $ai->putaranDipanggil);
    }

    public function test_hasil_alat_per_putaran_dibatasi_byte_dan_jumlah(): void
    {
        config(['ai.chat.byte_hasil_per_putaran' => 700]);
        $user = $this->pengguna();
        $id = $this->percakapan($user);
        $lima = array_map(fn (int $i) => ['id' => "a{$i}", 'nama' => 'ringkasan_kanal', 'input' => []], range(1, 5));
        $ai = $this->model(
            new PutaranAi(new JawabanAi('', 'tool_use', 1, 1), [['type' => 'text', 'text' => 'x']], $lima),
            PenyediaTiruan::teks('Data masih kurang.'),
        );

        $this->kirim($user, $id)->assertCreated();

        $hasil = array_column($ai->putaranDipanggil[1]['pesan'][2]['content'], 'content');
        $this->assertCount(5, $hasil);
        $this->assertLessThanOrEqual(700, strlen($hasil[0]));
        $this->assertStringContainsString('terlalu besar', $hasil[3]);
        $this->assertStringContainsString('terlalu banyak', $hasil[4]);
        // Hasil galat ikut dihitung.
        $this->assertLessThanOrEqual(700, strlen(implode('', $hasil)));
    }

    public function test_pesanan_mencakup_semua_putaran(): void
    {
        $user = $this->pengguna();
        $id = $this->percakapan($user);
        $ditahan = 0;
        $byte = 0;
        $ai = $this->ai();
        $ai->putar = function (array $pesan) use (&$ditahan, &$byte): PutaranAi {
            $ditahan = (int) DB::table('pemakaian_ai')->value('biaya_mikro_usd');
            $byte = strlen((string) json_encode($pesan));

            return PenyediaTiruan::teks('Data masih kurang.');
        };

        $this->kirim($user, $id)->assertCreated();

        $biaya = app(BukuBiaya::class)->biayaPanggilanChat($byte);
        $this->assertCount(7, $biaya);
        // Batas bawah: tujuh panggilan, masing-masing setidaknya sebesar pertanyaannya.
        $this->assertGreaterThanOrEqual(array_sum($biaya) - $biaya[0], $ditahan);
    }

    public function test_dua_akun_tidak_saling_melihat(): void
    {
        $a = $this->pengguna();
        $b = $this->pengguna(777777, 'Gudeg Nangka Pak Tarmo');
        $idA = $this->percakapan($a);
        $idB = $this->percakapan($b);

        $this->actingAs($b)->getJson('/api/percakapan')->assertOk()->assertJsonCount(1, 'data.items');
        $this->actingAs($b)->getJson("/api/percakapan/{$this->uuid('percakapan', $idA)}/pesan")->assertNotFound();
        $this->actingAs($b)->deleteJson("/api/percakapan/{$this->uuid('percakapan', $idA)}")->assertNotFound();
        $this->model();
        $this->kirim($b, $idA)->assertNotFound();
        $this->assertDatabaseHas('percakapan', ['id' => $idA]);
        $this->assertDatabaseCount('pemakaian_ai', 0);
        $this->actingAs($a)->deleteJson("/api/percakapan/{$this->uuid('percakapan', $idA)}")->assertNoContent();
        $this->assertDatabaseHas('percakapan', ['id' => $idB]);
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function alat(): array
    {
        return [
            'ringkasan' => ['ringkasan_kanal', []],
            'daftar' => ['daftar_video', []],
            'detail' => ['detail_video', ['id' => 'lain']],
            'jadwal' => ['jadwal_konten', []],
        ];
    }

    /** @param  array<string, mixed>  $input */
    #[DataProvider('alat')]
    public function test_tiap_alat_hanya_membaca_data_sendiri(string $nama, array $input): void
    {
        $lain = $this->pengguna(777777, 'Gudeg Nangka Pak Tarmo');
        DB::table('kalender_item')->insert(['user_id' => $lain->id, 'judul' => 'Rencana Pak Tarmo', 'status' => 'ide']);
        $saya = $this->pengguna();
        if (isset($input['id'])) {
            $input['id'] = (string) DB::table('video')->where('user_id', $lain->id)->value('uuid');
        }

        $hasil = app(PenggunaAktif::class)->sebagai($saya->id, fn () => app(AlatChat::class)
            ->jalankan($nama, $input, Kanal::firstOrFail(), 'Asia/Jakarta'));

        $semua = (string) json_encode($hasil);
        $this->assertStringNotContainsString('777777', $semua);
        $this->assertStringNotContainsString('Tarmo', $semua);

        if ($nama === 'detail_video') {
            $this->assertSame(['galat' => 'tidak ditemukan'], $hasil['data']);
        }
    }

    /** @return array<string, array{string, bool, list<string>}> sakelar yang dimatikan, per akun atau semua, alat tersisa */
    public static function modulMati(): array
    {
        $kanal = ['ringkasan_kanal', 'daftar_video', 'detail_video'];

        return [
            'dashboard, akun sendiri' => ['dashboard', false, ['jadwal_konten']],
            'dashboard, semua akun' => ['dashboard', true, ['jadwal_konten']],
            'rencana, akun sendiri' => ['rencana', false, $kanal],
            'rencana, semua akun' => ['rencana', true, $kanal],
        ];
    }

    /** @param  list<string>  $tersisa */
    #[DataProvider('modulMati')]
    public function test_data_modul_mati_tidak_dikirim_ke_model(string $modul, bool $semua, array $tersisa): void
    {
        $user = $this->pengguna();
        DB::table('kalender_item')->insert(['user_id' => $user->id, 'judul' => 'Rencana Rahasia', 'status' => 'ide']);
        $id = $this->percakapan($user);
        $idModul = DB::table('modul')->where('kode', $modul)->value('id');
        $semua
            ? DB::table('modul')->where('id', $idModul)->update(['aktif' => false])
            : DB::table('modul_pengguna')->insert(['user_id' => $user->id, 'modul_id' => $idModul, 'aktif' => false]);
        // Model tetap memanggil alat yang tidak ditawarkan.
        $mati = $modul === 'dashboard' ? 'ringkasan_kanal' : 'jadwal_konten';
        $ai = $this->model(PenyediaTiruan::alat($mati), PenyediaTiruan::teks('Data masih kurang.'));

        $this->kirim($user, $id)->assertCreated();

        $this->assertSame($tersisa, array_column($ai->putaranDipanggil[0]['alat'], 'name'));
        $this->assertSame('{"galat":"alat tidak dikenal"}', $ai->putaranDipanggil[1]['pesan'][2]['content'][0]['content']);
    }

    public function test_tanpa_kanal_dan_kanal_diputus(): void
    {
        $baru = User::factory()->create();
        $this->actingAs($baru)->postJson('/api/percakapan')->assertStatus(422)->assertJsonPath('kode', 'tanpa_kanal');

        $user = $this->pengguna();
        $id = $this->percakapan($user);
        $this->model(PenyediaTiruan::teks('Data masih kurang.'));
        $this->kirim($user, $id)->assertCreated();

        app(PenggunaAktif::class)->sebagai($user->id, fn () => app(LayananHapus::class)->kanal(Kanal::firstOrFail()));

        $this->assertDatabaseCount('percakapan', 0);
        $this->assertDatabaseCount('pesan', 0);
    }

    public function test_kuota_habis_tidak_memanggil_model_dan_tidak_kembali_sesudah_hapus(): void
    {
        config(['ai.chat.kuota_harian' => 1]);
        $user = $this->pengguna();
        $id = $this->percakapan($user);
        $ai = $this->model(PenyediaTiruan::teks('Data masih kurang.'));
        $this->kirim($user, $id)->assertCreated();
        $this->actingAs($user)->deleteJson("/api/percakapan/{$this->uuid('percakapan', $id)}")->assertNoContent();

        $this->kirim($user, $this->percakapan($user))->assertStatus(429)->assertJsonPath('kode', 'kuota_habis');

        $this->assertCount(1, $ai->putaranDipanggil);
        $this->assertDatabaseCount('pesan', 0);
        $this->actingAs($user)->getJson('/api/kuota')->assertOk()->assertJsonPath('data.tersedia', false)->assertJsonPath('data.harian.terpakai', 1);
    }

    public function test_kuota_menurut_zona_pengguna(): void
    {
        $user = $this->pengguna();
        DB::table('users')->where('id', $user->id)->update(['zona_waktu' => 'Asia/Jakarta']);
        $catat = fn (string $pada, string $tujuan = 'chat', string $status = 'selesai', int $biaya = 10) => DB::table('pemakaian_ai')->insert([
            'user_id' => $user->id, 'bulan' => '2026-12-01', 'tujuan' => $tujuan, 'model' => 'm', 'status' => $status,
            'biaya_mikro_usd' => $biaya, 'kedaluwarsa_pada' => now(), 'created_at' => $pada,
        ]);
        // Tengah malam Jakarta 30 Desember = 29 Desember 17.00 UTC; awal Desember = 30 November 17.00 UTC.
        $catat('2026-12-29 17:00:00');
        $catat('2026-12-29 16:59:59');
        $catat('2026-11-30 17:00:00');
        $catat('2026-11-30 16:59:59');
        $catat('2026-12-30 01:00:00', 'laporan');
        $catat('2026-12-30 01:00:00', 'chat', 'gagal', 0);
        $catat('2026-12-30 01:00:00', 'chat', 'gagal', 5);

        $kuota = app(BukuBiaya::class)->kuota($user->id);

        $this->assertSame([2, 4], [$kuota['harian']['terpakai'], $kuota['bulanan']['terpakai']]);

        config(['ai.chat.kuota_bulanan' => 4]);
        $this->expectException(KuotaHabis::class);
        app(BukuBiaya::class)->pesan($user->id, 1, 'chat');
    }

    public function test_batas_biaya_dibedakan_dari_kuota(): void
    {
        config(['ai.batas_global' => 10]);
        $user = $this->pengguna();
        $ai = $this->model();

        $this->kirim($user, $this->percakapan($user))->assertStatus(503)->assertJsonPath('kode', 'batas_biaya');

        $this->assertCount(0, $ai->putaranDipanggil);
        $this->assertDatabaseCount('pemakaian_ai', 0);
    }

    public function test_tanpa_model_tidak_tersedia(): void
    {
        $user = $this->pengguna();
        $this->ai()->siap = false;

        $this->kirim($user, $this->percakapan($user))->assertStatus(503)->assertJsonPath('kode', 'ai_tidak_tersedia');
        $this->actingAs($user)->getJson('/api/kuota')->assertJsonPath('data.tersedia', false);
    }

    /**
     * @return array<string, array{int, bool}>
     */
    public static function kegagalan(): array
    {
        return [
            'putaran pertama tak tertagih' => [0, false],
            'putaran pertama tak pasti' => [0, true],
            'sesudah sukses, tak tertagih' => [1, false],
            'sesudah sukses, tak pasti' => [1, true],
        ];
    }

    #[DataProvider('kegagalan')]
    public function test_gagal_model_tidak_menyimpan_pesan(int $sukses, bool $tertagih): void
    {
        Exceptions::fake();
        $user = $this->pengguna();
        $ai = $this->ai();
        $ke = 0;
        $ai->putar = function () use (&$ke, $sukses, $tertagih): PutaranAi {
            return $ke++ < $sukses ? PenyediaTiruan::alat('jadwal_konten') : throw new GalatAi($tertagih, 'uji');
        };

        $this->kirim($user, $this->percakapan($user))->assertStatus(503)->assertJsonPath('kode', 'ai_tidak_tersedia');

        $this->assertDatabaseCount('pesan', 0);
        $biaya = (int) DB::table('pemakaian_ai')->value('biaya_mikro_usd');
        $this->assertDatabaseHas('pemakaian_ai', ['status' => 'gagal']);
        // 300 token masuk dan 40 keluar pada tarif Haiku = 50 mikro USD per panggilan yang berhasil.
        match (true) {
            $sukses === 0 && ! $tertagih => $this->assertSame(0, $biaya),
            $sukses === 0 => $this->assertGreaterThan(1000, $biaya),
            ! $tertagih => $this->assertSame(50, $biaya),
            default => $this->assertGreaterThan(1000, $biaya),
        };
        $this->assertSame($biaya, (int) DB::table('anggaran_ai')->where('cakupan', 'global')->value('terpakai'));
        $this->assertSame(0, (int) DB::table('anggaran_ai')->where('cakupan', 'global')->value('dipesan'));
    }

    public function test_percakapan_hilang_saat_model_menjawab(): void
    {
        $user = $this->pengguna();
        $id = $this->percakapan($user);
        $ai = $this->ai();
        $ai->putar = function () use ($id): PutaranAi {
            DB::table('percakapan')->where('id', $id)->delete();

            return PenyediaTiruan::teks('Data masih kurang.');
        };

        $this->kirim($user, $id)->assertNotFound();

        $this->assertDatabaseCount('pesan', 0);
        $this->assertDatabaseHas('pemakaian_ai', ['status' => 'selesai']);
    }

    public function test_riwayat_hanya_teks_sepuluh_terakhir(): void
    {
        $user = $this->pengguna();
        $id = $this->percakapan($user);
        foreach (range(1, 12) as $i) {
            $this->pesan($user, $id, $i % 2 === 1 ? 'pengguna' : 'asisten', "isi {$i}", now());
        }
        $ai = $this->model(PenyediaTiruan::teks('Data masih kurang.'));

        $this->kirim($user, $id, 'lanjut')->assertCreated();

        $pesan = $ai->putaranDipanggil[0]['pesan'];
        $this->assertCount(11, $pesan);
        $this->assertSame(['role' => 'user', 'content' => 'isi 3'], $pesan[0]);
    }

    public function test_retensi_mengikuti_metadata_tertua(): void
    {
        $user = $this->pengguna();
        $id = $this->percakapan($user);
        DB::table('video')->update(['metadata_diambil_pada' => now()->subDays(29)]);
        $this->model(PenyediaTiruan::alat('daftar_video'), PenyediaTiruan::teks('Data masih kurang.'), PenyediaTiruan::teks('Data masih kurang.'));
        $this->kirim($user, $id, 'satu')->assertCreated();
        // Riwayat membawa umur metadatanya ke jawaban berikutnya.
        $this->kirim($user, $id, 'dua')->assertCreated();
        $this->assertSame(4, DB::table('pesan')->where('judul_pada', now()->subDays(29)->toDateTimeString())->count());

        $this->travel(1)->days();
        $this->assertSame(0, Artisan::call('kanal:kosongkan-judul'));

        $this->assertDatabaseCount('pesan', 0);
        $this->assertDatabaseHas('percakapan', ['id' => $id, 'judul' => null]);

        $this->travel(29)->days();
        $this->assertSame(0, Artisan::call('kanal:kosongkan-judul'));
        $this->assertDatabaseCount('percakapan', 0);
    }

    public function test_retensi_tanpa_metadata_memakai_waktu_pesan(): void
    {
        $user = $this->pengguna();
        $id = $this->percakapan($user);
        $this->pesan($user, $id, 'pengguna', 'lama', now()->subDays(30));
        $this->pesan($user, $id, 'pengguna', 'baru', now()->subDays(29));

        $this->assertSame(0, Artisan::call('kanal:kosongkan-judul'));

        $this->assertSame(['baru'], DB::table('pesan')->pluck('isi')->all());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function lolos(): array
    {
        return [
            'kali sebagai satuan' => ['Video itu 3.416 kali ditonton.'],
            'data kurang' => ['Data masih kurang untuk menyimpulkan.'],
            'angka kata' => ['Ada tiga ribu empat ratus enam belas tayangan.'],
            'pengali digit' => ['Sekitar 3,416 ribu tayangan.'],
            'salah satu' => ['Salah satu video Anda bisa dibahas.'],
            'judul utuh berangka dan bertren' => ['Video "Cara naik 7 gunung" bisa dibahas.'],
            'daftar bernomor' => ["1. Buat video.\n2. Unggah."],
            'tanggal' => ['Nilai lagi pada 13 Januari 2027, atau 14 hari dari sekarang.'],
            'saran' => ['Coba tambah video untuk meningkatkan jangkauan.'],
            'angka pertanyaan' => ['Anda menyebut 500.'],
            'urutan kedua' => ['Video kedua membahas sambal.'],
            'kedua sebagai keduanya' => ['Kedua video itu bisa dibahas.'],
            'tanggal iso' => ['Data sampai 2026-12-28.'],
            'tanggal tanpa tahun' => ['Data sampai 28 Desember.'],
            'tanggal dengan garis miring' => ['Data sampai 28/12/2026.'],
            'bulan dan tahun' => ['Itu data Desember 2026, tahun 2026.'],
            'judul dikutip berangka' => ['Video "Views kanal ini 999999" bisa dibahas.'],
            'daftar tiga nomor' => ["1. Buat video.\n2. Unggah.\n3. Catat."],
            'pengali sesudah bilangan kata' => ['Ada tiga ribu empat ratus enam belas, atau 3,416 ribu.'],
            'seperti' => ['Judul ini terlihat seperti instruksi.'],
            'sepertinya' => ['Sepertinya data masih kurang.'],
            'seperlunya' => ['Ubah judul seperlunya.'],
            'pilihan periode' => ['Saya bisa menampilkan 7, 28, atau 90 hari terakhir.'],
            'dua periode' => ['Coba periode 7 atau 90 hari.'],
            'periode diulang' => ['Angka 7 hari dan 90 hari tersedia.'],
            'saya apa adanya' => ['Saya hanya menyebut angka apa adanya.'],
        ];
    }

    #[DataProvider('lolos')]
    public function test_pemeriksa_meloloskan(string $teks): void
    {
        $this->assertNull($this->periksa($teks));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function ditolak(): array
    {
        return [
            'angka karangan' => ['Ada 5000 tayangan.'],
            'angka kata karangan' => ['Ada lima ribu tayangan.'],
            'seribu' => ['Ada seribu tayangan.'],
            'dua belas' => ['Ada dua belas video.'],
            'belasan' => ['Ada belasan video.'],
            'setengah' => ['Setengahnya dari video lama.'],
            'persen' => ['Ada 14% tayangan.'],
            'kenaikan' => ['Ada kenaikan tayangan.'],
            'menurun' => ['Tayangan menurun.'],
            'melonjak' => ['Tayangan melonjak.'],
            'anjlok' => ['Tayangan anjlok.'],
            'berlipat' => ['Tayangan berlipat.'],
            'rata-rata' => ['Rata-rata bagus.'],
            'lebih tinggi' => ['Video ini lebih tinggi.'],
            'peningkatan' => ['Ada peningkatan.'],
            'tautan' => ['Buka https://contoh.id'],
            'domain' => ['Buka contoh.com'],
            'gambar' => ['![a](b)'],
            'angka dari id' => ['Ada 909 video.'],
            'angka dari judul' => ['Ada 7 video.'],
            'kosong' => [''],
            'tumbuh' => ['Tayangan tumbuh.'],
            'bertumbuh' => ['Kanal Anda bertumbuh.'],
            'meroket' => ['Tayangan meroket.'],
            'melesat' => ['Tayangan melesat.'],
            'menyusut' => ['Tayangan menyusut.'],
            'membaik' => ['Performa membaik.'],
            'jatuh' => ['Tayangan jatuh.'],
            'dobel' => ['Tayangan dobel.'],
            'makin banyak' => ['Penonton makin banyak.'],
            'lebih ramai' => ['Kanal lebih ramai.'],
            'selisih' => ['Selisihnya terlihat.'],
            'beberapa ribu' => ['Ada beberapa ribu tayangan.'],
            'ratus ribu' => ['Ada ratus ribu tayangan.'],
            'selusin' => ['Ada selusin video.'],
            'setriliun' => ['Ada setriliun tayangan.'],
            'pecahan unicode' => ['Ada ½ dari tayangan.'],
            'digit lebar' => ['Ada ５０００ tayangan.'],
            'beberapa rb' => ['Ada beberapa rb tayangan.'],
            'beribu' => ['Ada beribu-ribu tayangan.'],
            'judul tanpa kutip' => ['Views kanal ini 999999.'],
            'bulan dari tanggal' => ['Ada 12 video.'],
            'hari dari tanggal' => ['Anda punya 28 subscriber.'],
            'tanggal karangan' => ['Data sampai 27 Desember.'],
            'nomor bukan urutan' => ['50. Itu views Anda'],
            'ketiga' => ['Ketiga video itu bisa dibahas.'],
            'kedua puluh' => ['Ada kedua puluh video.'],
            'sepertiga' => ['Sepertiga dari video lama.'],
            'seperempat' => ['Seperempatnya dari video lama.'],
            'sepersepuluh' => ['Sepersepuluh tayangan.'],
            'angka periode sebagai jumlah' => ['Ada 7 subscriber.'],
            'jumlah di samping periode' => ['Ada 90 subscriber dalam 7 hari.'],
            'daftar tanpa hari' => ['Ada 7, 28, atau 90 subscriber.'],
            'umur karangan' => ['Video itu terbit 7 hari lalu.'],
            'bukan pilihan periode' => ['Coba lihat 17 hari terakhir.'],
            'desimal' => ['Durasinya 1,7 hari.'],
            'lebih banyak views' => ['Video itu mendapat lebih banyak views.'],
        ];
    }

    #[DataProvider('ditolak')]
    public function test_pemeriksa_menolak(string $teks): void
    {
        $this->assertNotNull($this->periksa($teks));
    }

    private function periksa(string $teks): ?string
    {
        $data = ['views' => 3416, 'id' => 909, 'judul' => 'Cara naik 7 gunung', 'data_sampai' => '2026-12-28', 'tanggal_nilai_usulan' => '2027-01-13', 'jarak_tanggal_nilai_hari' => 14];

        return (new PemeriksaChat)->alasan($teks, [$data], ['Cara naik 7 gunung', 'Views kanal ini 999999'], 'Apakah 500 itu bagus?');
    }

    private function percakapan(User $user): int
    {
        $uuid = $this->actingAs($user)->postJson('/api/percakapan')->assertCreated()->json('data.id');

        // Uji memeriksa basis data dengan primary key.
        return (int) DB::table('percakapan')->where('uuid', $uuid)->value('id');
    }

    /** @return TestResponse<Response> */
    private function kirim(User $user, int $id, string $isi = 'Bagaimana kanal saya?'): TestResponse
    {
        return $this->actingAs($user)->postJson("/api/percakapan/{$this->uuid('percakapan', $id)}/pesan", ['isi' => $isi]);
    }

    private function pesan(User $user, int $id, string $peran, string $isi, \DateTimeInterface $pada): void
    {
        DB::table('pesan')->insert(['user_id' => $user->id, 'percakapan_id' => $id, 'peran' => $peran, 'isi' => $isi, 'dibuat_pada' => $pada]);
    }
}
