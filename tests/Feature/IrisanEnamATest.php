<?php

namespace Tests\Feature;

use App\Http\Controllers\Episode\Helper\LayananPersiapan;
use App\Http\Controllers\Umum\Helper\LayananHapus;
use App\Isolasi\PenggunaAktif;
use App\Mail\PengingatGabungan;
use App\Models\Akun\User;
use App\Models\Kanal\Kanal;
use App\Models\Rencana\KalenderItem;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class IrisanEnamATest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // 31 Desember 03.00 di Jakarta.
        $this->travelTo(CarbonImmutable::parse('2026-12-30 20:00:00', 'UTC'));
        // Momen diuji di IrisanEnamBTest; tanggal tiruan di sini sehari sebelum Tahun Baru.
        config(['laporan.pengiriman_aktif' => true, 'momen.daftar' => []]);
        Mail::fake();
    }

    public function test_tamu_ditolak(): void
    {
        $this->getJson('/api/ide')->assertUnauthorized();
        $this->postJson('/api/ide', ['judul' => 'x'])->assertUnauthorized();
        $this->getJson('/api/kalender/01a00000-0000-7000-8000-000000000000/tahap')->assertUnauthorized();
        $this->getJson('/api/kalender/01a00000-0000-7000-8000-000000000000/angka')->assertUnauthorized();
    }

    public function test_bank_ide_dan_jadikan_episode(): void
    {
        $a = $this->pengguna();
        $this->actingAs($a);
        $this->getJson('/api/ide')->assertJsonPath('meta.kecukupan', 'kosong');

        $satu = $this->postJson('/api/ide', ['judul' => 'Satu', 'catatan' => 'c', 'status' => 'arsip'])
            ->assertCreated()->assertJsonPath('data.status', 'aktif')->json('data.id');
        $this->travel(1)->hours();
        $dua = $this->postJson('/api/ide', ['judul' => 'Dua'])->assertCreated()->assertJsonPath('data.catatan', null)->json('data.id');
        $this->patchJson("/api/ide/{$this->uuid('ide', $dua)}", ['status' => 'arsip'])->assertOk()->assertJsonPath('data.judul', 'Dua');
        $this->getJson('/api/ide')->assertJsonPath('data.items.*.id', [$satu, $dua]);

        foreach ([['judul' => ''], ['judul' => str_repeat('a', 201)], ['judul' => 'x', 'catatan' => str_repeat('a', 2001)]] as $salah) {
            $this->postJson('/api/ide', $salah)->assertUnprocessable()->assertJsonPath('kode', 'validasi_gagal');
        }
        $this->patchJson("/api/ide/{$this->uuid('ide', $satu)}", ['status' => 'dipakai'])->assertUnprocessable();

        $this->postJson("/api/ide/{$this->uuid('ide', $satu)}/jadikan-episode", ['jadwal_pada' => '2027-01-10'])
            ->assertCreated()->assertJsonPath('data.status', 'dijadwalkan')->assertJsonPath('data.judul', 'Satu')
            ->assertJsonPath('data.video_id', null);
        $this->postJson("/api/ide/{$this->uuid('ide', $satu)}/jadikan-episode")->assertUnprocessable();
        $this->postJson("/api/ide/{$this->uuid('ide', $dua)}/jadikan-episode")->assertCreated()->assertJsonPath('data.status', 'ide');
        $this->assertSame(2, DB::table('kalender_item')->count());

        $this->deleteJson("/api/ide/{$this->uuid('ide', $satu)}")->assertNoContent();
        $this->deleteJson("/api/ide/{$this->uuid('ide', $satu)}")->assertNotFound();
    }

    public function test_milik_akun_lain_404_dan_tidak_berubah(): void
    {
        [$a, $b] = [$this->pengguna(), $this->pengguna()];
        $ide = $this->actingAs($a)->postJson('/api/ide', ['judul' => 'Punya A'])->json('data.id');
        $item = $this->item($a, '2027-01-10');
        $this->postJson("/api/kalender/{$this->uuid('kalender_item', $item)}/tahap")->assertOk();

        $this->actingAs($b);
        $this->getJson('/api/ide')->assertJsonPath('data.total', 0);
        $this->patchJson("/api/ide/{$this->uuid('ide', $ide)}", ['judul' => 'Dibajak'])->assertNotFound();
        $this->postJson("/api/ide/{$this->uuid('ide', $ide)}/jadikan-episode")->assertNotFound();
        $this->deleteJson("/api/ide/{$this->uuid('ide', $ide)}")->assertNotFound();
        $this->getJson("/api/kalender/{$this->uuid('kalender_item', $item)}/tahap")->assertNotFound();
        $this->postJson("/api/kalender/{$this->uuid('kalender_item', $item)}/tahap")->assertNotFound();
        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $item)}/tahap/riset", ['selesai' => true])->assertNotFound();
        $this->getJson("/api/kalender/{$this->uuid('kalender_item', $item)}/angka")->assertNotFound();

        $this->assertDatabaseHas('ide', ['judul' => 'Punya A', 'status' => 'aktif']);
        $this->assertSame(4, DB::table('tahap_persiapan')->whereNull('selesai_pada')->count());
    }

    public function test_siapkan_ubah_dan_geser_tahap(): void
    {
        $a = $this->pengguna();
        $this->actingAs($a);
        $item = $this->item($a, '2027-01-10');
        $this->getJson("/api/kalender/{$this->uuid('kalender_item', $item)}/tahap")->assertJsonPath('data.items', []);
        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $item)}/tahap/riset", ['selesai' => true])->assertNotFound();

        $this->postJson("/api/kalender/{$this->uuid('kalender_item', $item)}/tahap")->assertOk()
            ->assertJsonPath('data.items.*.tahap', ['riset', 'rekam', 'edit', 'unggah'])
            ->assertJsonPath('data.items.*.tenggat', ['2027-01-03', '2027-01-05', '2027-01-07', '2027-01-09'])
            ->assertJsonPath('data.items.0.daftar_periksa.0.selesai', false);

        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $item)}/tahap/riset", ['selesai' => true])
            ->assertOk()->assertJsonPath('data.selesai_pada', '2026-12-30T20:00:00+00:00');
        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $item)}/tahap/rekam", ['tenggat' => '2027-01-04', 'daftar_periksa' => [['teks' => 'Mik', 'selesai' => true]]])
            ->assertOk()->assertJsonPath('data.daftar_periksa', [['teks' => 'Mik', 'selesai' => true]]);
        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $item)}/tahap/edit", ['daftar_periksa' => []])->assertOk()->assertJsonPath('data.daftar_periksa', []);

        // Siapkan lagi tidak menimpa; jadwal digeser dua hari.
        $this->postJson("/api/kalender/{$this->uuid('kalender_item', $item)}/tahap")->assertOk();
        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $item)}", ['jadwal_pada' => '2027-01-12'])->assertOk();
        $this->getJson("/api/kalender/{$this->uuid('kalender_item', $item)}/tahap")
            ->assertJsonPath('data.items.*.tenggat', ['2027-01-03', '2027-01-06', '2027-01-09', '2027-01-11'])
            ->assertJsonPath('data.items.1.daftar_periksa.0.teks', 'Mik');

        foreach ([
            ['tenggat' => 'besok'],
            ['tenggat' => null],
            ['selesai' => 'ya'],
            ['daftar_periksa' => null],
            ['daftar_periksa' => ['a' => ['teks' => 'x', 'selesai' => true]]],
            ['daftar_periksa' => [['teks' => '', 'selesai' => true]]],
            ['daftar_periksa' => [['teks' => 'x']]],
            ['daftar_periksa' => array_fill(0, 31, ['teks' => 'x', 'selesai' => false])],
        ] as $salah) {
            $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $item)}/tahap/edit", $salah)->assertUnprocessable();
        }

        foreach ([$this->item($a, null), $this->item($a, '2027-01-10', 'ide')] as $lain) {
            $this->postJson("/api/kalender/{$this->uuid('kalender_item', $lain)}/tahap")->assertUnprocessable();
        }
    }

    public function test_jadwal_dikosongkan_lalu_diisi_menghitung_ulang_tenggat(): void
    {
        $a = $this->pengguna();
        $this->actingAs($a);
        $item = $this->item($a, '2027-01-10');
        $this->postJson("/api/kalender/{$this->uuid('kalender_item', $item)}/tahap")->assertOk();
        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $item)}/tahap/riset", ['selesai' => true])->assertOk();
        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $item)}/tahap/rekam", ['daftar_periksa' => [['teks' => 'Mik', 'selesai' => true]]])->assertOk();

        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $item)}", ['jadwal_pada' => null, 'status' => 'ide'])->assertOk();
        $this->getJson("/api/kalender/{$this->uuid('kalender_item', $item)}/tahap")
            ->assertJsonPath('data.items.*.tenggat', ['2027-01-03', '2027-01-05', '2027-01-07', '2027-01-09']);

        // Yang sudah selesai tetap.
        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $item)}", ['jadwal_pada' => '2027-02-20', 'status' => 'dijadwalkan'])->assertOk();
        $this->getJson("/api/kalender/{$this->uuid('kalender_item', $item)}/tahap")
            ->assertJsonPath('data.items.*.tenggat', ['2027-01-03', '2027-02-15', '2027-02-17', '2027-02-19'])
            ->assertJsonPath('data.items.1.daftar_periksa.0.teks', 'Mik');

        $this->ingatkan();
        Mail::assertNothingSent();
    }

    public function test_sesuaikan_tanpa_jadwal_lama_memakai_tenggat_bawaan(): void
    {
        $a = $this->pengguna();
        $this->actingAs($a);
        $id = $this->item($a, '2027-01-10');
        $this->postJson("/api/kalender/{$this->uuid('kalender_item', $id)}/tahap")->assertOk();

        $item = KalenderItem::findOrFail($id);
        $item->jadwal_pada = '2027-02-20';
        app(LayananPersiapan::class)->sesuaikan($item, $item->status, null, null, '2026-12-31');

        $this->getJson("/api/kalender/{$this->uuid('kalender_item', $id)}/tahap")
            ->assertJsonPath('data.items.*.tenggat', ['2027-02-13', '2027-02-15', '2027-02-17', '2027-02-19']);
    }

    public function test_klip_dan_bagikan_saat_terbit(): void
    {
        $a = $this->pengguna();
        $this->actingAs($a);
        $item = $this->item($a, '2027-01-10');

        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $item)}", ['status' => 'terbit'])->assertOk();
        $this->getJson("/api/kalender/{$this->uuid('kalender_item', $item)}/tahap")
            ->assertJsonPath('data.items.*.tahap', ['klip', 'bagikan'])
            ->assertJsonPath('data.items.*.tenggat', ['2027-01-01', '2027-01-02']);

        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $item)}/tahap/klip", ['selesai' => true])->assertOk();
        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $item)}", ['status' => 'dijadwalkan'])->assertOk();
        $this->getJson("/api/kalender/{$this->uuid('kalender_item', $item)}/tahap")->assertJsonPath('data.items.*.tahap', ['klip']);

        // Lebih dari 7 hari lalu tidak memicu; tepat 7 hari masih.
        $lama = $this->postJson('/api/kalender', ['judul' => 'Lama', 'status' => 'terbit', 'terbit_pada' => '2026-12-23'])->json('data.id');
        $this->getJson("/api/kalender/{$this->uuid('kalender_item', $lama)}/tahap")->assertJsonPath('data.items', []);
        $baru = $this->postJson('/api/kalender', ['judul' => 'Baru', 'status' => 'terbit', 'terbit_pada' => '2026-12-24'])->json('data.id');
        $this->getJson("/api/kalender/{$this->uuid('kalender_item', $baru)}/tahap")->assertJsonPath('data.items.*.tenggat', ['2026-12-25', '2026-12-26']);
    }

    public function test_video_hanya_milik_sendiri_dan_angka_hari_ke_1_dan_7(): void
    {
        [$a, $b] = [$this->pengguna(), $this->pengguna()];
        [$videoA, $videoB] = [$this->video($a), $this->video($b)];
        $this->actingAs($a);
        $item = $this->item($a, '2026-12-01');

        $this->getJson("/api/kalender/{$this->uuid('kalender_item', $item)}/angka")->assertOk()
            ->assertJsonPath('data.video', null)->assertJsonPath('meta.data_sampai', null)->assertJsonPath('meta.kecukupan', 'kosong');

        // Status lain mengosongkan video.
        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $item)}", ['video_id' => $this->uuid('video', $videoA)])->assertOk()->assertJsonPath('data.video_id', null);
        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $item)}", ['status' => 'terbit', 'terbit_pada' => '2026-12-01'])->assertOk();

        $asing = $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $item)}", ['video_id' => $this->uuid('video', $videoB)])->assertUnprocessable()->json();
        $tiada = $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $item)}", ['video_id' => '01a00000-0000-7000-8000-000000000000'])->assertUnprocessable()->json();
        $this->assertSame($asing, $tiada);
        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $item)}", ['video_id' => 'x'])->assertUnprocessable();
        // Primary key tidak diterima, walau videonya milik sendiri.
        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $item)}", ['video_id' => $videoA])->assertUnprocessable();

        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $item)}", ['video_id' => $this->uuid('video', $videoA)])->assertOk()->assertJsonPath('data.video_id', $this->uuid('video', $videoA));
        $this->getJson("/api/kalender/{$this->uuid('kalender_item', $item)}/angka")
            ->assertJsonPath('data.video.id', $this->uuid('video', $videoA))->assertJsonPath('data.hari1', null)->assertJsonPath('meta.kecukupan', 'kosong');

        // Terbit 2 Desember 03.00 UTC = 1 Desember di Pasifik.
        foreach (['2026-12-01' => 10, '2026-12-07' => 0] as $tanggal => $views) {
            DB::table('statistik_video_harian')->insert([
                'user_id' => $a->id, 'video_id' => $videoA, 'tanggal' => $tanggal, 'views' => $views, 'diambil_pada' => now(),
            ]);
        }
        $this->getJson("/api/kalender/{$this->uuid('kalender_item', $item)}/angka")
            ->assertJsonPath('data.hari1', ['tanggal' => '2026-12-01', 'views' => 10, 'menit_ditonton' => null, 'sub_masuk' => null])
            ->assertJsonPath('data.hari7.views', 0)
            ->assertJsonPath('meta.kecukupan', 'cukup');

        // Video dihapus: item tetap, video_id kosong.
        app(PenggunaAktif::class)->sebagai($a->id, fn () => DB::transaction(fn () => app(LayananHapus::class)->videoHilang(Kanal::firstOrFail(), [])));
        $this->assertDatabaseHas('kalender_item', ['id' => $item, 'user_id' => $a->id, 'video_id' => null]);
    }

    public function test_bentuk_jawaban_sesuai_kontrak(): void
    {
        $a = $this->pengguna();
        $this->actingAs($a);
        // Meta biasa: data_sampai selalu string waktu jawaban.
        $sampai = '2026-12-30T20:00:00+00:00';
        $item = ['id', 'judul', 'jadwal_pada', 'status', 'terbit_pada', 'video_id'];

        $ide = $this->postJson('/api/ide', ['judul' => 'x'])->assertJsonPath('meta.data_sampai', $sampai)->json('data.id');
        $this->getJson('/api/ide')->assertJsonPath('meta.data_sampai', $sampai);
        $id = $this->postJson("/api/ide/{$this->uuid('ide', $ide)}/jadikan-episode", ['jadwal_pada' => '2027-01-10'])
            ->assertJsonStructure(['data' => $item])->assertJsonPath('meta.data_sampai', $sampai)->json('data.id');

        $this->postJson('/api/kalender', ['judul' => 'y'])->assertJsonStructure(['data' => $item]);
        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $id)}", ['judul' => 'z'])->assertJsonStructure(['data' => $item]);
        $this->getJson('/api/kalender')->assertJsonStructure(['data' => ['items' => ['*' => $item]]]);
        $this->getJson('/api/kalender/bulan?bulan=2027-01')->assertJsonCount(1, 'data.items')
            ->assertJsonStructure(['data' => ['items' => ['*' => $item]]]);

        $this->getJson("/api/kalender/{$this->uuid('kalender_item', $id)}/tahap")->assertJsonPath('meta.data_sampai', $sampai);
        $this->postJson("/api/kalender/{$this->uuid('kalender_item', $id)}/tahap")->assertJsonPath('meta.data_sampai', $sampai);
        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $id)}/tahap/riset", ['selesai' => false])->assertOk()
            ->assertJsonStructure(['data' => ['tahap', 'tenggat', 'selesai_pada', 'daftar_periksa'], 'meta' => ['data_sampai', 'kecukupan']])
            ->assertJsonPath('data.tahap', 'riset')
            ->assertJsonPath('meta.data_sampai', $sampai);

        // /angka: tanggal data kanal.
        $video = $this->video($a);
        DB::table('statistik_kanal_harian')->insert([
            'user_id' => $a->id, 'kanal_id' => DB::table('video')->where('id', $video)->value('kanal_id'),
            'tanggal' => '2026-12-28', 'views' => 1, 'diambil_pada' => now(),
        ]);
        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $id)}", ['status' => 'terbit', 'video_id' => $this->uuid('video', $video)])->assertOk();
        $this->getJson("/api/kalender/{$this->uuid('kalender_item', $id)}/angka")->assertJsonPath('meta.data_sampai', '2026-12-28');
    }

    public function test_satu_email_gabungan_per_hari_dan_dua_akun_terpisah(): void
    {
        [$a, $b] = [$this->pengguna(), $this->pengguna()];
        $this->actingAs($a);
        $item = $this->item($a, '2027-01-02', judul: "Episode A\r\nbaris");
        $this->postJson("/api/kalender/{$this->uuid('kalender_item', $item)}/tahap")->assertOk();
        $this->item($b, '2027-01-02', judul: 'Episode B');
        $this->ideLama($a, 'Ide lama A');
        $this->ideLama($b, 'Ide lama B');

        $this->ingatkan();
        $this->ingatkan();

        Mail::assertSentCount(2);
        Mail::assertSent(PengingatGabungan::class, function (PengingatGabungan $s) use ($a) {
            if (! $s->hasTo($a->email)) {
                return false;
            }

            // riset (26/12), rekam (28/12), edit (30/12); unggah (1/1) belum.
            $this->assertSame(['riset', 'rekam', 'edit'], array_column($s->tahap, 'tahap'));
            $s->assertSeeInText('- Episode A baris (2 Januari 2027, 2 hari lagi)');
            $s->assertSeeInText('- Episode A baris: Riset (tenggat 26 Desember 2026)');
            $s->assertSeeInText('- Ide lama A (31 hari)');
            $s->assertDontSeeInText('Episode B');
            $s->assertDontSeeInText('Ide lama B');

            return true;
        });
        $this->assertSame(0, DB::table('notifikasi')->whereNull('diemail_pada')->count());

        // Sesudah notifikasi dihapus pun tidak ada email kedua hari itu.
        DB::table('notifikasi')->delete();
        $this->ingatkan();
        Mail::assertSentCount(2);
    }

    public function test_yang_muncul_sesudah_email_menyusul_besok_dan_yang_basi_dibuang(): void
    {
        $a = $this->pengguna();
        $this->actingAs($a);
        $pertama = $this->item($a, '2027-01-03');
        $this->ingatkan();

        $selesai = $this->item($a, '2027-01-02', judul: 'Sudah selesai');
        $this->postJson("/api/kalender/{$this->uuid('kalender_item', $selesai)}/tahap")->assertOk();
        $batal = $this->item($a, '2027-01-02', judul: 'Dibatalkan');
        $lewat = $this->item($a, '2026-12-31', judul: 'Lewat besok');
        $ide = $this->ideLama($a, 'Disentuh lagi');
        $this->item($a, '2027-01-02', judul: 'Masih berlaku');
        $this->ingatkan();
        Mail::assertSentCount(1);

        foreach (['riset', 'rekam', 'edit'] as $tahap) {
            $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $selesai)}/tahap/{$tahap}", ['selesai' => true])->assertOk();
        }
        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $selesai)}", ['status' => 'batal'])->assertOk();
        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $batal)}", ['status' => 'batal'])->assertOk();
        $this->patchJson("/api/ide/{$this->uuid('ide', $ide)}", ['catatan' => 'lanjut'])->assertOk();
        $this->travel(1)->days();
        $this->ingatkan();

        Mail::assertSentCount(2);
        Mail::assertSent(PengingatGabungan::class, function (PengingatGabungan $s) {
            if ($s->ide !== [] || $s->tahap !== []) {
                return false;
            }

            // Sisa hari dihitung saat kirim.
            return $s->jadwal === [['judul' => 'Masih berlaku', 'tanggal' => '2027-01-02', 'sisa' => 1]];
        });
        $this->assertNotSame($pertama, $lewat);
    }

    public function test_ide_lama_sekali_per_masa_diam_dan_hapus_membersihkan_notifikasi(): void
    {
        $a = $this->pengguna();
        $this->actingAs($a);
        $ide = $this->ideLama($a, 'Diam');
        $this->ingatkan();
        $this->travel(2)->days();
        $this->ingatkan();
        $this->assertSame(1, DB::table('notifikasi')->where('jenis', 'ide_lama')->count());

        $this->patchJson("/api/ide/{$this->uuid('ide', $ide)}", ['catatan' => 'x'])->assertOk();
        $this->travel(31)->days();
        $this->ingatkan();
        $this->assertSame(2, DB::table('notifikasi')->where('jenis', 'ide_lama')->count());
        Mail::assertSentCount(2);

        $this->deleteJson("/api/ide/{$this->uuid('ide', $ide)}")->assertNoContent();
        $item = $this->item($a, CarbonImmutable::now('Asia/Jakarta')->addDays(2)->toDateString());
        $this->postJson("/api/kalender/{$this->uuid('kalender_item', $item)}/tahap")->assertOk();
        $this->ingatkan();
        $this->assertGreaterThan(0, DB::table('notifikasi')->count());
        $this->deleteJson("/api/kalender/{$this->uuid('kalender_item', $item)}")->assertNoContent();
        $this->assertSame(0, DB::table('notifikasi')->count());
    }

    public function test_gagal_kirim_melepas_klaim_dan_menyusul(): void
    {
        $a = $this->pengguna();
        $this->item($a, '2027-01-02');
        Mail::swap(new MailManager($this->app));
        config(['mail.default' => 'smtp']);

        $this->assertSame(1, Artisan::call('pengingat:jalan'));
        $this->assertDatabaseHas('users', ['id' => $a->id, 'email_pengingat_tanggal' => null]);
        $this->assertDatabaseHas('notifikasi', ['diemail_pada' => null]);

        Mail::fake();
        $this->ingatkan();
        Mail::assertSentCount(1);
        $this->assertDatabaseHas('users', ['id' => $a->id, 'email_pengingat_tanggal' => '2026-12-31']);
    }

    public function test_migrasi_menandai_pengingat_lama_sudah_diemail(): void
    {
        $a = $this->pengguna();
        $migrasi = require database_path('migrations/2026_12_30_000020_irisan_6a.php');
        // Migrasi sesudahnya dibatalkan dulu, seperti urutan rollback; draf_episode bergantung pada kunci migrasi ini.
        (require database_path('migrations/2026_12_31_000024_tanpa_foreign_key_dan_uuid.php'))->down();
        $draf = require database_path('migrations/2026_12_31_000023_create_draf_episode_table.php');
        $draf->down();
        $migrasi->down();
        foreach (['jadwal_dekat', 'lama_tidak_upload', 'kanal_terputus'] as $jenis) {
            DB::table('notifikasi')->insert([
                'user_id' => $a->id, 'jenis' => $jenis, 'data' => '{}', 'kunci_dedup' => $jenis, 'dibuat_pada' => now(),
            ]);
        }
        $migrasi->up();

        $this->assertSame(['kanal_terputus'], DB::table('notifikasi')->whereNull('diemail_pada')->pluck('jenis')->all());
        $this->ingatkan();
        Mail::assertNothingSent();
    }

    public function test_hapus_akun_dengan_data_irisan_ini(): void
    {
        $a = $this->pengguna();
        $video = $this->video($a);
        $this->actingAs($a);
        $this->postJson('/api/ide', ['judul' => 'x'])->assertCreated();
        $item = $this->item($a, '2027-01-10');
        $this->postJson("/api/kalender/{$this->uuid('kalender_item', $item)}/tahap")->assertOk();
        DB::table('kalender_item')->where('id', $item)->update(['status' => 'terbit', 'terbit_pada' => '2026-12-30', 'video_id' => $video]);

        app(LayananHapus::class)->akun($a);

        foreach (['ide', 'tahap_persiapan', 'kalender_item', 'video'] as $tabel) {
            $this->assertSame(0, DB::table($tabel)->count(), $tabel);
        }
    }

    private function pengguna(): User
    {
        return User::factory()->create(['zona_waktu' => 'Asia/Jakarta']);
    }

    private function item(User $user, ?string $tanggal, string $status = 'dijadwalkan', string $judul = 'Ep'): int
    {
        return DB::table('kalender_item')->insertGetId(['user_id' => $user->id, 'judul' => $judul, 'jadwal_pada' => $tanggal, 'status' => $status]);
    }

    private function ideLama(User $user, string $judul): int
    {
        return DB::table('ide')->insertGetId(['user_id' => $user->id, 'judul' => $judul, 'disentuh_pada' => now()->subDays(31)]);
    }

    private function video(User $user): int
    {
        $kanal = DB::table('kanal')->insertGetId(['user_id' => $user->id, 'youtube_channel_id' => "UC{$user->id}", 'status' => 'aktif']);

        return DB::table('video')->insertGetId([
            'user_id' => $user->id, 'kanal_id' => $kanal, 'youtube_video_id' => "v{$user->id}", 'judul' => 'Video',
            'terbit_pada' => '2026-12-02 03:00:00',
        ]);
    }

    private function ingatkan(): void
    {
        $this->assertSame(0, Artisan::call('pengingat:jalan'));
    }
}
