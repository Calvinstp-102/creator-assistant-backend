<?php

namespace Tests\Feature;

use App\Ai\JawabanAi;
use App\Http\Controllers\Tanya\Helper\AlatChat;
use App\Isolasi\PenggunaAktif;
use App\Mail\KanalTerputus;
use App\Models\Akun\User;
use App\Models\Kanal\Kanal;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DataLaporan;
use Tests\TestCase;

class PerbaikanQcTest extends TestCase
{
    use DataLaporan, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-30 03:00:00', 'UTC'));
    }

    public function test_ganti_sandi_mengakhiri_sesi_lain_dan_sesi_ini_tetap(): void
    {
        config(['session.driver' => 'database']);
        User::factory()->create(['email' => 'a@example.com']);
        $this->withCredentials();

        $masuk = function (): string {
            $this->sesi(null);
            $this->postJson('/api/login', ['email' => 'a@example.com', 'sandi' => 'password'])->assertOk();

            return session()->getId();
        };
        $ini = $masuk();
        $lain = $masuk();

        // Sesi lain sah sebelum sandi diganti.
        $this->sesi($lain);
        $this->getJson('/api/saya')->assertOk();

        $this->sesi($ini);
        $this->putJson('/api/sandi', ['sandi_lama' => 'password', 'sandi_baru' => ' sandi baru panjang '])->assertNoContent();
        $baru = session()->getId();
        $this->assertNotSame($ini, $baru);

        $this->sesi($baru);
        $this->getJson('/api/saya')->assertOk();
        $this->sesi($lain);
        $this->getJson('/api/saya')->assertUnauthorized()->assertJsonPath('kode', 'belum_masuk');

        $this->sesi(null);
        $this->postJson('/api/login', ['email' => 'a@example.com', 'sandi' => 'password'])->assertStatus(422);
        // Spasi di ujung sandi tidak dipangkas.
        $this->postJson('/api/login', ['email' => 'a@example.com', 'sandi' => ' sandi baru panjang '])->assertOk();
    }

    public function test_ganti_sandi_ditolak_bila_salah_dan_dibatasi_lajunya(): void
    {
        $this->putJson('/api/sandi', [])->assertUnauthorized();
        $this->actingAs(User::factory()->create());

        $this->putJson('/api/sandi', ['sandi_lama' => 'salah', 'sandi_baru' => 'sandi-panjang-1'])
            ->assertStatus(422)->assertJsonPath('pesan', 'Sandi lama salah.');

        foreach (['pendek', str_repeat('é', 37), "sandi\0panjang-1"] as $salah) {
            $this->putJson('/api/sandi', ['sandi_lama' => 'password', 'sandi_baru' => $salah])->assertStatus(422);
        }

        $this->putJson('/api/sandi', ['sandi_lama' => 'password', 'sandi_baru' => 'sandi-panjang-1'])->assertNoContent();
        // Yang ber-NUL ditolak sebelum pembatas laju, jadi tidak terhitung.
        $this->putJson('/api/sandi', [])->assertStatus(422);
        $this->putJson('/api/sandi', ['sandi_lama' => 'sandi-panjang-1', 'sandi_baru' => 'sandi-panjang-2'])->assertStatus(429);
    }

    public function test_sandi_undangan_dibatasi_72_byte(): void
    {
        Artisan::call('undangan:buat', ['email' => 'baru@example.com']);
        preg_match('~#([0-9a-f]{64})~', Artisan::output(), $cocok);
        $isian = ['token' => $cocok[1] ?? '', 'nama' => 'A', 'setuju' => true];

        // 37 huruf, 74 byte.
        $this->postJson('/api/undangan/terima', $isian + ['sandi' => str_repeat('é', 37)])->assertStatus(422);
        $this->postJson('/api/undangan/terima', $isian + ['sandi' => str_repeat('é', 36)])->assertCreated();
    }

    public function test_login_dibatasi_per_email_dari_alamat_mana_pun_lalu_pulih(): void
    {
        User::factory()->create(['email' => 'a@example.com']);
        $coba = fn (int $i, string $email, string $sandi = 'salah') => $this
            ->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$i}"])
            ->postJson('/api/login', ['email' => $email, 'sandi' => $sandi]);

        for ($i = 1; $i <= 20; $i++) {
            $coba($i, 'a@example.com')->assertStatus(422);
        }

        $coba(21, 'A@example.com', 'password')->assertStatus(429);
        $coba(21, 'b@example.com')->assertStatus(422);

        $this->travel(61)->minutes();
        $coba(22, 'a@example.com', 'password')->assertOk();
    }

    public function test_tertunggak_terisolasi_urut_dan_tanpa_n_plus_1(): void
    {
        [$a, $b] = [User::factory()->create(), User::factory()->create()];
        // Zona Asia/Jakarta: hari ini 30 Desember.
        $jadwalLewat = $this->item($a, '2026-12-29');
        $tahapLewat = $this->item($a, '2027-01-05');
        $this->tahap($a, $tahapLewat, 'riset', '2026-12-29');
        $selesai = $this->item($a, '2027-01-06');
        $this->tahap($a, $selesai, 'riset', '2026-12-29', now()->toDateTimeString());
        $this->tahap($a, $selesai, 'rekam', '2026-12-30');
        $this->item($a, '2026-12-30');
        $this->item($a, '2026-12-01', 'terbit');
        $this->item($b, '2026-12-01');

        $this->actingAs($a);
        // Dibaca sebelum log kueri supaya tidak ikut terhitung.
        $urut = [$this->uuid('kalender_item', $jadwalLewat), $this->uuid('kalender_item', $tahapLewat)];
        DB::enableQueryLog();
        $this->getJson('/api/kalender/tertunggak')->assertOk()
            ->assertJsonPath('data.items.*.id', $urut)
            ->assertJsonPath('data.items.1.tahap.0', ['tahap' => 'riset', 'tenggat' => '2026-12-29', 'selesai_pada' => null])
            ->assertJsonPath('data.terpotong', false);
        $kueri = count(DB::getQueryLog());

        for ($i = 0; $i < 49; $i++) {
            $this->tahap($a, $this->item($a, '2026-12-20'), 'riset', '2026-12-13');
        }

        DB::flushQueryLog();
        $this->getJson('/api/kalender/tertunggak')
            ->assertJsonCount(50, 'data.items')
            ->assertJsonPath('data.terpotong', true);
        $this->assertCount($kueri, DB::getQueryLog());

        $this->actingAs($b)->getJson('/api/kalender/tertunggak')->assertJsonCount(1, 'data.items');
    }

    public function test_dijadwalkan_wajib_berjadwal(): void
    {
        $a = User::factory()->create();
        $this->actingAs($a);

        $this->postJson('/api/kalender', ['judul' => 'X', 'status' => 'dijadwalkan'])->assertStatus(422);
        $ide = $this->item($a, null, 'ide');
        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $ide)}", ['status' => 'dijadwalkan'])->assertStatus(422);
        $jadwal = $this->item($a, '2027-01-10');
        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $jadwal)}", ['jadwal_pada' => null])->assertStatus(422);
        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $jadwal)}", ['jadwal_pada' => null, 'status' => 'ide'])->assertOk();

        // Baris lama tanpa jadwal masih bisa diganti judulnya.
        $lama = $this->item($a, null);
        $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $lama)}", ['judul' => 'Baru'])->assertOk();
    }

    /**
     * @return array<string, array{string, string, array<string, mixed>}>
     */
    public static function teksRusak(): array
    {
        return [
            'judul kalender' => ['postJson', '/api/kalender', ['judul' => "a\0b"]],
            'judul ide' => ['postJson', '/api/ide', ['judul' => "a\0b"]],
            'catatan ide' => ['postJson', '/api/ide', ['judul' => 'a', 'catatan' => "a\0b"]],
            'bukan UTF-8' => ['post', '/api/ide', ['judul' => "a\xB1b"]],
        ];
    }

    /** @param array<string, mixed> $isian */
    #[DataProvider('teksRusak')]
    public function test_teks_yang_tidak_bisa_disimpan_422(string $cara, string $alamat, array $isian): void
    {
        $this->actingAs(User::factory()->create());

        $this->{$cara}($alamat, $isian)->assertStatus(422)->assertJsonPath('kode', 'validasi_gagal');
    }

    public function test_tenggat_sebelum_tayang_tidak_boleh_melewati_jadwal(): void
    {
        $a = User::factory()->create();
        $this->actingAs($a);
        $item = $this->item($a, '2027-01-10');
        $this->postJson("/api/kalender/{$this->uuid('kalender_item', $item)}/tahap")->assertOk();

        foreach (['riset', 'rekam', 'edit', 'unggah'] as $tahap) {
            $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $item)}/tahap/{$tahap}", ['tenggat' => '2027-01-11'])->assertStatus(422);
            $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $item)}/tahap/{$tahap}", ['tenggat' => '2027-01-10'])->assertOk();
        }

        foreach (['klip', 'bagikan'] as $tahap) {
            $this->tahap($a, $item, $tahap, '2027-01-11');
            $this->patchJson("/api/kalender/{$this->uuid('kalender_item', $item)}/tahap/{$tahap}", ['tenggat' => '2027-01-20'])->assertOk();
        }
    }

    public function test_kerangka_tanpa_tamu_tidak_mengulang_poin_di_daftar(): void
    {
        $a = User::factory()->create();
        $this->actingAs($a);
        $item = $this->item($a, null, 'ide');
        $isi = [
            'pembuka' => 'Halo.', 'bagian' => [['judul' => 'Bahan', 'poin' => ['Serai']]],
            'penutup' => 'Dah.', 'daftar' => ['Serai'],
        ];
        $this->ai()->jawab = fn () => new JawabanAi((string) json_encode($isi), 'end_turn', 100, 20);

        $this->postJson("/api/kalender/{$this->uuid('kalender_item', $item)}/draf/kerangka", ['ada_tamu' => false, 'topik' => 'Sambal matah rumahan'])
            ->assertStatus(201)
            ->assertJsonPath('data.kerangka.isi.daftar', []);
    }

    public function test_judul_tabel_bukti_chat_memakai_tanggal_indonesia(): void
    {
        $a = $this->akun();
        DB::table('statistik_kanal_harian')->insert([
            'user_id' => $a->id, 'kanal_id' => DB::table('kanal')->value('id'), 'tanggal' => '2026-12-27',
            'views' => 1, 'diambil_pada' => now(),
        ]);
        DB::table('kanal')->update(['direkam_pada' => now()]);

        $judul = app(PenggunaAktif::class)->sebagai($a->id, fn () => app(AlatChat::class)
            ->jalankan('ringkasan_kanal', [], Kanal::firstOrFail(), 'Asia/Jakarta')['tabel']['judul'] ?? '');

        $this->assertMatchesRegularExpression('/^Kanal, 28 hari sampai \d{1,2} [A-Z][a-z]+ \d{4}$/', $judul);
    }

    public function test_email_kanal_terputus_yang_gagal_dicoba_lagi_tanpa_ganda(): void
    {
        $a = $this->akun();
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);
        // Pengirim asli ke port tertutup: pasti belum terkirim.
        Mail::swap(new MailManager($this->app));
        config(['mail.default' => 'smtp']);

        Artisan::call('rekam:jalan');
        $this->assertNull(DB::table('notifikasi')->value('diemail_pada'));

        Mail::fake();
        Artisan::call('rekam:jalan');
        Artisan::call('rekam:jalan');

        Mail::assertSent(KanalTerputus::class, 1);
        Mail::assertSent(KanalTerputus::class, fn (KanalTerputus $s) => $s->hasTo($a->email)
            && str_contains($s->render(), 'sebelum 6 Januari 2027, 10.00'));
        $this->assertNotNull(DB::table('notifikasi')->value('diemail_pada'));
        $data = $this->actingAs($a)->getJson('/api/notifikasi')->json('data.items.0.data');
        $this->assertSame(['dihapus_pada'], array_keys($data));
    }

    public function test_notifikasi_lama_tidak_diemail_ulang(): void
    {
        $a = $this->akun();
        $kanal = DB::table('kanal')->value('id');
        DB::table('kanal')->update(['status' => 'terputus', 'status_sebab' => 'token_mati', 'terputus_pada' => now(), 'refresh_token' => null]);
        DB::table('notifikasi')->insert([
            'user_id' => $a->id, 'kanal_id' => $kanal, 'jenis' => 'kanal_terputus', 'data' => '{}', 'dibuat_pada' => now(),
            'kunci_dedup' => "kanal_terputus:{$kanal}:".now()->getTimestamp(),
        ]);
        Mail::fake();

        Artisan::call('rekam:jalan');

        Mail::assertNothingSent();
    }

    private function sesi(?string $id): void
    {
        Auth::forgetGuards();
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        $this->defaultCookies = $id === null ? [] : [(string) config('session.cookie') => $id];
    }

    private function item(User $user, ?string $jadwal, string $status = 'dijadwalkan'): int
    {
        return DB::table('kalender_item')->insertGetId([
            'user_id' => $user->id, 'judul' => 'Ep', 'jadwal_pada' => $jadwal, 'status' => $status,
            'terbit_pada' => $status === 'terbit' ? $jadwal : null,
        ]);
    }

    private function tahap(User $user, int $item, string $tahap, string $tenggat, ?string $selesai = null): void
    {
        DB::table('tahap_persiapan')->insert([
            'user_id' => $user->id, 'kalender_item_id' => $item, 'tahap' => $tahap, 'tenggat' => $tenggat,
            'daftar_periksa' => '[]', 'selesai_pada' => $selesai,
        ]);
    }
}
