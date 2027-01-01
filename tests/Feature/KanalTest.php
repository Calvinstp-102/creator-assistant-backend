<?php

namespace Tests\Feature;

use App\Google\GalatGoogle;
use App\Http\Controllers\Kanal\Helper\LayananKanal;
use App\Isolasi\PenggunaAktif;
use App\Mail\KanalTerputus;
use App\Models\Akun\Undangan;
use App\Models\Akun\User;
use App\Models\Kanal\Kanal;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\GooglePalsu;
use Tests\TestCase;

class KanalTest extends TestCase
{
    use GooglePalsu, RefreshDatabase;

    public function test_pengguna_lain_tidak_bisa_melihat_atau_memutus(): void
    {
        $this->palsukanGoogle();
        [$a, $b] = [User::factory()->create(), User::factory()->create()];
        $kanal = $this->kanalMilik($a);

        $this->actingAs($b);
        $this->getJson('/api/kanal')->assertOk()->assertJsonPath('data', []);
        $this->deleteJson("/api/kanal/{$this->uuid('kanal', $kanal->id)}")->assertNotFound()->assertJsonPath('kode', 'tidak_ditemukan');

        $this->assertSame(1, DB::table('kanal')->count());
        Http::assertNothingSent();
    }

    public function test_putus_mencabut_lalu_menghapus(): void
    {
        $this->palsukanGoogle();
        $a = User::factory()->create();
        $kanal = $this->kanalMilik($a);

        $this->actingAs($a)->deleteJson("/api/kanal/{$this->uuid('kanal', $kanal->id)}")
            ->assertOk()
            ->assertJsonPath('data.dicabut_di_google', true);

        $this->assertSame(0, DB::table('kanal')->count());
        Http::assertSent(fn ($permintaan) => $permintaan['token'] === 'segar-rahasia');
    }

    public function test_putus_tetap_menghapus_walau_google_gagal(): void
    {
        $this->palsukanGoogle(['cabut' => Http::failedConnection()]);
        $a = User::factory()->create();
        $kanal = $this->kanalMilik($a);

        $this->actingAs($a)->deleteJson("/api/kanal/{$this->uuid('kanal', $kanal->id)}")
            ->assertOk()
            ->assertJsonPath('data.dicabut_di_google', false);

        $this->assertSame(0, DB::table('kanal')->count());
    }

    public function test_hapus_akun_hanya_menyentuh_data_sendiri(): void
    {
        $this->palsukanGoogle();
        [$a, $b] = [User::factory()->create(), User::factory()->create()];
        $this->kanalMilik($a);
        $this->kanalMilik($b);
        foreach ([$a, $b] as $user) {
            Undangan::create(['email' => $user->email, 'token_hash' => Undangan::hash($user->email), 'kedaluwarsa_pada' => now()]);
            DB::table('sessions')->insert(['id' => "sesi-{$user->id}", 'user_id' => $user->id, 'payload' => '', 'last_activity' => 0]);
        }

        $this->actingAs($a)->deleteJson('/api/akun', ['sandi' => 'salah'])->assertStatus(422);
        $this->assertSame(2, User::count());

        $this->deleteJson('/api/akun', ['sandi' => 'password'])
            ->assertOk()
            ->assertJsonPath('data.dicabut_di_google', true);

        $this->assertGuest();
        $this->assertSame([$b->id], User::pluck('id')->all());
        $this->assertSame([$b->id], DB::table('kanal')->pluck('user_id')->all());
        $this->assertSame([$b->email], Undangan::pluck('email')->all());
        $this->assertSame([$b->id], DB::table('sessions')->pluck('user_id')->all());
    }

    public function test_kueri_tanpa_pengguna_gagal(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('tanpa pengguna aktif');

        Kanal::count();
    }

    public function test_tidak_bisa_mengubah_kanal_pengguna_lain_lewat_instance(): void
    {
        [$a, $b] = [User::factory()->create(), User::factory()->create()];
        $kanal = $this->kanalMilik($a);

        $this->expectException(RuntimeException::class);
        app(PenggunaAktif::class)->sebagai($b->id, fn () => $kanal->delete());
    }

    public function test_invalid_grant_menjadi_terputus_dan_email_sekali(): void
    {
        Mail::fake();
        $this->palsukanGoogle(['token' => Http::response(['error' => 'invalid_grant'], 400)]);
        $a = User::factory()->create();
        $kanal = $this->kanalMilik($a);
        $salinan = clone $kanal;

        app(PenggunaAktif::class)->sebagai($a->id, function () use ($kanal, $salinan): void {
            $layanan = app(LayananKanal::class);
            $this->assertNull($layanan->tokenAkses($kanal));
            // Job kedua yang memegang data lama tidak mengirim email lagi.
            $this->assertNull($layanan->tokenAkses($salinan));
        });

        $this->assertNull(DB::table('kanal')->value('refresh_token'));
        Mail::assertSent(KanalTerputus::class, 1);
        Mail::assertSent(KanalTerputus::class, function (KanalTerputus $surat) use ($a): bool {
            $surat->assertDontSeeInText('Judul Rahasia');

            return $surat->hasTo($a->email);
        });

        $this->actingAs($a)->getJson('/api/kanal')
            ->assertJsonPath('data.0.status', 'terputus')
            ->assertJsonPath('data.0.status_sebab', 'token_mati')
            ->assertJsonPath('data.0.dihapus_pada', now()->parse((string) DB::table('kanal')->value('terputus_pada'))->addDays(7)->toIso8601String());
    }

    public function test_gangguan_jaringan_tidak_mengubah_status(): void
    {
        $this->palsukanGoogle(['token' => Http::failedConnection()]);
        $a = User::factory()->create();
        $kanal = $this->kanalMilik($a);

        try {
            app(PenggunaAktif::class)->sebagai($a->id, fn () => app(LayananKanal::class)->tokenAkses($kanal));
            $this->fail('Seharusnya gagal.');
        } catch (RuntimeException) {
            $this->assertSame('aktif', DB::table('kanal')->value('status'));
            $this->assertNotNull(DB::table('kanal')->value('refresh_token'));
        }
    }

    public function test_dihapus_sesudah_tujuh_hari_dan_aman_diulang(): void
    {
        [$a, $b] = [User::factory()->create(), User::factory()->create()];
        $this->kanalMilik($a, ['status' => Kanal::TERPUTUS, 'terputus_pada' => now(), 'refresh_token' => null]);
        $this->kanalMilik($b);

        $this->travel(6)->days();
        $this->assertSame('Kanal dihapus: 0', $this->hapusKedaluwarsa());

        $this->travel(1)->days();
        $this->assertSame('Kanal dihapus: 1', $this->hapusKedaluwarsa());
        $this->assertSame('Kanal dihapus: 0', $this->hapusKedaluwarsa());

        $this->assertSame([$b->id], DB::table('kanal')->pluck('user_id')->all());
    }

    public function test_daftar_menandai_izin_mati_paling_sering_sekali_sejam(): void
    {
        Mail::fake();
        $this->palsukanGoogle(['token' => Http::sequence()
            ->push($this->isiToken())
            ->push(['error' => 'invalid_grant'], 400)]);
        $a = User::factory()->create();
        $this->kanalMilik($a);
        $this->actingAs($a);

        $this->getJson('/api/kanal')->assertJsonPath('data.0.status', 'aktif');
        $this->getJson('/api/kanal')->assertJsonPath('data.0.status', 'aktif');
        Http::assertSentCount(1);

        $this->travel(61)->minutes();
        $this->getJson('/api/kanal')
            ->assertJsonPath('data.0.status', 'terputus')
            ->assertJsonPath('data.0.status_sebab', 'token_mati');
        Mail::assertSent(KanalTerputus::class, 1);
    }

    public function test_daftar_tetap_tampil_saat_google_gagal(): void
    {
        Exceptions::fake();
        $this->palsukanGoogle(['token' => Http::failedConnection()]);
        $a = User::factory()->create();
        $this->kanalMilik($a);

        $this->actingAs($a)->getJson('/api/kanal')->assertOk()->assertJsonPath('data.0.status', 'aktif');

        Exceptions::assertReported(GalatGoogle::class);
    }

    public function test_putus_kanal_token_mati_dianggap_sudah_tercabut(): void
    {
        $a = User::factory()->create();
        $kanal = $this->kanalMilik($a, $this->tokenMati());

        $this->actingAs($a)->deleteJson("/api/kanal/{$this->uuid('kanal', $kanal->id)}")->assertJsonPath('data.dicabut_di_google', true);

        Http::assertNothingSent();
    }

    public function test_hapus_akun_dengan_kanal_token_mati_dianggap_sudah_tercabut(): void
    {
        $a = User::factory()->create();
        $this->kanalMilik($a, $this->tokenMati());

        $this->actingAs($a)->deleteJson('/api/akun', ['sandi' => 'password'])
            ->assertJsonPath('data.dicabut_di_google', true);

        Http::assertNothingSent();
    }

    public function test_judul_dikosongkan_sesudah_tiga_puluh_hari(): void
    {
        [$a, $b] = [User::factory()->create(), User::factory()->create()];
        $this->kanalMilik($a, ['judul_diambil_pada' => now()]);
        $this->travel(2)->days();
        $this->kanalMilik($b, ['judul_diambil_pada' => now()]);

        $this->travel(28)->days();
        $this->assertSame(0, Artisan::call('kanal:kosongkan-judul'));

        $this->assertSame(
            [$a->id => null, $b->id => 'Judul Rahasia'],
            DB::table('kanal')->orderBy('user_id')->pluck('judul', 'user_id')->all(),
        );
    }

    public function test_pembersihan_dijadwalkan_tiap_jam(): void
    {
        $jadwal = collect(app(Schedule::class)->events())
            ->mapWithKeys(fn (Event $acara) => [Str::afterLast((string) $acara->command, ' ') => $acara->expression]);

        foreach (['kanal:hapus-kedaluwarsa', 'kanal:kosongkan-judul', 'undangan:hapus-kedaluwarsa', 'statistik:hapus-kedaluwarsa'] as $perintah) {
            $this->assertSame('0 * * * *', $jadwal[$perintah] ?? null, $perintah);
        }
        $this->assertSame('0 */3 * * *', $jadwal['rekam:jalan'] ?? null);
    }

    public function test_log_galat_kueri_tanpa_nilai(): void
    {
        $log = Log::spy();

        try {
            DB::select('select ?::int', ['Judul Rahasia']);
            $this->fail('Seharusnya gagal.');
        } catch (QueryException $e) {
            report($e);
        }

        $log->shouldHaveReceived('error')
            ->withArgs(fn (string $pesan, array $isi) => ! str_contains($pesan.json_encode($isi), 'Judul Rahasia'))
            ->once();
    }

    /**
     * @return array<string, mixed>
     */
    private function tokenMati(): array
    {
        return [
            'status' => Kanal::TERPUTUS,
            'status_sebab' => Kanal::TOKEN_MATI,
            'terputus_pada' => now(),
            'refresh_token' => null,
        ];
    }

    private function hapusKedaluwarsa(): string
    {
        $this->assertSame(0, Artisan::call('kanal:hapus-kedaluwarsa'));

        return trim(Artisan::output());
    }

    /**
     * @param  array<string, mixed>  $isi
     */
    private function kanalMilik(User $user, array $isi = []): Kanal
    {
        return app(PenggunaAktif::class)->sebagai($user->id, fn () => Kanal::create($isi + [
            'youtube_channel_id' => 'UC-'.$user->id,
            'judul' => 'Judul Rahasia',
            'refresh_token' => 'segar-rahasia',
            'status' => Kanal::AKTIF,
        ]));
    }
}
