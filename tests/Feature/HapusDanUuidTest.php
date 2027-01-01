<?php

namespace Tests\Feature;

use App\Http\Controllers\Laporan\Helper\LayananNotifikasi;
use App\Http\Controllers\Tanya\Helper\AlatChat;
use App\Http\Controllers\Umum\Helper\LayananHapus;
use App\Isolasi\PenggunaAktif;
use App\Models\Akun\User;
use App\Models\Kanal\Kanal;
use App\Models\Laporan\Notifikasi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Tanpa foreign key: tiap jalur hapus tidak boleh meninggalkan yatim, dan primary id tidak keluar. */
class HapusDanUuidTest extends TestCase
{
    use RefreshDatabase;

    /** tabel anak, kolom penunjuk, tabel induk */
    private const RELASI = [
        ['video', 'kanal_id', 'kanal'], ['statistik_kanal_harian', 'kanal_id', 'kanal'], ['ringkasan_periode', 'kanal_id', 'kanal'],
        ['rekam_jalan', 'kanal_id', 'kanal'], ['notifikasi', 'kanal_id', 'kanal'], ['laporan_mingguan', 'kanal_id', 'kanal'],
        ['percakapan', 'kanal_id', 'kanal'], ['pesan', 'percakapan_id', 'percakapan'], ['statistik_video_harian', 'video_id', 'video'],
        ['ringkasan_video', 'video_id', 'video'], ['kalender_item', 'video_id', 'video'],
        ['tahap_persiapan', 'kalender_item_id', 'kalender_item'], ['draf_episode', 'kalender_item_id', 'kalender_item'],
        ['modul', 'butuh_id', 'modul'], ['menu', 'induk_id', 'menu'], ['menu', 'modul_id', 'modul'],
        ['modul_pengguna', 'modul_id', 'modul'],
    ];

    private const BERPEMILIK = [
        'kanal', 'video', 'statistik_kanal_harian', 'statistik_video_harian', 'ringkasan_periode', 'ringkasan_video',
        'rekam_jalan', 'laporan_mingguan', 'notifikasi', 'percakapan', 'pesan', 'kalender_item', 'tahap_persiapan',
        'draf_episode', 'ide', 'rencana_mingguan', 'pengaturan', 'susunan_widget', 'anggaran_ai', 'pemakaian_ai',
        'modul_pengguna',
    ];

    /** Kolom berakhiran _id yang bukan penunjuk ke tabel lain => alasan. */
    private const BUKAN_RELASI = [
        'kanal.youtube_channel_id' => 'id milik YouTube',
        'video.youtube_video_id' => 'id milik YouTube',
    ];

    /** Daftar di atas dicocokkan dengan katalog: tabel atau kolom baru yang belum didaftarkan membuat uji gagal. */
    public function test_daftar_tabel_dan_relasi_sesuai_katalog(): void
    {
        $kolom = DB::table('information_schema.columns')
            ->whereRaw('table_schema = current_schema()')
            ->whereNotIn('table_name', KatalogDbTest::TABEL_LARAVEL)
            ->get(['table_name as tabel', 'column_name as kolom']);

        $berpemilik = [];
        $penunjuk = [];

        foreach ($kolom as $k) {
            if ($k->kolom === 'user_id') {
                $berpemilik[] = $k->tabel;
            } elseif (str_ends_with($k->kolom, '_id')) {
                $penunjuk[] = "{$k->tabel}.{$k->kolom}";
            }
        }

        $this->assertEqualsCanonicalizing($berpemilik, self::BERPEMILIK, 'Tabel ber-user_id: daftarkan di BERPEMILIK dan LayananHapus.');
        $this->assertEqualsCanonicalizing(
            $penunjuk,
            [...array_map(fn (array $r) => "{$r[0]}.{$r[1]}", self::RELASI), ...array_keys(self::BUKAN_RELASI)],
            'Kolom _id: daftarkan di RELASI, atau di BUKAN_RELASI dengan alasan.',
        );
    }

    /** @return array<string, array{string, list<string>}> jalur => tabel milik akun yang harus kosong sesudahnya */
    public static function jalur(): array
    {
        $kanal = [
            'kanal', 'video', 'statistik_kanal_harian', 'statistik_video_harian', 'ringkasan_periode', 'ringkasan_video',
            'rekam_jalan', 'laporan_mingguan', 'percakapan', 'pesan',
        ];

        return [
            'putus kanal' => ['kanal', $kanal],
            'kanal kedaluwarsa' => ['kedaluwarsa', $kanal],
            'hapus akun' => ['akun', self::BERPEMILIK],
            'video hilang' => ['video', ['video', 'statistik_video_harian', 'ringkasan_video']],
            'percakapan' => ['percakapan', ['percakapan', 'pesan']],
            'percakapan lama' => ['retensi', ['percakapan', 'pesan']],
            'item kalender' => ['item', ['kalender_item', 'tahap_persiapan', 'draf_episode']],
        ];
    }

    /** @param  list<string>  $kosong */
    #[DataProvider('jalur')]
    public function test_jalur_hapus_tanpa_yatim_dan_tidak_menyentuh_akun_lain(string $jalur, array $kosong): void
    {
        [$a, $b] = [$this->akunLengkap(), $this->akunLengkap()];
        $sebelum = $this->jumlah($b);
        $hapus = app(LayananHapus::class);

        // Tanpa baris contoh, pemeriksaan sesudah hapus lulus dengan sendirinya.
        $this->assertNotContains(0, $sebelum, 'akunLengkap belum mengisi: '.implode(', ', array_keys($sebelum, 0, true)));
        foreach (self::RELASI as [$anak, $kolom]) {
            $this->assertTrue(DB::table($anak)->whereNotNull($kolom)->exists(), "akunLengkap belum mengisi {$anak}.{$kolom}");
        }

        // Pengguna aktif = A; perintah terjadwal menyetel penggunanya sendiri.
        $this->actingAs($a);

        match ($jalur) {
            'kanal' => $hapus->kanal(Kanal::firstOrFail()),
            'kedaluwarsa' => $this->kedaluwarsa($a),
            'akun' => $hapus->akun($a),
            'video' => DB::transaction(fn () => $hapus->videoHilang(Kanal::firstOrFail(), [])),
            'percakapan' => $hapus->percakapan($this->idMilik('percakapan', $a)),
            'retensi' => $this->retensi($a),
            default => $hapus->item($this->idMilik('kalender_item', $a)),
        };

        foreach ($kosong as $tabel) {
            $this->assertSame(0, DB::table($tabel)->where('user_id', $a->id)->count(), $tabel);
        }

        $this->assertSame($sebelum, $this->jumlah($b));
        $this->assertTanpaYatim();

        if ($jalur === 'akun') {
            $this->assertDatabaseMissing('users', ['id' => $a->id]);
            // Catatan pemakaian tetap, tanpa identitas.
            $this->assertSame(1, DB::table('pemakaian_ai')->whereNull('user_id')->count());
        }
    }

    public function test_layanan_hapus_atas_milik_akun_lain_tidak_berbuat_apa_pun(): void
    {
        [$a, $b] = [$this->akunLengkap(), $this->akunLengkap()];
        $sebelum = $this->jumlah($b);
        $hapus = app(LayananHapus::class);
        $kanalB = Kanal::withoutGlobalScope('pengguna')->findOrFail($this->idMilik('kanal', $b));

        app(PenggunaAktif::class)->sebagai($a->id, function () use ($hapus, $kanalB, $b): void {
            $this->assertFalse($hapus->kanal($kanalB));
            $hapus->percakapan($this->idMilik('percakapan', $b));
            $hapus->item($this->idMilik('kalender_item', $b));
            DB::transaction(fn () => $hapus->videoHilang($kanalB, []));
        });

        $this->assertSame($sebelum, $this->jumlah($b));
    }

    public function test_notifikasi_untuk_induk_yang_sudah_hilang_tidak_ditulis(): void
    {
        [$a, $b] = [$this->akunLengkap(), $this->akunLengkap()];
        $notifikasi = app(LayananNotifikasi::class);
        $buat = fn (int $userId, ?int $kanalId) => app(PenggunaAktif::class)->sebagai(
            $userId,
            fn () => $notifikasi->buat(Notifikasi::TONGGAK_SUBSCRIBER, 'baru', ['jumlah' => 100], $kanalId),
        );

        $this->assertFalse($buat($a->id, $this->idMilik('kanal', $b)));
        app(LayananHapus::class)->akun($a);
        $this->assertFalse($buat($a->id, null));
        $this->assertSame(0, DB::table('notifikasi')->where('user_id', $a->id)->count());
    }

    public function test_id_angka_ditolak_di_semua_rute(): void
    {
        $a = $this->akunLengkap();
        $this->actingAs($a);
        $k = $this->idMilik('kalender_item', $a);

        foreach ([
            ['GET', '/api/kanal/'.$this->idMilik('kanal', $a).'/ringkasan'],
            ['GET', '/api/kanal/'.$this->idMilik('kanal', $a).'/video'],
            ['DELETE', '/api/kanal/'.$this->idMilik('kanal', $a)],
            ['POST', '/api/notifikasi/'.$this->idMilik('notifikasi', $a).'/baca'],
            ['GET', "/api/kalender/{$k}"], ['PATCH', "/api/kalender/{$k}"], ['DELETE', "/api/kalender/{$k}"],
            ['GET', "/api/kalender/{$k}/tahap"], ['POST', "/api/kalender/{$k}/tahap"], ['PATCH', "/api/kalender/{$k}/tahap/riset"],
            ['GET', "/api/kalender/{$k}/angka"], ['GET', "/api/kalender/{$k}/draf"],
            ['POST', "/api/kalender/{$k}/draf/paket"], ['PUT', "/api/kalender/{$k}/draf/paket"],
            ['PATCH', '/api/ide/'.$this->idMilik('ide', $a)], ['DELETE', '/api/ide/'.$this->idMilik('ide', $a)],
            ['POST', '/api/ide/'.$this->idMilik('ide', $a).'/jadikan-episode'],
            ['POST', '/api/rencana/'.$this->idMilik('rencana_mingguan', $a).'/setujui'],
            ['DELETE', '/api/percakapan/'.$this->idMilik('percakapan', $a)],
            ['GET', '/api/percakapan/'.$this->idMilik('percakapan', $a).'/pesan'],
            ['POST', '/api/percakapan/'.$this->idMilik('percakapan', $a).'/pesan'],
        ] as [$metode, $alamat]) {
            $this->json($metode, $alamat)->assertNotFound();
        }

        $this->assertDatabaseCount('kanal', 1);
    }

    public function test_tidak_ada_primary_id_di_jawaban_api_dan_alat_chat(): void
    {
        $a = $this->akunLengkap();
        $this->actingAs($a);
        $kanal = $this->uuid('kanal', $this->idMilik('kanal', $a));
        $item = $this->uuid('kalender_item', $this->idMilik('kalender_item', $a));
        $percakapan = $this->uuid('percakapan', $this->idMilik('percakapan', $a));

        $this->withoutExceptionHandling();
        foreach ([
            '/api/saya', '/api/kanal', "/api/kanal/{$kanal}/video", '/api/laporan', '/api/notifikasi', '/api/kalender',
            "/api/kalender/{$item}", '/api/kalender/bulan?bulan=2027-01', "/api/kalender/{$item}/angka", '/api/ide',
            '/api/rencana', '/api/percakapan', "/api/percakapan/{$percakapan}/pesan",
        ] as $alamat) {
            $this->assertIdUuid($this->getJson($alamat)->assertOk()->json('data'), $alamat);
        }

        $data = $this->getJson('/api/notifikasi')->json('data.items.*.data');
        $this->assertContains($this->uuid('ide', $this->idMilik('ide', $a)), array_column($data, 'ide_id'));
        $this->assertContains($item, array_column($data, 'kalender_item_id'));

        $video = $this->uuid('video', $this->idMilik('video', $a));
        $alat = fn (string $nama, array $isian) => app(PenggunaAktif::class)->sebagai(
            $a->id,
            fn () => app(AlatChat::class)->jalankan($nama, $isian, Kanal::firstOrFail(), 'Asia/Jakarta')['data'],
        );
        $this->assertIdUuid($alat('daftar_video', []), 'daftar_video');
        $this->assertSame($video, $alat('detail_video', ['id' => $video])['id']);
        $this->assertSame(['galat' => 'tidak ditemukan'], $alat('detail_video', ['id' => $this->idMilik('video', $a)]));
    }

    public function test_rujukan_notifikasi_yang_sudah_dihapus_menjadi_null(): void
    {
        $a = $this->akunLengkap();
        DB::table('ide')->where('user_id', $a->id)->delete();

        $data = $this->actingAs($a)->getJson('/api/notifikasi')->assertOk()->json('data.items.*.data');

        $this->assertSame([null], array_column($data, 'ide_id'));
    }

    /** Semua kunci id (juga di dalam data dan usulan) berisi uuid atau null. */
    private function assertIdUuid(mixed $data, string $asal): void
    {
        $this->assertIsArray($data, $asal);

        foreach ($data as $kunci => $nilai) {
            if (is_string($kunci) && ($kunci === 'id' || str_ends_with($kunci, '_id')) && $nilai !== null) {
                $this->assertIsString($nilai, "{$asal}: {$kunci}");
                $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[0-9a-f]{4}-[0-9a-f]{12}$/', $nilai, "{$asal}: {$kunci}");
            } elseif (is_array($nilai)) {
                $this->assertIdUuid($nilai, $asal);
            }
        }
    }

    private function kedaluwarsa(User $user): void
    {
        DB::table('kanal')->where('user_id', $user->id)->update(['status' => 'terputus', 'terputus_pada' => now()->subDays(8)]);
        $this->assertSame(0, Artisan::call('kanal:hapus-kedaluwarsa'));
    }

    private function retensi(User $user): void
    {
        DB::table('percakapan')->where('user_id', $user->id)->update(['diperbarui_pada' => now()->subDays(31)]);
        $this->assertSame(0, Artisan::call('kanal:kosongkan-judul'));
    }

    private function idMilik(string $tabel, User $user): int
    {
        return (int) DB::table($tabel)->where('user_id', $user->id)->min('id');
    }

    /** @return array<string, int> */
    private function jumlah(User $user): array
    {
        return array_combine(self::BERPEMILIK, array_map(
            fn (string $t) => DB::table($t)->where('user_id', $user->id)->count(),
            self::BERPEMILIK,
        ));
    }

    private function assertTanpaYatim(): void
    {
        foreach (self::RELASI as [$anak, $kolom, $induk]) {
            $yatim = DB::table($anak)->whereNotNull($kolom)->whereNotExists(
                fn ($k) => $k->from("{$induk} as induk")->whereColumn('induk.id', "{$anak}.{$kolom}"),
            )->count();
            $this->assertSame(0, $yatim, "{$anak}.{$kolom}");
        }

        foreach (self::BERPEMILIK as $tabel) {
            $yatim = DB::table($tabel)->whereNotNull('user_id')->whereNotIn('user_id', DB::table('users')->select('id'))->count();
            $this->assertSame(0, $yatim, "{$tabel}.user_id");
        }
    }

    /** Satu akun dengan satu baris di tiap tabel miliknya. */
    private function akunLengkap(): User
    {
        $user = User::factory()->create()->refresh();
        $u = ['user_id' => $user->id];
        $kanal = DB::table('kanal')->insertGetId($u + ['youtube_channel_id' => "UC{$user->id}", 'status' => 'aktif']);
        $k = $u + ['kanal_id' => $kanal];
        $video = DB::table('video')->insertGetId($k + ['youtube_video_id' => "v{$user->id}", 'judul' => 'Video', 'terbit_pada' => '2026-12-02 03:00:00']);
        DB::table('statistik_kanal_harian')->insert($k + ['tanggal' => '2026-12-28', 'views' => 1, 'diambil_pada' => now()]);
        DB::table('statistik_video_harian')->insert($u + ['video_id' => $video, 'tanggal' => '2026-12-28', 'diambil_pada' => now()]);
        DB::table('ringkasan_periode')->insert($k + ['periode' => 28, 'sampai_tanggal' => '2026-12-28', 'diambil_pada' => now()]);
        DB::table('ringkasan_video')->insert($u + ['video_id' => $video, 'periode' => 28, 'sampai_tanggal' => '2026-12-28', 'diambil_pada' => now()]);
        DB::table('rekam_jalan')->insert($k + ['tanggal_target' => '2026-12-28', 'status' => 'sukses', 'mulai_pada' => now()]);
        $laporan = DB::table('laporan_mingguan')->insertGetId($k + [
            'minggu' => '2026-12-21', 'sampai' => '2026-12-27', 'dibuat_pada' => now(),
            'angka' => json_encode(['minggu_ini' => [], 'minggu_lalu' => null, 'video' => [$video]]),
        ]);
        $percakapan = DB::table('percakapan')->insertGetId($k + ['dibuat_pada' => now(), 'diperbarui_pada' => now()]);
        DB::table('pesan')->insert($u + ['percakapan_id' => $percakapan, 'peran' => 'pengguna', 'isi' => 'x', 'ditolak' => false, 'dibuat_pada' => now()]);
        $item = DB::table('kalender_item')->insertGetId($u + [
            'judul' => 'Ep', 'status' => 'terbit', 'jadwal_pada' => '2027-01-05', 'terbit_pada' => '2027-01-05', 'video_id' => $video,
        ]);
        DB::table('tahap_persiapan')->insert($u + ['kalender_item_id' => $item, 'tahap' => 'klip', 'tenggat' => '2027-01-06', 'daftar_periksa' => '[]']);
        DB::table('draf_episode')->insert($u + [
            'kalender_item_id' => $item, 'jenis' => 'kerangka', 'bahan' => '{}', 'isi' => '{}', 'angka_dicek' => '[]', 'dibuat_pada' => now(),
        ]);
        $ide = DB::table('ide')->insertGetId($u + ['judul' => 'Ide', 'disentuh_pada' => now()]);
        DB::table('rencana_mingguan')->insert($u + [
            'minggu' => '2027-01-04',
            'usulan' => json_encode([['tanggal' => '2027-01-05', 'judul' => 'Ide', 'ide_id' => $ide, 'asal' => 'ide', 'alasan' => null]]),
        ]);

        foreach ([
            ['laporan_siap', ['laporan_id' => $laporan, 'minggu' => '2026-12-21'], $kanal],
            ['jadwal_dekat', ['kalender_item_id' => $item, 'judul' => 'Ep'], null],
            ['ide_lama', ['ide_id' => $ide, 'judul' => 'Ide', 'hari' => 31], null],
        ] as [$jenis, $data, $kanalId]) {
            DB::table('notifikasi')->insert($u + [
                'kanal_id' => $kanalId, 'jenis' => $jenis, 'data' => json_encode($data), 'kunci_dedup' => $jenis, 'dibuat_pada' => now(),
            ]);
        }

        DB::table('pengaturan')->insert($u);
        DB::table('susunan_widget')->insert($u + ['isi' => '[]']);
        DB::table('modul_pengguna')->insert($u + ['modul_id' => DB::table('modul')->where('kode', 'tanya')->value('id'), 'aktif' => true]);
        DB::table('anggaran_ai')->insert($u + ['cakupan' => 'pengguna', 'bulan' => '2026-12-01']);
        DB::table('pemakaian_ai')->insert($u + [
            'bulan' => '2026-12-01', 'tujuan' => 'chat', 'model' => 'm', 'biaya_mikro_usd' => 1, 'status' => 'selesai',
            'created_at' => now(), 'updated_at' => now(), 'kedaluwarsa_pada' => now(),
        ]);

        return $user;
    }
}
