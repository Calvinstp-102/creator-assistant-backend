<?php

namespace Tests\Feature;

use App\Mail\PengingatGabungan;
use App\Models\Akun\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class IrisanEnamBTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['laporan.pengiriman_aktif' => true]);
        Mail::fake();
    }

    public function test_momen_dari_30_hari_sampai_hari_h_sekali(): void
    {
        $this->daftarMomen(['H31' => '2027-04-01', 'H30' => '2027-03-31', 'H1' => '2027-03-02', 'H0' => '2027-03-01', 'Lewat' => '2027-02-28']);
        // 28 Februari di UTC, sudah 1 Maret di Jakarta.
        $this->pada('2027-02-28 20:00:00');
        // Pengguna tanpa data apa pun tetap diperiksa.
        $a = $this->pengguna();
        $utc = $this->pengguna('UTC');

        $this->ingatkan();
        $this->ingatkan();

        $this->assertSame(['H0' => 0, 'H1' => 1, 'H30' => 30], $this->hariLagi($a));
        $this->assertSame(['Lewat' => 0, 'H0' => 1, 'H1' => 2], $this->hariLagi($utc));
        Mail::assertSentCount(2);
        Mail::assertSent(PengingatGabungan::class, function (PengingatGabungan $s) use ($a) {
            if (! $s->hasTo($a->email)) {
                return false;
            }

            $this->assertSame(['H0', 'H1', 'H30'], array_column($s->momen, 'nama'));
            $s->assertHasSubject('Pengingat hari ini: 3 hal');
            $s->assertSeeInText('- H0 (1 Maret 2027, perkiraan, hari ini)');
            $s->assertSeeInText('- H30 (31 Maret 2027, perkiraan, 30 hari lagi)');

            return true;
        });

        // Sehari kemudian H31 masuk jangkauan; yang lama tidak diulang.
        $this->travel(1)->days();
        $this->ingatkan();
        $this->assertSame(4, DB::table('notifikasi')->where('user_id', $a->id)->count());
    }

    public function test_momen_dimatikan_dan_yang_lewat_dibuang_saat_kirim(): void
    {
        $this->daftarMomen(['Besok' => '2027-03-02', 'Lusa' => '2027-03-03']);
        $this->pada('2027-03-01 03:00:00');
        [$a, $mati] = [$this->pengguna(), $this->pengguna()];
        $this->atur($mati, ['ingatkan_momen' => false]);
        $this->atur($a, ['email_pengingat' => false]);

        $this->ingatkan();
        $this->assertSame([], $this->hariLagi($mati));
        Mail::assertNothingSent();

        $this->atur($a, ['email_pengingat' => true]);
        $this->travel(2)->days();
        $this->ingatkan();

        Mail::assertSentCount(1);
        Mail::assertSent(PengingatGabungan::class, fn (PengingatGabungan $s) => array_column($s->momen, 'nama') === ['Lusa']
            && $s->momen[0]['lagi'] === 0);
    }

    public function test_kalender_bulan_memuat_momen_dan_target(): void
    {
        // Kamis, 31 Desember 2026 di Jakarta: minggunya melewati tahun baru.
        $this->pada('2026-12-30 20:00:00');
        [$a, $b] = [$this->pengguna(), $this->pengguna()];
        $this->terbit($a, '2026-12-27');
        $this->terbit($a, '2026-12-28');
        $this->terbit($a, '2026-12-31');
        $this->terbit($b, '2026-12-29');
        $this->actingAs($a);

        $this->getJson('/api/kalender/bulan?bulan=2027-01')->assertOk()
            ->assertJsonPath('data.target', null)
            ->assertJsonPath('data.momen', [
                ['nama' => 'Tahun Baru', 'tanggal' => '2027-01-01', 'perkiraan' => false],
                ['nama' => 'Isra Miraj', 'tanggal' => '2027-01-05', 'perkiraan' => true],
            ])
            ->assertJsonPath('meta.kecukupan', 'kosong');

        $this->atur($a, ['target_jumlah' => 3]);
        $this->getJson('/api/kalender/bulan?bulan=2027-04')
            ->assertJsonPath('data.momen', [])
            ->assertJsonPath('data.target', ['periode' => 'minggu', 'jumlah' => 3, 'terbit' => 2, 'mulai' => '2026-12-28', 'sampai' => '2027-01-03']);

        $this->atur($a, ['target_periode' => 'bulan', 'ingatkan_momen' => false]);
        $this->getJson('/api/kalender/bulan?bulan=2027-01')
            ->assertJsonPath('data.momen', [])
            ->assertJsonPath('data.target', ['periode' => 'bulan', 'jumlah' => 3, 'terbit' => 3, 'mulai' => '2026-12-01', 'sampai' => '2026-12-31']);

        // Akun lain hanya melihat miliknya.
        $this->actingAs($b)->getJson('/api/kalender/bulan?bulan=2027-01')->assertJsonPath('data.target', null);
    }

    public function test_target_mingguan_sejak_jumat_menurut_zona_dan_melewati_tahun(): void
    {
        $this->daftarMomen([]);
        // Kamis 31 Desember 23.00 di UTC, sudah Jumat 1 Januari di Jakarta.
        $this->pada('2026-12-31 23:00:00');
        [$a, $utc, $tercapai, $tanpa] = [$this->pengguna(), $this->pengguna('UTC'), $this->pengguna(), $this->pengguna()];
        foreach ([$a, $utc, $tercapai] as $user) {
            $this->atur($user, ['target_jumlah' => 2]);
            $this->terbit($user, '2026-12-28');
        }
        $this->terbit($tercapai, '2026-12-30');

        $this->ingatkan();
        $this->ingatkan();

        $this->assertSame([['periode' => 'minggu', 'target' => 2, 'terbit' => 1, 'sampai' => '2027-01-03']], $this->data($a, 'target_belum'));
        foreach ([$utc, $tercapai, $tanpa] as $user) {
            $this->assertSame([], $this->data($user, 'target_belum'));
        }
        Mail::assertSentCount(1);
        Mail::assertSent(PengingatGabungan::class, function (PengingatGabungan $s) {
            $s->assertSeeInText('Target minggu ini: 1 dari 2 episode terbit. Masih ada waktu sampai 3 Januari 2027.');

            return true;
        });

        // Sampai Minggu tetap satu; minggu berikutnya baru lagi pada Jumat.
        $this->travel(2)->days();
        $this->ingatkan();
        $this->assertCount(1, $this->data($a, 'target_belum'));
        $this->travel(4)->days();
        $this->ingatkan();
        $this->assertCount(1, $this->data($a, 'target_belum'));
        $this->travel(1)->days();
        $this->ingatkan();
        $this->assertSame(['2027-01-03', '2027-01-10'], array_column($this->data($a, 'target_belum'), 'sampai'));
    }

    public function test_target_bulanan_sejak_tujuh_hari_terakhir_dan_menyusul(): void
    {
        $this->daftarMomen([]);
        // 21 Februari; akhir bulan 28, jadi mulai 22.
        $this->pada('2027-02-21 03:00:00');
        $a = $this->pengguna();
        $this->atur($a, ['target_jumlah' => 1, 'target_periode' => 'bulan']);

        $this->ingatkan();
        $this->assertSame([], $this->data($a, 'target_belum'));

        $this->travel(1)->days();
        $this->ingatkan();
        $this->assertSame(['2027-02-28'], array_column($this->data($a, 'target_belum'), 'sampai'));

        // Maret dilewati sampai tanggal 31: menyusul.
        $this->pada('2027-03-31 03:00:00');
        $this->ingatkan();
        $this->ingatkan();
        $this->assertSame(['2027-02-28', '2027-03-31'], array_column($this->data($a, 'target_belum'), 'sampai'));
    }

    public function test_target_tercapai_atau_periode_habis_dibuang_saat_kirim(): void
    {
        $this->daftarMomen([]);
        // Jumat.
        $this->pada('2027-03-05 03:00:00');
        [$capai, $habis] = [$this->pengguna(), $this->pengguna()];
        foreach ([$capai, $habis] as $user) {
            $this->atur($user, ['target_jumlah' => 1, 'email_pengingat' => false]);
        }
        $this->ingatkan();

        $this->terbit($capai, '2027-03-05');
        $this->atur($capai, ['email_pengingat' => true]);
        $this->ingatkan();
        Mail::assertNothingSent();

        // Senin: masih dalam 3 hari masa email, tetapi minggunya sudah habis.
        $this->pada('2027-03-08 01:00:00');
        $this->atur($habis, ['email_pengingat' => true]);
        $this->ingatkan();

        Mail::assertNothingSent();
        $this->assertSame(2, DB::table('notifikasi')->whereNull('diemail_pada')->count());
    }

    public function test_tonggak_pertama_diam_lalu_hanya_capaian_baru(): void
    {
        $this->daftarMomen([]);
        $this->pada('2027-03-01 03:00:00');
        [$a, $b, $kosong] = [$this->pengguna(), $this->pengguna(), $this->pengguna()];
        $kanal = $this->kanal($a);
        $this->sub($a, $kanal, '2027-02-27', 700);
        $this->sub($b, $this->kanal($b), '2027-02-27', 40);
        $this->sub($kosong, $this->kanal($kosong), '2027-02-27', null);

        $this->ingatkan();
        $this->assertSame([500, 0, null], $this->catatan($kanal, $this->kanalPertama($b), $this->kanalPertama($kosong)));
        $this->assertSame(0, DB::table('notifikasi')->count());

        // Melewati 1.000 dan 5.000 sekaligus: satu, yang tertinggi.
        $this->sub($a, $kanal, '2027-02-28', 5200);
        // Baris tanpa total tidak menutupi angka terakhir.
        $this->sub($a, $kanal, '2027-03-01', null);
        $this->ingatkan();
        $this->ingatkan();
        $this->assertSame([['jumlah' => 5000]], $this->data($a, 'tonggak_subscriber'));
        $this->assertSame([], $this->data($b, 'tonggak_subscriber'));
        Mail::assertSentCount(1);
        Mail::assertSent(PengingatGabungan::class, function (PengingatGabungan $s) use ($a) {
            $s->assertSeeInText('Selamat, kanal Anda mencapai 5.000 subscriber.');

            return $s->hasTo($a->email) && $s->tonggak === [5000];
        });

        // Turun lalu naik lagi: tidak diulang.
        $this->sub($a, $kanal, '2027-03-02', 900);
        $this->ingatkan();
        $this->sub($a, $kanal, '2027-03-03', 5100);
        $this->ingatkan();
        $this->assertSame([5000], $this->catatan($kanal));
        $this->assertCount(1, $this->data($a, 'tonggak_subscriber'));

        // Angka pertama setelah kosong dicatat diam-diam; dua akun tidak saling mempengaruhi.
        $this->sub($kosong, $this->kanalPertama($kosong), '2027-03-01', 150);
        $this->sub($b, $this->kanalPertama($b), '2027-03-01', 100);
        $this->ingatkan();
        $this->assertSame([100, 100], $this->catatan($this->kanalPertama($b), $this->kanalPertama($kosong)));
        $this->assertSame([['jumlah' => 100]], $this->data($b, 'tonggak_subscriber'));
        $this->assertSame([], $this->data($kosong, 'tonggak_subscriber'));
    }

    public function test_tonggak_dan_dedup_per_kanal(): void
    {
        $this->daftarMomen([]);
        $this->pada('2027-03-01 03:00:00');
        $a = $this->pengguna();
        [$satu, $dua] = [$this->kanal($a), $this->kanal($a, 'dua')];
        $this->sub($a, $satu, '2027-02-27', 700);
        $this->sub($a, $dua, '2027-02-27', 20);
        $this->ingatkan();
        $this->assertSame([500, 0], $this->catatan($satu, $dua));

        // Capaian yang sama di dua kanal: dua notifikasi.
        $this->sub($a, $satu, '2027-02-28', 1200);
        $this->sub($a, $dua, '2027-02-28', 1100);
        $this->ingatkan();
        $this->assertSame([['jumlah' => 1000], ['jumlah' => 1000]], $this->data($a, 'tonggak_subscriber'));
    }

    public function test_putus_kanal_menghapus_tonggak_dan_kanal_baru_diam(): void
    {
        $this->daftarMomen([]);
        $this->pada('2027-03-01 03:00:00');

        foreach (['lebih kecil' => [150, 100, 500], 'lebih besar' => [60000, 50000, 100000]] as [$awal, $catatan, $naik]) {
            $a = $this->pengguna();
            $lama = $this->kanal($a);
            $this->sub($a, $lama, '2027-02-26', 700);
            $this->ingatkan();
            $this->sub($a, $lama, '2027-02-27', 1200);
            $this->ingatkan();
            $this->assertCount(1, $this->data($a, 'tonggak_subscriber'));

            $this->actingAs($a)->deleteJson("/api/kanal/{$this->uuid('kanal', $lama)}")->assertSuccessful();
            $this->assertSame([], $this->data($a, 'tonggak_subscriber'));

            $baru = $this->kanal($a, 'baru');
            $this->sub($a, $baru, '2027-02-28', $awal);
            $this->ingatkan();
            $this->assertSame([$catatan], $this->catatan($baru));
            $this->assertSame([], $this->data($a, 'tonggak_subscriber'));

            $this->sub($a, $baru, '2027-03-01', $naik);
            $this->ingatkan();
            $this->assertSame([['jumlah' => $naik]], $this->data($a, 'tonggak_subscriber'));
        }
    }

    public function test_hapus_kanal_kedaluwarsa_ikut_menghapus_notifikasi_tonggak(): void
    {
        $this->daftarMomen([]);
        $this->pada('2027-03-01 03:00:00');
        [$a, $b] = [$this->pengguna(), $this->pengguna()];
        [$kanalA, $kanalB] = [$this->kanal($a), $this->kanal($b)];
        foreach ([[$a, $kanalA], [$b, $kanalB]] as [$user, $kanal]) {
            $this->sub($user, $kanal, '2027-02-27', 700);
        }
        $this->ingatkan();
        $this->sub($a, $kanalA, '2027-02-28', 1200);
        $this->sub($b, $kanalB, '2027-02-28', 1200);
        $this->ingatkan();

        DB::table('kanal')->where('id', $kanalA)->update(['status' => 'terputus', 'terputus_pada' => now()->subDays(8)]);
        $this->assertSame(0, Artisan::call('kanal:hapus-kedaluwarsa'));

        $this->assertSame([], $this->data($a, 'tonggak_subscriber'));
        $this->assertSame([['jumlah' => 1000]], $this->data($b, 'tonggak_subscriber'));
    }

    /** @param  array<string, string>  $momen */
    private function daftarMomen(array $momen): void
    {
        config(['momen.daftar' => array_map(
            fn (string $nama, string $tanggal) => ['nama' => $nama, 'tanggal' => $tanggal, 'perkiraan' => true],
            array_keys($momen),
            array_values($momen),
        )]);
    }

    private function pada(string $utc): void
    {
        $this->travelTo(CarbonImmutable::parse($utc, 'UTC'));
    }

    private function pengguna(string $zona = 'Asia/Jakarta'): User
    {
        return User::factory()->create(['zona_waktu' => $zona]);
    }

    /** @param  array<string, int|string|bool>  $isi */
    private function atur(User $user, array $isi): void
    {
        DB::table('pengaturan')->updateOrInsert(['user_id' => $user->id], $isi);
    }

    private function terbit(User $user, string $tanggal): void
    {
        DB::table('kalender_item')->insert(['user_id' => $user->id, 'judul' => 'Ep', 'status' => 'terbit', 'terbit_pada' => $tanggal]);
    }

    private function kanal(User $user, string $akhiran = ''): int
    {
        return DB::table('kanal')->insertGetId([
            'user_id' => $user->id, 'youtube_channel_id' => "UC{$user->id}{$akhiran}", 'status' => 'aktif',
        ]);
    }

    private function sub(User $user, int $kanal, string $tanggal, ?int $total): void
    {
        DB::table('statistik_kanal_harian')->insert([
            'user_id' => $user->id, 'kanal_id' => $kanal, 'tanggal' => $tanggal, 'sub_total' => $total, 'diambil_pada' => now(),
        ]);
    }

    private function kanalPertama(User $user): int
    {
        return (int) DB::table('kanal')->where('user_id', $user->id)->orderBy('id')->value('id');
    }

    /** @return list<int|null> */
    private function catatan(int ...$kanal): array
    {
        return array_values(array_map(
            fn (int $id): ?int => DB::table('kanal')->where('id', $id)->value('tonggak_subscriber'),
            $kanal,
        ));
    }

    /** @return list<array<string, mixed>> data notifikasi satu jenis, urut pembuatan; kunci diurutkan seperti di atas */
    private function data(User $user, string $jenis): array
    {
        $urutan = ['periode', 'target', 'terbit', 'sampai', 'jumlah'];

        return array_values(DB::table('notifikasi')->where('user_id', $user->id)->where('jenis', $jenis)->orderBy('id')->pluck('data')
            ->map(function (string $d) use ($urutan): array {
                // jsonb tidak menjaga urutan kunci.
                $isi = json_decode($d, true);

                return array_replace(array_intersect_key(array_flip($urutan), $isi), $isi);
            })->all());
    }

    /** @return array<string, int> nama momen => hari_lagi, urut hari */
    private function hariLagi(User $user): array
    {
        $hasil = DB::table('notifikasi')->where('user_id', $user->id)->where('jenis', 'momen_dekat')->pluck('data')
            ->mapWithKeys(function (string $d): array {
                $isi = json_decode($d, true);

                return [$isi['nama'] => $isi['hari_lagi']];
            })->all();
        asort($hasil);

        return $hasil;
    }

    private function ingatkan(): void
    {
        $this->assertSame(0, Artisan::call('pengingat:jalan'));
    }
}
