<?php

namespace Tests\Feature;

use App\Mail\PengingatGabungan;
use App\Models\Akun\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class PengingatJadwalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // 31 Desember 03.00 di Jakarta, masih 30 Desember di UTC.
        $this->travelTo(CarbonImmutable::parse('2026-12-30 20:00:00', 'UTC'));
        // Momen diuji di IrisanEnamBTest; tanggal tiruan di sini sehari sebelum Tahun Baru.
        config(['laporan.pengiriman_aktif' => true, 'momen.daftar' => []]);
        Mail::fake();
    }

    public function test_hanya_sisa_nol_sampai_tiga_dalam_satu_email_dan_tidak_ganda(): void
    {
        $a = $this->pengguna();
        foreach ([4 => '2027-01-04', 3 => '2027-01-03', 2 => '2027-01-02', 1 => '2027-01-01', 0 => '2026-12-31', -1 => '2026-12-30'] as $sisa => $tanggal) {
            $this->item($a, "sisa {$sisa}", $tanggal);
        }

        $this->ingatkan();
        $this->ingatkan();

        $this->assertSame([0, 1, 2, 3], $this->sisa($a));
        Mail::assertSentCount(1);
        Mail::assertSent(PengingatGabungan::class, fn (PengingatGabungan $s) => $s->hasTo($a->email)
            && array_column($s->jadwal, 'sisa') === [0, 1, 2, 3]);
    }

    public function test_tahap_h3_lalu_h1_masing_masing_sekali(): void
    {
        $a = $this->pengguna();
        $this->item($a, 'Ep', '2027-01-03');

        // Sisa 3, 2, 1, 0, -1.
        foreach (range(1, 5) as $_) {
            $this->ingatkan();
            $this->travel(1)->days();
        }

        $this->assertSame([1, 3], $this->sisa($a));
        Mail::assertSentCount(2);
    }

    public function test_tahap_terlewat_menyusul_dengan_sisa_sebenarnya(): void
    {
        $a = $this->pengguna();
        $this->item($a, 'Ep', '2027-01-02');
        $this->ingatkan();
        $this->travel(2)->days();
        $this->ingatkan();

        $this->assertSame([0, 2], $this->sisa($a));
    }

    public function test_tanggal_diubah_mengingatkan_lagi_dan_status_lain_tidak(): void
    {
        $a = $this->pengguna();
        $id = $this->item($a, 'Ep', '2027-01-01');
        $this->item($a, 'Ide', '2027-01-01', 'ide');
        $this->item($a, 'Batal', '2027-01-01', 'batal');
        DB::table('kalender_item')->insert([
            'user_id' => $a->id, 'judul' => 'Terbit', 'status' => 'terbit', 'jadwal_pada' => '2027-01-01', 'terbit_pada' => '2026-12-31',
        ]);

        $this->ingatkan();
        DB::table('kalender_item')->where('id', $id)->update(['jadwal_pada' => '2027-01-02']);
        $this->ingatkan();

        $this->assertSame([1, 2], $this->sisa($a));
        // Paling banyak satu email per hari.
        Mail::assertSentCount(1);
    }

    public function test_hari_dihitung_di_zona_pengguna(): void
    {
        [$jakarta, $utc] = [$this->pengguna(), $this->pengguna('UTC')];
        $this->item($jakarta, 'Ep', '2027-01-03');
        $this->item($utc, 'Ep', '2027-01-03');

        $this->ingatkan();

        $this->assertSame([3], $this->sisa($jakarta));
        $this->assertSame([], $this->sisa($utc));
    }

    public function test_dua_akun_notifikasi_email_dan_hapus_terpisah(): void
    {
        [$a, $b] = [$this->pengguna(), $this->pengguna()];
        $idA = $this->item($a, 'Punya A & "kawan"', '2027-01-01');
        $this->item($b, 'Punya B', '2027-01-01');

        $this->ingatkan();

        Mail::assertSentCount(2);
        Mail::assertSent(PengingatGabungan::class, function (PengingatGabungan $s) use ($a) {
            if (! $s->hasTo($a->email)) {
                return false;
            }

            $s->assertSeeInText('Punya A & "kawan" (1 Januari 2027, 1 hari lagi)');
            $s->assertDontSeeInText('Punya B');

            return true;
        });

        $this->actingAs($a)->getJson('/api/notifikasi')
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.jenis', 'jadwal_dekat')
            // jsonb tidak menjaga urutan kunci.
            ->assertJsonPath('data.items.0.data.kalender_item_id', $this->uuid('kalender_item', $idA))
            ->assertJsonPath('data.items.0.data.judul', 'Punya A & "kawan"')
            ->assertJsonPath('data.items.0.data.jadwal_pada', '2027-01-01')
            ->assertJsonPath('data.items.0.data.sisa_hari', 1);

        $this->actingAs($b)->deleteJson("/api/kalender/{$this->uuid('kalender_item', $idA)}")->assertNotFound();
        $this->assertSame(2, DB::table('notifikasi')->count());

        $this->actingAs($a)->deleteJson("/api/kalender/{$this->uuid('kalender_item', $idA)}")->assertNoContent();
        $this->assertSame([$b->id], DB::table('notifikasi')->pluck('user_id')->all());
    }

    public function test_email_dimatikan_dan_pengiriman_mati(): void
    {
        $a = $this->pengguna();
        DB::table('pengaturan')->insert(['user_id' => $a->id, 'email_pengingat' => false]);
        $this->item($a, 'Ep', '2027-01-01');

        config(['laporan.pengiriman_aktif' => false]);
        $this->ingatkan();
        $this->assertSame([], $this->sisa($a));

        config(['laporan.pengiriman_aktif' => true]);
        $this->ingatkan();
        $this->assertSame([1], $this->sisa($a));
        Mail::assertNothingSent();
    }

    public function test_email_gagal_tidak_menahan_yang_lain(): void
    {
        [$a, $b] = [$this->pengguna(), $this->pengguna()];
        foreach ([$a, $b] as $user) {
            $this->item($user, 'Ep', '2027-01-01');
            DB::table('kalender_item')->insert(['user_id' => $user->id, 'judul' => 'Lama', 'status' => 'terbit', 'terbit_pada' => '2026-12-01']);
        }
        // Pengirim asli ke SMTP yang tertutup.
        Mail::swap(new MailManager($this->app));
        config(['mail.default' => 'smtp']);
        Log::spy();

        $this->assertSame(1, Artisan::call('pengingat:jalan'));

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $p, array $k) => $p === 'Email pengingat gagal.' && $k['jenis'] === TransportException::class)->twice();
        $this->assertSame(4, DB::table('notifikasi')->whereNull('diemail_pada')->count());
    }

    public function test_bulan_menurut_tanggal_terbit_lalu_jadwal(): void
    {
        [$a, $b] = [$this->pengguna(), $this->pengguna()];
        $this->item($a, 'akhir', '2027-01-31');
        $this->item($a, 'awal', '2027-01-01', 'ide');
        $this->item($a, 'desember', '2026-12-31');
        $this->item($a, 'februari', '2027-02-01');
        $this->item($a, 'tanpa tanggal', null, 'ide');
        $this->item($a, 'akhir feb', '2027-02-28');
        $this->item($a, 'maret', '2027-03-01');
        // Terbit menang atas jadwal.
        DB::table('kalender_item')->insert([
            'user_id' => $a->id, 'judul' => 'terbit', 'status' => 'terbit', 'jadwal_pada' => '2027-02-10', 'terbit_pada' => '2027-01-15',
        ]);
        $this->item($b, 'punya B', '2027-01-10');

        $this->actingAs($a)->getJson('/api/kalender/bulan?bulan=2027-01')->assertOk()
            ->assertJsonPath('data.items.*.judul', ['awal', 'terbit', 'akhir'])
            ->assertJsonPath('data.terpotong', false)
            ->assertJsonPath('meta.data_sampai', '2026-12-30T20:00:00+00:00')
            ->assertJsonPath('meta.kecukupan', 'cukup');
        $this->getJson('/api/kalender/bulan?bulan=2026-12')->assertJsonPath('data.items.*.judul', ['desember']);
        $this->getJson('/api/kalender/bulan?bulan=2027-02')->assertJsonPath('data.items.*.judul', ['februari', 'akhir feb']);
        $this->getJson('/api/kalender/bulan?bulan=2027-04')
            ->assertJsonPath('data.items', [])
            ->assertJsonPath('meta.data_sampai', '2026-12-30T20:00:00+00:00')
            ->assertJsonPath('meta.kecukupan', 'kosong');
        $this->actingAs($b)->getJson('/api/kalender/bulan?bulan=2027-01')->assertJsonPath('data.items.*.judul', ['punya B']);
    }

    public function test_bulan_memuat_tahap_terurut_milik_sendiri_tanpa_n_plus_1(): void
    {
        [$a, $b] = [$this->pengguna(), $this->pengguna()];
        $siap = $this->item($a, 'siap', '2027-01-10');
        $kedua = $this->item($a, 'kedua', '2027-01-11');
        $this->item($a, 'belum', '2027-01-12');
        $punyaB = $this->item($b, 'punya B', '2027-01-10');
        // Disisipkan terbalik dari urutan tampil.
        $this->tahap($a, $siap, 'edit', '2027-01-07');
        $this->tahap($a, $siap, 'riset', '2027-01-03', '2026-12-30 10:00:00+00');
        $this->tahap($a, $kedua, 'rekam', '2027-01-06');
        $this->tahap($b, $punyaB, 'unggah', '2027-01-09');

        $this->actingAs($a);
        DB::enableQueryLog();
        $jawab = $this->getJson('/api/kalender/bulan?bulan=2027-01')->assertOk();
        $kueri = array_filter(DB::getQueryLog(), fn (array $k): bool => str_contains($k['query'], 'tahap_persiapan'));
        DB::disableQueryLog();

        $this->assertCount(1, $kueri);
        $jawab->assertJsonPath('data.items.0.tahap', [
            ['tahap' => 'riset', 'tenggat' => '2027-01-03', 'selesai_pada' => '2026-12-30T10:00:00+00:00'],
            ['tahap' => 'edit', 'tenggat' => '2027-01-07', 'selesai_pada' => null],
        ])
            ->assertJsonPath('data.items.1.tahap.*.tahap', ['rekam'])
            ->assertJsonPath('data.items.2.tahap', []);

        $this->actingAs($b)->getJson('/api/kalender/bulan?bulan=2027-01')
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.tahap.*.tahap', ['unggah']);
    }

    public function test_judul_berbaris_baru_tidak_membuat_baris_di_email(): void
    {
        $a = $this->pengguna();
        $this->item($a, "Satu\r\nBaris palsu", '2027-01-01');

        $this->ingatkan();

        Mail::assertSent(PengingatGabungan::class, function (PengingatGabungan $s) {
            $s->assertSeeInText('- Satu Baris palsu (1 Januari 2027');

            return true;
        });
    }

    public function test_bulan_dipotong_di_200_dan_isian_salah_ditolak(): void
    {
        $this->getJson('/api/kalender/bulan?bulan=2027-01')->assertUnauthorized();

        $a = $this->pengguna();
        $this->actingAs($a);
        foreach (range(1, 200) as $i) {
            $this->item($a, "Ep {$i}", '2027-01-05');
        }
        $this->getJson('/api/kalender/bulan?bulan=2027-01')->assertJsonCount(200, 'data.items')->assertJsonPath('data.terpotong', false);

        $this->item($a, 'lebih', '2027-01-06');
        $this->getJson('/api/kalender/bulan?bulan=2027-01')->assertJsonCount(200, 'data.items')->assertJsonPath('data.terpotong', true);

        foreach (['', '?bulan=', '?bulan=2027-13', '?bulan=2027-00', '?bulan=2027-1', '?bulan=0000-01', '?bulan=2027-01-01', '?bulan[]=2027-01'] as $kueri) {
            $this->getJson("/api/kalender/bulan{$kueri}")->assertUnprocessable()->assertJsonPath('kode', 'validasi_gagal');
        }
    }

    private function pengguna(string $zona = 'Asia/Jakarta'): User
    {
        return User::factory()->create(['zona_waktu' => $zona]);
    }

    private function item(User $user, string $judul, ?string $tanggal, string $status = 'dijadwalkan'): int
    {
        return DB::table('kalender_item')->insertGetId(['user_id' => $user->id, 'judul' => $judul, 'jadwal_pada' => $tanggal, 'status' => $status]);
    }

    private function tahap(User $user, int $item, string $tahap, string $tenggat, ?string $selesai = null): void
    {
        DB::table('tahap_persiapan')->insert([
            'user_id' => $user->id, 'kalender_item_id' => $item, 'tahap' => $tahap,
            'tenggat' => $tenggat, 'selesai_pada' => $selesai, 'daftar_periksa' => '[]',
        ]);
    }

    /** @return list<int> sisa_hari semua notifikasi jadwal milik pengguna, terurut */
    private function sisa(User $user): array
    {
        $sisa = DB::table('notifikasi')->where('user_id', $user->id)->where('jenis', 'jadwal_dekat')->pluck('data')
            ->map(fn (string $d): int => json_decode($d, true)['sisa_hari'])->all();
        sort($sisa);

        return $sisa;
    }

    private function ingatkan(): void
    {
        $this->assertSame(0, Artisan::call('pengingat:jalan'));
    }
}
