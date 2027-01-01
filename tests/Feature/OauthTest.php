<?php

namespace Tests\Feature;

use App\Google\GalatGoogle;
use App\Google\KlienGoogle;
use App\Isolasi\PenggunaAktif;
use App\Models\Akun\User;
use App\Models\Kanal\Kanal;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\GooglePalsu;
use Tests\TestCase;

class OauthTest extends TestCase
{
    use GooglePalsu, RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    }

    public function test_mulai_mengalihkan_dengan_state_pkce_dan_akses_offline(): void
    {
        $alamat = (string) $this->get('/api/kanal/oauth/mulai')->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($alamat, PHP_URL_QUERY), $isi);

        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $alamat);
        $this->assertSame('offline', $isi['access_type']);
        $this->assertSame('consent', $isi['prompt']);
        $this->assertSame('S256', $isi['code_challenge_method']);
        $this->assertSame(implode(' ', KlienGoogle::SCOPE), $isi['scope']);
        $this->assertNotEmpty($isi['state']);
        $this->assertNotEmpty($isi['code_challenge']);
    }

    public function test_mulai_503_bila_kredensial_kosong(): void
    {
        config(['services.google.client_id' => null]);

        $this->getJson('/api/kanal/oauth/mulai')->assertStatus(503)->assertJsonPath('kode', 'layanan_tidak_tersedia');
    }

    public function test_tersambung_token_terenkripsi_dan_tidak_keluar(): void
    {
        $this->palsukanGoogle();

        $this->sambungkan()->assertRedirect('http://localhost:5173/kanal?hasil=tersambung');

        $mentah = DB::table('kanal')->value('refresh_token');
        $this->assertNotSame('segar-rahasia', $mentah);
        $this->assertStringNotContainsString('segar-rahasia', (string) $mentah);
        $this->assertStringNotContainsString('segar-rahasia', (string) $this->getJson('/api/kanal')->getContent());
        Http::assertSent(fn ($permintaan) => str_ends_with($permintaan->url(), '/token') && ($permintaan['code_verifier'] ?? '') !== '');

        $this->getJson('/api/kanal')
            ->assertOk()
            ->assertJsonPath('data.0.judul', 'Kanal Satu')
            ->assertJsonPath('data.0.status', 'aktif')
            ->assertJsonPath('data.0.dihapus_pada', null)
            ->assertJsonPath('meta.kecukupan', 'cukup');
    }

    public function test_daftar_kosong(): void
    {
        $this->getJson('/api/kanal')->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.kecukupan', 'kosong');
    }

    public function test_state_salah_atau_dipakai_ulang_ditolak(): void
    {
        $this->palsukanGoogle();
        $tujuan = 'http://localhost:5173/kanal?hasil=state_tidak_sah';

        $this->get('/api/kanal/oauth/mulai');
        $this->get('/api/kanal/oauth/kembali?code=x&state=salah')->assertRedirect($tujuan);

        $state = $this->state();
        $this->get("/api/kanal/oauth/kembali?code=x&state={$state}")->assertRedirect('http://localhost:5173/kanal?hasil=tersambung');
        $this->get("/api/kanal/oauth/kembali?code=x&state={$state}")->assertRedirect($tujuan);
        $this->get('/api/kanal/oauth/kembali?code=x')->assertRedirect($tujuan);
    }

    public function test_state_milik_pengguna_lain_ditolak(): void
    {
        $this->palsukanGoogle();
        $state = $this->state();

        $this->actingAs(User::factory()->create());

        $this->get("/api/kanal/oauth/kembali?code=x&state={$state}")
            ->assertRedirect('http://localhost:5173/kanal?hasil=state_tidak_sah');
        Http::assertNothingSent();
    }

    public function test_tanpa_sesi_ke_halaman_masuk(): void
    {
        auth()->logout();

        $this->get('/api/kanal/oauth/kembali?code=x&state=y')->assertRedirect('http://localhost:5173/masuk');
    }

    public function test_pengguna_menolak(): void
    {
        $state = $this->state();

        $this->get("/api/kanal/oauth/kembali?error=access_denied&state={$state}")
            ->assertRedirect('http://localhost:5173/kanal?hasil=ditolak_pengguna');
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, mixed>|null, string}>
     */
    public static function penolakan(): array
    {
        return [
            'izin tidak lengkap' => [['scope' => KlienGoogle::SCOPE[0]], null, 'izin_tidak_lengkap'],
            'tanpa refresh token' => [['refresh_token' => null], null, 'tanpa_refresh_token'],
            'tanpa kanal' => [[], ['items' => []], 'tanpa_kanal'],
        ];
    }

    /**
     * @param  array<string, mixed>  $token
     * @param  array<string, mixed>|null  $kanal
     */
    #[DataProvider('penolakan')]
    public function test_ditolak_dan_token_dicabut(array $token, ?array $kanal, string $kode): void
    {
        $this->palsukanGoogle(array_filter([
            'token' => Http::response($this->isiToken($token)),
            'kanal' => $kanal === null ? null : Http::response($kanal),
        ]));

        $this->sambungkan()->assertRedirect("http://localhost:5173/kanal?hasil={$kode}");

        $this->assertSame(0, DB::table('kanal')->count());
        Http::assertSent(fn ($permintaan) => str_ends_with($permintaan->url(), '/revoke'));
    }

    public function test_kanal_berbeda_ditolak_dan_yang_lama_tetap(): void
    {
        $this->palsukanGoogle(['kanal' => Http::sequence()
            ->push($this->isiKanal('UC-satu', 'Kanal Satu'))
            ->push($this->isiKanal('UC-dua', 'Kanal Dua'))]);

        $this->sambungkan();
        $this->sambungkan()->assertRedirect('http://localhost:5173/kanal?hasil=kanal_berbeda');

        $this->assertSame(['UC-satu'], DB::table('kanal')->pluck('youtube_channel_id')->all());
        // Mencabut akan ikut mematikan izin kanal lama.
        Http::assertNotSent(fn ($permintaan) => str_ends_with($permintaan->url(), '/revoke'));
    }

    public function test_kanal_berbeda_dicabut_bila_kanal_lama_terputus(): void
    {
        $this->palsukanGoogle(['kanal' => Http::sequence()
            ->push($this->isiKanal('UC-satu', 'Kanal Satu'))
            ->push($this->isiKanal('UC-dua', 'Kanal Dua'))]);

        $this->sambungkan();
        DB::table('kanal')->update(['status' => 'terputus', 'status_sebab' => 'token_mati', 'terputus_pada' => now(), 'refresh_token' => null]);
        $this->sambungkan()->assertRedirect('http://localhost:5173/kanal?hasil=kanal_berbeda');

        Http::assertSent(fn ($permintaan) => str_ends_with($permintaan->url(), '/revoke'));
    }

    /**
     * @param  array<string, mixed>  $token
     * @param  array<string, mixed>|null  $kanal
     */
    #[DataProvider('penolakan')]
    public function test_ditolak_tanpa_mencabut_bila_ada_kanal_aktif(array $token, ?array $kanal, string $kode): void
    {
        $this->palsukanGoogle(array_filter([
            'token' => Http::response($this->isiToken($token)),
            'kanal' => $kanal === null ? null : Http::response($kanal),
        ]));
        app(PenggunaAktif::class)->sebagai($this->user->id, fn () => Kanal::create([
            'youtube_channel_id' => 'UC-satu',
            'refresh_token' => 'segar-lama',
            'status' => Kanal::AKTIF,
        ]));

        $this->sambungkan()->assertRedirect("http://localhost:5173/kanal?hasil={$kode}");

        Http::assertNotSent(fn ($permintaan) => str_ends_with($permintaan->url(), '/revoke'));
        $this->assertSame('aktif', DB::table('kanal')->value('status'));
    }

    public function test_kanal_dikunci_saat_disambungkan_dan_waktu_judul_dicatat(): void
    {
        $this->palsukanGoogle();
        $this->freezeSecond();
        $kueri = [];
        DB::listen(function (QueryExecuted $q) use (&$kueri): void {
            $kueri[] = $q->sql;
        });

        $this->sambungkan();

        $this->assertNotEmpty(array_filter($kueri, fn (string $sql) => str_contains($sql, 'from "kanal"') && str_ends_with($sql, 'for update')));
        $this->assertSame(now()->format('Y-m-d H:i:s'), DB::table('kanal')->value('judul_diambil_pada'));
    }

    public function test_mulai_dari_peramban_dialihkan_ke_frontend(): void
    {
        config(['services.google.client_id' => null]);
        $this->get('/api/kanal/oauth/mulai')->assertRedirect('http://localhost:5173/kanal?hasil=belum_siap');

        auth()->logout();
        $this->get('/api/kanal/oauth/mulai')->assertRedirect('http://localhost:5173/masuk?hasil=belum_masuk');
    }

    public function test_google_gagal_dan_tidak_ada_token_di_laporan_galat(): void
    {
        Exceptions::fake();
        $this->palsukanGoogle(['token' => Http::response(['error' => 'invalid_client', 'error_description' => 'isi-rahasia'], 401)]);

        $this->sambungkan()->assertRedirect('http://localhost:5173/kanal?hasil=gagal_google');

        Exceptions::assertReported(fn (GalatGoogle $e) => $e->getPrevious() === null
            && ! str_contains((string) $e, 'isi-rahasia')
            && ! str_contains((string) $e, 'rahasia-uji'));
    }

    public function test_gagal_membaca_kanal_mencabut_token_bila_belum_ada_kanal(): void
    {
        $this->palsukanGoogle(['kanal' => Http::failedConnection()]);

        $this->sambungkan()->assertRedirect('http://localhost:5173/kanal?hasil=gagal_google');

        Http::assertSent(fn ($permintaan) => str_ends_with($permintaan->url(), '/revoke'));
    }

    public function test_sambung_ulang_kanal_sama_membatalkan_penghapusan(): void
    {
        $this->palsukanGoogle();
        $this->sambungkan();
        DB::table('kanal')->update(['status' => 'terputus', 'status_sebab' => 'token_mati', 'terputus_pada' => now()->subDays(6), 'refresh_token' => null]);

        $this->sambungkan()->assertRedirect('http://localhost:5173/kanal?hasil=tersambung');

        $this->travel(3)->days();
        $this->assertSame(0, Artisan::call('kanal:hapus-kedaluwarsa'));

        $this->getJson('/api/kanal')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', Kanal::AKTIF)
            ->assertJsonPath('data.0.status_sebab', null)
            ->assertJsonPath('data.0.terputus_pada', null);
    }

    private function state(): string
    {
        $alamat = (string) $this->get('/api/kanal/oauth/mulai')->headers->get('Location');
        parse_str((string) parse_url($alamat, PHP_URL_QUERY), $isi);
        $this->assertIsString($isi['state']);

        return $isi['state'];
    }

    /**
     * @return TestResponse<Response>
     */
    private function sambungkan(): TestResponse
    {
        $state = $this->state();

        return $this->get("/api/kanal/oauth/kembali?code=kode&state={$state}");
    }
}
