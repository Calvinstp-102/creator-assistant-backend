<?php

namespace Tests\Feature;

use App\Models\Akun\Undangan;
use App\Models\Akun\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AkunSesiTest extends TestCase
{
    use RefreshDatabase;

    public function test_perintah_undangan_menyimpan_hash_dan_tautannya_sekali_pakai(): void
    {
        $token = $this->buatUndangan('Baru@Example.com');

        $undangan = Undangan::sole();
        $this->assertSame('baru@example.com', $undangan->email);
        $this->assertSame(hash('sha256', $token), $undangan->token_hash);

        $isian = ['token' => $token, 'nama' => 'Orang Baru', 'sandi' => 'sandi-panjang-1', 'setuju' => true];

        $this->postJson('/api/undangan/terima', $isian)
            ->assertCreated()
            ->assertJsonPath('data.email', 'baru@example.com')
            ->assertJsonPath('data.zona_waktu', 'Asia/Jakarta')
            ->assertJsonStructure(['data' => ['id', 'nama'], 'meta' => ['data_sampai', 'kecukupan']]);
        $this->assertAuthenticated();

        Auth::logout();
        $this->postJson('/api/undangan/terima', $isian)
            ->assertStatus(422)
            ->assertJsonPath('pesan', 'Undangan tidak berlaku.');
        $this->assertSame(1, User::count());
    }

    public function test_undangan_kedaluwarsa_dan_tidak_dikenal_ditolak_dengan_pesan_sama(): void
    {
        $token = $this->buatUndangan('baru@example.com');
        $this->travel(7)->days();
        $this->travel(1)->minutes();

        foreach ([$token, 'token-asal'] as $coba) {
            $this->postJson('/api/undangan/terima', ['token' => $coba, 'nama' => 'A', 'sandi' => 'sandi-panjang-1', 'setuju' => true])
                ->assertStatus(422)
                ->assertExactJson(['kode' => 'validasi_gagal', 'pesan' => 'Undangan tidak berlaku.']);
        }

        $this->assertSame(0, User::count());
    }

    public function test_undangan_baru_membatalkan_yang_lama_dan_email_terdaftar_ditolak(): void
    {
        $lama = $this->buatUndangan('baru@example.com');
        $this->buatUndangan('baru@example.com');

        $this->assertSame(1, Undangan::count());
        $this->assertNotSame(hash('sha256', $lama), Undangan::sole()->token_hash);

        User::factory()->create(['email' => 'ada@example.com']);
        $this->assertSame(1, Artisan::call('undangan:buat', ['email' => 'ada@example.com']));
    }

    public function test_sandi_pendek_ditolak(): void
    {
        $this->postJson('/api/undangan/terima', ['token' => 'x', 'nama' => 'A', 'sandi' => 'pendek'])
            ->assertStatus(422)
            ->assertJsonPath('pesan', 'Sandi harus 10 sampai 72 karakter.');
    }

    public function test_masuk_saya_keluar(): void
    {
        $user = User::factory()->create(['email' => 'a@example.com']);

        $this->postJson('/api/login', ['email' => 'A@Example.com', 'sandi' => 'password'])
            ->assertOk()
            ->assertJsonPath('data.id', $this->uuid('users', $user->id));
        $this->getJson('/api/saya')->assertOk()->assertJsonPath('data.email', 'a@example.com');
        $this->postJson('/api/logout')->assertNoContent();
        $this->assertGuest();
    }

    public function test_id_sesi_diganti_saat_masuk(): void
    {
        User::factory()->create(['email' => 'a@example.com']);
        $this->get('/api/csrf')->assertNoContent()->assertCookie('XSRF-TOKEN');
        $lama = session()->getId();
        $token = session()->token();

        $this->postJson('/api/login', ['email' => 'a@example.com', 'sandi' => 'password'])->assertOk();

        $this->assertNotSame($lama, session()->getId());
        $this->assertNotSame($token, session()->token());
    }

    public function test_pesan_gagal_masuk_sama_untuk_email_dikenal_atau_tidak(): void
    {
        User::factory()->create(['email' => 'a@example.com']);

        foreach (['a@example.com', 'tidak-ada@example.com'] as $email) {
            $this->postJson('/api/login', ['email' => $email, 'sandi' => 'salah'])
                ->assertStatus(422)
                ->assertExactJson(['kode' => 'validasi_gagal', 'pesan' => 'Email atau sandi salah.']);
        }
    }

    public function test_masuk_dibatasi_lajunya(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', ['email' => 'a@example.com', 'sandi' => 'salah'])->assertStatus(422);
        }

        $this->postJson('/api/login', ['email' => 'a@example.com', 'sandi' => 'salah'])->assertStatus(429);
    }

    public function test_terima_undangan_dibatasi_lajunya(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/undangan/terima', [])->assertStatus(422);
        }

        $this->postJson('/api/undangan/terima', [])->assertStatus(429);
    }

    public function test_oauth_mulai_tanpa_masuk_401_untuk_json(): void
    {
        $this->getJson('/api/kanal/oauth/mulai')->assertUnauthorized()->assertJsonPath('kode', 'belum_masuk');
    }

    public function test_masuk_dengan_email_berupa_array_422(): void
    {
        $this->postJson('/api/login', ['email' => ['a@example.com'], 'sandi' => 'x'])
            ->assertStatus(422)
            ->assertJsonPath('pesan', 'Isi email yang valid.');
    }

    public function test_undangan_kedaluwarsa_dibersihkan(): void
    {
        $this->buatUndangan('lama@example.com');
        $this->travel(6)->days();
        $this->buatUndangan('baru@example.com');

        $this->travel(1)->days();
        $this->assertSame(0, Artisan::call('undangan:hapus-kedaluwarsa'));
        $this->assertSame(['baru@example.com'], Undangan::pluck('email')->all());
    }

    public function test_seeder_tidak_membuat_akun(): void
    {
        $this->seed();

        $this->assertSame(0, User::count());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function ruteTertutup(): array
    {
        return [
            'keluar' => ['POST', '/api/logout'],
            'saya' => ['GET', '/api/saya'],
            'hapus akun' => ['DELETE', '/api/akun'],
            'daftar kanal' => ['GET', '/api/kanal'],
            'putus kanal' => ['DELETE', '/api/kanal/01a00000-0000-7000-8000-000000000000'],
        ];
    }

    #[DataProvider('ruteTertutup')]
    public function test_tanpa_masuk_401(string $metode, string $alamat): void
    {
        // Tanpa Accept JSON, seperti navigasi peramban.
        $this->call($metode, $alamat)
            ->assertUnauthorized()
            ->assertJsonPath('kode', 'belum_masuk');
    }

    private function buatUndangan(string $email): string
    {
        $this->assertSame(0, Artisan::call('undangan:buat', ['email' => $email]));
        $this->assertSame(1, preg_match('~http://localhost:5173/undangan#([0-9a-f]{64})~', Artisan::output(), $cocok));

        return $cocok[1] ?? '';
    }
}
