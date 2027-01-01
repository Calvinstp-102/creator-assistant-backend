<?php

namespace Tests\Feature;

use App\Mail\KanalTerputus;
use App\Mail\PengingatGabungan;
use App\Models\Akun\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\DataLaporan;
use Tests\TestCase;

class KalenderPengingatTest extends TestCase
{
    use DataLaporan, RefreshDatabase;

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
        foreach (['/api/laporan', '/api/notifikasi', '/api/pengaturan', '/api/kalender'] as $alamat) {
            $this->getJson($alamat)->assertUnauthorized();
        }
    }

    public function test_kalender_buat_ubah_hapus(): void
    {
        $a = User::factory()->create(['zona_waktu' => 'Asia/Jakarta']);
        $this->actingAs($a);
        $this->getJson('/api/kalender')->assertJsonPath('meta.kecukupan', 'kosong');

        $ide = $this->postJson('/api/kalender', ['judul' => 'Ide'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'ide')
            ->assertJsonPath('data.terbit_pada', null)
            ->json('data.id');
        $this->postJson('/api/kalender', ['judul' => 'Lama', 'jadwal_pada' => '2026-12-01', 'status' => 'dijadwalkan', 'terbit_pada' => '2026-12-01'])
            ->assertCreated()->assertJsonPath('data.terbit_pada', null);
        // "Hari ini" menurut zona pengguna.
        $this->postJson('/api/kalender', ['judul' => 'Baru', 'jadwal_pada' => '2026-12-20', 'status' => 'terbit'])
            ->assertCreated()->assertJsonPath('data.terbit_pada', '2026-12-31');
        $this->getJson('/api/kalender')->assertJsonPath('data.items.*.judul', ['Ide', 'Baru', 'Lama']);

        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $ide)}", ['status' => 'terbit', 'terbit_pada' => '2026-12-10'])
            ->assertOk()->assertJsonPath('data.terbit_pada', '2026-12-10')->assertJsonPath('data.judul', 'Ide');
        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $ide)}", ['judul' => 'Ide 2'])->assertJsonPath('data.terbit_pada', '2026-12-10');
        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $ide)}", ['status' => 'batal'])->assertJsonPath('data.terbit_pada', null);
        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $ide)}", ['terbit_pada' => '2026-12-10'])->assertJsonPath('data.terbit_pada', null);

        foreach ([
            ['judul' => ''],
            ['judul' => str_repeat('a', 201)],
            ['judul' => 'x', 'status' => 'lain'],
            ['judul' => 'x', 'status' => 'terbit', 'terbit_pada' => '2027-01-01'],
            ['judul' => 'x', 'jadwal_pada' => '0000-01-01'],
        ] as $isian) {
            $this->postJson('/api/kalender', $isian)->assertUnprocessable()->assertJsonPath('kode', 'validasi_gagal');
        }

        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $ide)}", ['judul' => null])->assertUnprocessable();
        $this->deleteJson("/api/kalender/{$this->uuid('kalender_item', $ide)}")->assertNoContent();
        $this->deleteJson("/api/kalender/{$this->uuid('kalender_item', $ide)}")->assertNotFound();
    }

    public function test_milik_akun_lain_404_dan_tidak_berubah(): void
    {
        [$a, $b] = [User::factory()->create(), User::factory()->create()];
        $id = $this->actingAs($a)->postJson('/api/kalender', ['judul' => 'Punya A'])->json('data.id');
        $notif = DB::table('notifikasi')->insertGetId([
            'user_id' => $a->id, 'jenis' => 'lama_tidak_upload', 'data' => '{}', 'kunci_dedup' => 'k', 'dibuat_pada' => now(),
        ]);

        $this->actingAs($b);
        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $id)}", ['judul' => 'Dibajak'])->assertNotFound();
        $this->deleteJson("/api/kalender/{$this->uuid('kalender_item', $id)}")->assertNotFound();
        $this->postJson("/api/notifikasi/{$this->uuid('notifikasi', $notif)}/baca")->assertNotFound();
        $this->getJson('/api/kalender')->assertJsonPath('data.total', 0);
        $this->getJson('/api/notifikasi')->assertJsonPath('data.total', 0)->assertJsonPath('data.belum_dibaca', 0);

        $this->assertDatabaseHas('kalender_item', ['judul' => 'Punya A']);
        $this->assertDatabaseHas('notifikasi', ['dibaca_pada' => null]);

        $this->actingAs($a);
        $this->getJson('/api/notifikasi')->assertJsonPath('data.belum_dibaca', 1);
        $this->postJson("/api/notifikasi/{$this->uuid('notifikasi', $notif)}/baca")->assertNoContent();
        $this->travel(1)->hours();
        $this->postJson("/api/notifikasi/{$this->uuid('notifikasi', $notif)}/baca")->assertNoContent();
        $this->getJson('/api/notifikasi')
            ->assertJsonPath('data.belum_dibaca', 0)
            ->assertJsonPath('data.items.0.dibaca_pada', '2026-12-30T20:00:00+00:00');
    }

    public function test_pengaturan_bawaan_simpan_dan_terpisah(): void
    {
        [$a, $b] = [User::factory()->create(), User::factory()->create()];
        $bawaan = [
            'hari_tanpa_upload' => 14, 'email_laporan' => true, 'email_pengingat' => true, 'email_kanal_terputus' => true,
            'target_jumlah' => null, 'target_periode' => 'minggu', 'ingatkan_momen' => true,
        ];
        $baru = [
            'hari_tanpa_upload' => 3, 'email_laporan' => false, 'email_pengingat' => true, 'email_kanal_terputus' => false,
            'target_jumlah' => 2, 'target_periode' => 'bulan', 'ingatkan_momen' => false,
        ];

        $this->actingAs($a)->getJson('/api/pengaturan')->assertJsonPath('data', $bawaan);
        $this->putJson('/api/pengaturan', $baru)->assertOk()->assertJsonPath('data', $baru);
        $this->putJson('/api/pengaturan', $baru)->assertOk();

        foreach ([
            ['hari_tanpa_upload' => 0], ['hari_tanpa_upload' => 366], ['email_laporan' => 'ya'],
            ['target_jumlah' => 0], ['target_jumlah' => 32], ['target_jumlah' => 'dua'],
            ['target_periode' => 'tahun'], ['target_periode' => null], ['ingatkan_momen' => null],
        ] as $salah) {
            $this->putJson('/api/pengaturan', $salah + $baru)->assertUnprocessable();
        }
        $this->putJson('/api/pengaturan', array_diff_key($baru, ['target_jumlah' => 0]))->assertUnprocessable();
        $this->putJson('/api/pengaturan', ['target_jumlah' => null] + $baru)->assertOk()->assertJsonPath('data.target_jumlah', null);

        $this->putJson('/api/pengaturan', ['hari_tanpa_upload' => 5])->assertUnprocessable();
        $this->actingAs($b)->getJson('/api/pengaturan')->assertJsonPath('data', $bawaan);
        $this->assertSame(1, DB::table('pengaturan')->count());
    }

    public function test_pengingat_sekali_paling_banyak_sehari_dan_menghormati_sakelar(): void
    {
        [$a, $b, $c] = [User::factory()->create(), User::factory()->create(), User::factory()->create()];
        $this->terbit($a, '2026-12-17');
        $this->terbit($b, '2026-12-01');
        DB::table('pengaturan')->insert(['user_id' => $b->id, 'email_pengingat' => false]);
        // Tanpa episode terbit tidak ada pengingat.
        DB::table('kalender_item')->insert(['user_id' => $c->id, 'judul' => 'Ide']);

        $this->ingatkan();
        $this->ingatkan();

        Mail::assertSentCount(1);
        Mail::assertSent(PengingatGabungan::class, fn (PengingatGabungan $s) => $s->hasTo($a->email) && ($s->upload['hari'] ?? null) === 14);
        $this->assertEqualsCanonicalizing([$a->id, $b->id], DB::table('notifikasi')->pluck('user_id')->all());

        // Tanggal terbit terakhir diubah: tetap ditahan selama 24 jam.
        DB::table('kalender_item')->where('user_id', $a->id)->update(['terbit_pada' => '2026-12-02']);
        $this->ingatkan();
        Mail::assertSentCount(1);

        $this->travel(25)->hours();
        $this->ingatkan();
        Mail::assertSentCount(2);
    }

    public function test_belum_sampai_ambang_dan_pengiriman_mati_tidak_mengingatkan(): void
    {
        $a = User::factory()->create();
        $this->terbit($a, '2026-12-18');
        $this->ingatkan();
        $this->assertSame(0, DB::table('notifikasi')->count());

        config(['laporan.pengiriman_aktif' => false]);
        $this->travel(30)->days();
        $this->ingatkan();

        $this->assertSame(0, DB::table('notifikasi')->count());
        Mail::assertNothingSent();
    }

    public function test_kanal_terputus_menulis_notifikasi_dan_email_mengikuti_sakelar(): void
    {
        [$a, $b] = [$this->akun(), $this->akun()];
        DB::table('pengaturan')->insert(['user_id' => $b->id, 'email_kanal_terputus' => false]);
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);

        Artisan::call('rekam:jalan');

        Mail::assertSentCount(1);
        Mail::assertSent(KanalTerputus::class, fn (KanalTerputus $s) => $s->hasTo($a->email));
        $this->assertSame(2, DB::table('notifikasi')->where('jenis', 'kanal_terputus')->count());
        $this->actingAs($a)->getJson('/api/notifikasi')
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.data.dihapus_pada', '2027-01-06T20:00:00+00:00');
    }

    public function test_email_kanal_terputus_yang_gagal_tidak_menggagalkan_rekam(): void
    {
        $this->akun();
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);
        // Pengirim asli, bukan tiruan dari setUp.
        Mail::swap(new MailManager($this->app));
        config(['mail.default' => 'smtp']);

        Log::spy();

        $this->assertSame(0, Artisan::call('rekam:jalan'));

        // Benar-benar sampai ke SMTP, bukan gagal karena salah konfigurasi.
        Log::shouldHaveReceived('warning')->withArgs(fn (string $p, array $k) => $k['jenis'] === TransportException::class)->once();
        $this->assertDatabaseHas('kanal', ['status' => 'terputus']);
        $this->assertSame(1, DB::table('notifikasi')->count());
    }

    private function terbit(User $user, string $tanggal): void
    {
        DB::table('kalender_item')->insert(['user_id' => $user->id, 'judul' => 'Ep', 'status' => 'terbit', 'terbit_pada' => $tanggal]);
    }

    private function ingatkan(): void
    {
        $this->assertSame(0, Artisan::call('pengingat:jalan'));
    }
}
