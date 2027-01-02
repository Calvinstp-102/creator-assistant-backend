<?php

namespace Tests\Feature;

use App\Models\Akun\User;
use App\Models\Kanal\Kanal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as Rute;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\DataLaporan;
use Tests\TestCase;

class PersetujuanTest extends TestCase
{
    use DataLaporan, RefreshDatabase;

    /** Rute yang sengaja tetap terbuka bagi yang belum setuju. Rute lain wajib tertahan. */
    private const TERBUKA = [
        'GET api/kesehatan', 'GET api/csrf', 'POST api/undangan/terima', 'POST api/login', 'POST api/logout',
        'GET api/saya', 'DELETE api/akun', 'PUT api/sandi', 'POST api/persetujuan',
    ];

    public function test_semua_rute_terdaftar_tertahan_kecuali_daftar_terbuka(): void
    {
        $this->actingAs(User::factory()->belumSetuju()->create());
        $terbuka = [];
        $tertahan = 0;

        foreach (Route::getRoutes()->getRoutes() as $rute) {
            /** @var Rute $rute */
            if (! str_starts_with($rute->uri(), 'api/')) {
                continue;
            }

            foreach (array_diff($rute->methods(), ['HEAD']) as $metode) {
                $nama = "{$metode} {$rute->uri()}";

                if (in_array($nama, self::TERBUKA, true)) {
                    $terbuka[] = $nama;

                    continue;
                }

                $alamat = '/'.strtr($rute->uri(), ['{id}' => (string) Str::uuid(), '{tahap}' => 'riset', '{jenis}' => 'paket']);
                $jawaban = $this->json($metode, $alamat);

                $this->assertSame([403, 'perlu_setuju'], [$jawaban->status(), $jawaban->json('kode')], $nama);
                $tertahan++;
            }
        }

        $this->assertEqualsCanonicalizing(self::TERBUKA, $terbuka);
        // Penjaga supaya uji tidak lolos hanya karena daftar rutenya kosong.
        $this->assertGreaterThan(30, $tertahan);
        Http::assertNothingSent();
    }

    public function test_belum_setuju_tetap_bisa_melihat_diri_ganti_sandi_dan_keluar(): void
    {
        $this->actingAs(User::factory()->belumSetuju()->create());

        $this->getJson('/api/saya')->assertOk()
            ->assertJsonPath('data.perlu_setuju', true)
            ->assertJsonPath('data.versi_ketentuan', 2);
        $this->putJson('/api/sandi', ['sandi_lama' => 'password', 'sandi_baru' => 'sandi-panjang-2'])->assertNoContent();
        $this->postJson('/api/logout')->assertNoContent();
    }

    public function test_belum_setuju_tetap_bisa_menghapus_akun(): void
    {
        $user = User::factory()->belumSetuju()->create();

        $this->actingAs($user)->deleteJson('/api/akun', ['sandi' => 'password'])->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    }

    public function test_menyetujui_membuka_akses_hanya_untuk_diri_sendiri(): void
    {
        [$a, $b] = User::factory()->belumSetuju()->count(2)->create()->all();

        $this->actingAs($a)->postJson('/api/persetujuan', ['versi' => 2])
            ->assertOk()->assertJsonPath('data.perlu_setuju', false);
        $this->getJson('/api/kalender')->assertOk();

        $this->assertSame(2, $a->refresh()->setuju_versi);
        $this->assertNotNull($a->setuju_pada);
        $this->assertNull($b->refresh()->setuju_versi);
        $this->actingAs($b)->getJson('/api/kalender')->assertStatus(403);
    }

    public function test_diulang_tidak_menggeser_waktu_persetujuan(): void
    {
        $this->actingAs($a = User::factory()->belumSetuju()->create());
        $this->postJson('/api/persetujuan', ['versi' => 2])->assertOk();
        $pertama = $a->refresh()->setuju_pada?->toDateTimeString();

        $this->travel(3)->days();
        $this->postJson('/api/persetujuan', ['versi' => 2])->assertOk();

        $this->assertSame($pertama, $a->refresh()->setuju_pada?->toDateTimeString());
    }

    public function test_versi_dinaikkan_meminta_setuju_lagi_dan_versi_lama_ditolak(): void
    {
        $this->actingAs($a = User::factory()->create());
        $this->getJson('/api/kalender')->assertOk();

        config(['persetujuan.versi' => 3]);

        $this->getJson('/api/kalender')->assertStatus(403)->assertJsonPath('kode', 'perlu_setuju');
        $this->getJson('/api/saya')->assertJsonPath('data.perlu_setuju', true)->assertJsonPath('data.versi_ketentuan', 3);

        foreach ([[], ['versi' => 2], ['versi' => 4], ['versi' => [3]], ['versi' => 'tiga']] as $isian) {
            $this->postJson('/api/persetujuan', $isian)->assertStatus(422)->assertJsonPath('kode', 'validasi_gagal');
        }

        $this->assertSame(2, $a->refresh()->setuju_versi);
        $this->postJson('/api/persetujuan', ['versi' => 3])->assertOk();
        $this->getJson('/api/kalender')->assertOk();
    }

    public function test_undangan_wajib_menyertakan_persetujuan(): void
    {
        Artisan::call('undangan:buat', ['email' => 'baru@example.com']);
        preg_match('/#([0-9a-f]{64})/', Artisan::output(), $cocok);
        $isian = ['token' => $cocok[1] ?? '', 'nama' => 'Baru', 'sandi' => 'sandi-panjang-1'];

        foreach ([[], ['setuju' => false]] as $tanpa) {
            $this->postJson('/api/undangan/terima', $isian + $tanpa)
                ->assertStatus(422)->assertJsonPath('pesan', 'Setujui kebijakan privasi dan ketentuan dulu.');
        }

        $this->assertSame(0, User::count());

        // Undangannya belum terpakai oleh percobaan yang ditolak.
        $this->postJson('/api/undangan/terima', $isian + ['setuju' => true])
            ->assertCreated()->assertJsonPath('data.perlu_setuju', false);
        $this->assertSame(2, User::sole()->setuju_versi);
        $this->assertNotNull(User::sole()->setuju_pada);
    }

    public function test_sambungan_google_dialihkan_ke_halaman_persetujuan(): void
    {
        config([
            'services.google.client_id' => 'id', 'services.google.client_secret' => 'rahasia',
            'services.google.redirect' => 'http://localhost:5173/api/kanal/oauth/kembali',
        ]);
        $this->actingAs(User::factory()->belumSetuju()->create());

        $this->get('/api/kanal/oauth/mulai')->assertRedirect('http://localhost:5173/persetujuan');
        $this->get('/api/kanal/oauth/kembali?code=x&state=y')->assertRedirect('http://localhost:5173/persetujuan');

        $this->assertNull(session('oauth_google'));
        Http::assertNothingSent();
    }

    public function test_rekaman_dan_laporan_melewati_yang_belum_setuju(): void
    {
        config(['laporan.pengiriman_aktif' => true]);
        Mail::fake();
        $this->palsukanRingkasan();
        [$a, $b] = [$this->akun(), $this->akun()];
        $this->belum($b);

        Artisan::call('rekam:jalan');
        Artisan::call('laporan:kirim');

        $this->assertSame([$a->id], DB::table('rekam_jalan')->distinct()->pluck('user_id')->all());
        $this->assertSame([$a->id], DB::table('laporan_mingguan')->pluck('user_id')->all());
        $this->assertSame([], DB::table('notifikasi')->where('user_id', $b->id)->pluck('jenis')->all());
        Mail::assertSentCount(1);
        Http::assertNotSent(fn ($p) => ($p['refresh_token'] ?? null) === "segar-{$b->id}");
    }

    public function test_email_kanal_terputus_tertunda_menunggu_persetujuan(): void
    {
        Mail::fake();
        $a = $this->akun();
        $this->belum($a);
        $this->putuskan($a, now());
        DB::table('notifikasi')->insert([
            'user_id' => $a->id, 'kanal_id' => $this->idKanal($a), 'jenis' => 'kanal_terputus', 'kunci_dedup' => 'uji',
            'data' => json_encode(['email_tertunda' => true]), 'dibuat_pada' => now(),
        ]);

        Artisan::call('rekam:jalan');

        Mail::assertNothingSent();
        $this->assertNull(DB::table('notifikasi')->value('diemail_pada'));
    }

    public function test_pengingat_melewati_yang_belum_setuju(): void
    {
        config(['laporan.pengiriman_aktif' => true, 'momen.daftar' => []]);
        Mail::fake();
        [$a, $b] = [User::factory()->create(), User::factory()->belumSetuju()->create()];

        foreach ([$a, $b] as $user) {
            DB::table('kalender_item')->insert([
                'user_id' => $user->id, 'judul' => 'Episode', 'status' => 'dijadwalkan',
                'jadwal_pada' => now($user->refresh()->zona_waktu)->addDay()->toDateString(),
            ]);
        }

        Artisan::call('pengingat:jalan');

        $this->assertSame([$a->id], DB::table('notifikasi')->distinct()->pluck('user_id')->all());
        Mail::assertSentCount(1);
    }

    public function test_penghapusan_data_tetap_jalan_bagi_yang_belum_setuju(): void
    {
        $a = $this->akun();
        $this->belum($a);
        $this->putuskan($a, now()->subDays(Kanal::HARI_SIMPAN + 1));

        Artisan::call('kanal:hapus-kedaluwarsa');

        $this->assertDatabaseMissing('kanal', ['user_id' => $a->id]);
        $this->assertDatabaseMissing('statistik_kanal_harian', ['user_id' => $a->id]);
    }

    private function belum(User $user): void
    {
        $user->forceFill(['setuju_versi' => null, 'setuju_pada' => null])->save();
    }

    private function putuskan(User $user, mixed $pada): void
    {
        DB::table('kanal')->where('user_id', $user->id)->update([
            'refresh_token' => null, 'status' => Kanal::TERPUTUS, 'status_sebab' => Kanal::TOKEN_MATI, 'terputus_pada' => $pada,
        ]);
    }
}
