<?php

namespace Tests\Feature;

use App\Isolasi\PenggunaAktif;
use App\Models\Akun\User;
use App\Models\Kanal\Kanal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DataKanalTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Kanal $kanal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->kanal = $this->kanalMilik($this->user);
    }

    public function test_ringkasan_meneruskan_angka_sumber_tanpa_menjumlahkan(): void
    {
        $this->harian('2026-11-30', ['views' => 3, 'menit_ditonton' => 1]);
        $this->harian('2026-12-01', ['views' => 10, 'menit_ditonton' => 4, 'sub_masuk' => 3, 'sub_keluar' => 1]);
        $this->harian('2026-12-27', ['views' => 0, 'menit_ditonton' => null, 'sub_masuk' => 0]);
        $this->harian('2026-12-28', ['views' => 5, 'menit_ditonton' => 2, 'sub_total' => 900]);
        // Hanya potret total subscriber: bukan hari berdata.
        $this->harian('2026-12-30', ['sub_total' => 1234]);
        // Angka agregat sengaja tidak sama dengan jumlah harian.
        $this->agregat(28, '2026-12-28', ['views' => 999, 'menit_ditonton' => null, 'sub_masuk' => 0, 'sub_keluar' => 2]);
        $this->agregat(28, '2026-12-20', ['views' => 1]);

        $this->ambil('ringkasan')->assertOk()->assertExactJson([
            'data' => [
                'periode' => 28,
                'sampai_tanggal' => '2026-12-28',
                'agregat' => ['views' => 999, 'menit_ditonton' => null, 'sub_masuk' => 0, 'sub_keluar' => 2],
                'sub_total' => ['nilai' => 1234, 'tanggal' => '2026-12-30'],
                'harian' => [
                    ['tanggal' => '2026-12-01', 'views' => 10, 'menit_ditonton' => 4, 'sub_masuk' => 3, 'sub_keluar' => 1],
                    ['tanggal' => '2026-12-27', 'views' => 0, 'menit_ditonton' => null, 'sub_masuk' => 0, 'sub_keluar' => null],
                    ['tanggal' => '2026-12-28', 'views' => 5, 'menit_ditonton' => 2, 'sub_masuk' => null, 'sub_keluar' => null],
                ],
            ],
            'meta' => ['data_sampai' => '2026-12-28', 'kecukupan' => 'cukup'],
        ]);

        // Periode tanpa baris agregat: null, bukan hasil hitungan.
        $this->ambil('ringkasan?periode=7')
            ->assertJsonPath('data.agregat', null)
            ->assertJsonPath('data.harian.0.tanggal', '2026-12-27');
    }

    public function test_tipis_bila_tayangan_pertama_sesudah_awal_periode(): void
    {
        // Awal periode 7 hari adalah 2026-12-22.
        $this->harian('2026-12-21', ['views' => 0]);
        $this->harian('2026-12-23', ['views' => 4]);
        $this->harian('2026-12-28', ['views' => 5]);

        $this->ambil('ringkasan?periode=7')->assertJsonPath('meta.kecukupan', 'tipis');

        // Tepat di awal periode: cukup.
        $this->harian('2026-12-22', ['views' => 1]);
        $this->ambil('ringkasan?periode=7')->assertJsonPath('meta.kecukupan', 'cukup');
    }

    public function test_tanpa_data_berlabel_kosong(): void
    {
        $this->ambil('ringkasan')->assertOk()->assertExactJson([
            'data' => ['periode' => 28, 'sampai_tanggal' => null, 'agregat' => null, 'sub_total' => null, 'harian' => []],
            'meta' => ['data_sampai' => null, 'kecukupan' => 'kosong'],
        ]);
        $this->ambil('video')->assertOk()->assertExactJson([
            'data' => ['items' => [], 'halaman' => 1, 'total_halaman' => 0, 'total' => 0],
            'meta' => ['data_sampai' => null, 'kecukupan' => 'kosong'],
        ]);
    }

    public function test_video_tanpa_angka_tampil_kosong_dan_tanggal_lain_tidak_dicampur(): void
    {
        $this->harian('2026-12-28', ['views' => 5]);
        $tanpa = $this->video('tanpa', ['judul' => null]);
        $basi = $this->video('basi', ['terbit_pada' => '2026-12-01 05:00:00', 'durasi' => 61]);
        $this->angkaVideo($basi, ['sampai_tanggal' => '2026-12-20', 'views' => 50]);

        $this->ambil('video')->assertOk()->assertExactJson([
            'data' => [
                'items' => [
                    [
                        'id' => $this->uuid('video', $basi), 'judul' => 'basi', 'thumbnail' => null,
                        'tautan' => 'https://www.youtube.com/watch?v=basi', 'terbit_pada' => '2026-12-01T05:00:00+00:00', 'durasi' => 61,
                        'views' => null, 'menit_ditonton' => null, 'sub_masuk' => null,
                    ],
                    [
                        'id' => $this->uuid('video', $tanpa), 'judul' => null, 'thumbnail' => null,
                        'tautan' => 'https://www.youtube.com/watch?v=tanpa', 'terbit_pada' => null, 'durasi' => null,
                        'views' => null, 'menit_ditonton' => null, 'sub_masuk' => null,
                    ],
                ],
                'halaman' => 1,
                'total_halaman' => 1,
                'total' => 2,
            ],
            'meta' => ['data_sampai' => '2026-12-28', 'kecukupan' => 'cukup'],
        ]);
    }

    public function test_urutan_menurun_dengan_yang_kosong_di_akhir(): void
    {
        $this->harian('2026-12-28', ['views' => 5]);
        $a = $this->video('a', ['terbit_pada' => '2026-12-03 00:00:00']);
        $b = $this->video('b', ['terbit_pada' => null]);
        $c = $this->video('c', ['terbit_pada' => '2026-12-02 00:00:00']);
        $this->angkaVideo($a, ['views' => 1, 'menit_ditonton' => 9, 'sub_masuk' => null]);
        $this->angkaVideo($b, ['views' => 8, 'menit_ditonton' => null, 'sub_masuk' => 0]);
        $this->angkaVideo($c, ['views' => null, 'menit_ditonton' => 3, 'sub_masuk' => 2]);
        // Periode lain tidak ikut terbawa.
        $this->angkaVideo($c, ['periode' => 7, 'views' => 100]);

        foreach ([
            '' => [$b, $a, $c],
            '&urut=views' => [$b, $a, $c],
            '&urut=menit_ditonton' => [$a, $c, $b],
            '&urut=sub_masuk' => [$c, $b, $a],
            '&urut=terbit_pada' => [$a, $c, $b],
        ] as $isian => $urutan) {
            $items = $this->ambil('video?periode=28'.$isian)->assertOk()->json('data.items');
            $this->assertSame(array_map(fn (int $id) => $this->uuid('video', $id), $urutan), array_column($items, 'id'), $isian);
        }
    }

    public function test_dua_puluh_lima_video_per_halaman(): void
    {
        foreach (range(1, 26) as $ke) {
            $this->video("v{$ke}");
        }

        $this->ambil('video')->assertJsonCount(25, 'data.items')->assertJsonPath('data.total_halaman', 2);
        $this->ambil('video?halaman=2')->assertJsonCount(1, 'data.items')->assertJsonPath('data.total', 26);
        $this->ambil('video?halaman=3')->assertOk()->assertJsonCount(0, 'data.items');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function isianDitolak(): array
    {
        return [
            'periode ringkasan' => ['ringkasan?periode=14'],
            'periode kosong' => ['ringkasan?periode='],
            'periode larik' => ['ringkasan?periode[]=7'],
            'periode video' => ['video?periode=365'],
            'urut' => ['video?urut=judul'],
            'urut larik' => ['video?urut[]=views'],
            'halaman nol' => ['video?halaman=0'],
            'halaman bukan angka' => ['video?halaman=dua'],
            'halaman raksasa' => ['video?halaman=9223372036854775807'],
        ];
    }

    #[DataProvider('isianDitolak')]
    public function test_isian_di_luar_daftar_ditolak(string $jalur): void
    {
        $this->ambil($jalur)->assertStatus(422)->assertJsonPath('kode', 'validasi_gagal');
    }

    public function test_akun_lain_mendapat_404_dan_tamu_401(): void
    {
        $this->harian('2026-12-28', ['views' => 5]);
        $this->video('rahasia');
        $lain = User::factory()->create();
        $kanalLain = $this->kanalMilik($lain);

        foreach (['ringkasan', 'video'] as $jalur) {
            $this->getJson("/api/kanal/{$this->uuid('kanal', $this->kanal->id)}/{$jalur}")->assertStatus(401);
        }

        $this->actingAs($lain);
        foreach (['ringkasan', 'video', 'ringkasan?periode=14'] as $jalur) {
            $this->getJson("/api/kanal/{$this->uuid('kanal', $this->kanal->id)}/{$jalur}")->assertStatus(404);
        }
        // Kanalnya sendiri tidak memuat data akun pertama.
        $this->getJson("/api/kanal/{$this->uuid('kanal', $kanalLain->id)}/ringkasan")->assertJsonPath('meta.kecukupan', 'kosong');
        $this->getJson("/api/kanal/{$this->uuid('kanal', $kanalLain->id)}/video")->assertJsonPath('data.total', 0);
    }

    /**
     * @return TestResponse<JsonResponse>
     */
    private function ambil(string $jalur): TestResponse
    {
        return $this->actingAs($this->user)->getJson("/api/kanal/{$this->uuid('kanal', $this->kanal->id)}/{$jalur}");
    }

    private function kanalMilik(User $user): Kanal
    {
        return app(PenggunaAktif::class)->sebagai($user->id, fn () => Kanal::create([
            'youtube_channel_id' => 'UC-'.$user->id,
            'refresh_token' => 'segar',
            'status' => Kanal::AKTIF,
        ]));
    }

    /**
     * @param  array<string, int|null>  $angka
     */
    private function harian(string $tanggal, array $angka): void
    {
        DB::table('statistik_kanal_harian')->insert($angka + $this->milik() + ['tanggal' => $tanggal, 'diambil_pada' => now()]);
    }

    /**
     * @param  array<string, int|null>  $angka
     */
    private function agregat(int $periode, string $sampai, array $angka): void
    {
        DB::table('ringkasan_periode')->insert(
            $angka + $this->milik() + ['periode' => $periode, 'sampai_tanggal' => $sampai, 'diambil_pada' => now()],
        );
    }

    /**
     * @param  array<string, mixed>  $isi
     */
    private function video(string $nama, array $isi = []): int
    {
        return DB::table('video')->insertGetId($isi + $this->milik() + ['youtube_video_id' => $nama, 'judul' => $nama]);
    }

    /**
     * @param  array<string, mixed>  $isi
     */
    private function angkaVideo(int $video, array $isi): void
    {
        DB::table('ringkasan_video')->insert($isi + [
            'user_id' => $this->user->id, 'video_id' => $video, 'periode' => 28,
            'sampai_tanggal' => '2026-12-28', 'diambil_pada' => now(),
        ]);
    }

    /**
     * @return array{user_id: int, kanal_id: int}
     */
    private function milik(): array
    {
        return ['user_id' => $this->user->id, 'kanal_id' => $this->kanal->id];
    }
}
