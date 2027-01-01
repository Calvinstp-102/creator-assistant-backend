<?php

namespace Tests\Feature;

use App\Ai\JawabanAi;
use App\Http\Controllers\Laporan\Helper\LayananLaporan;
use App\Mail\LaporanMingguanSurat;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\DataLaporan;
use Tests\TestCase;

class LaporanTest extends TestCase
{
    use DataLaporan, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Rabu; Minggu lengkap terakhir dengan data = 27 Desember.
        $this->travelTo(CarbonImmutable::parse('2026-12-30 12:00:00', 'UTC'));
        config(['laporan.pengiriman_aktif' => true]);
        $this->palsukanRingkasan();
    }

    public function test_dua_kali_jalan_hanya_satu_email_dengan_angka_dari_sumber(): void
    {
        Mail::fake();
        $a = $this->akun();
        // Batas minggu adalah tengah malam Pasifik (08.00 UTC).
        $this->video($a, 'Sebelum minggu', '2026-12-21 07:59:59');
        $this->video($a, 'Episode awal', '2026-12-21 08:00:00');
        $this->video($a, 'Episode akhir', '2026-12-28 07:59:59');
        $this->video($a, 'Sesudah minggu', '2026-12-28 08:00:00');

        $this->kirim();
        $panggilan = count(Http::recorded());
        $this->kirim();

        $this->assertCount($panggilan, Http::recorded());
        Mail::assertSentCount(1);
        Mail::assertSent(LaporanMingguanSurat::class, function (LaporanMingguanSurat $surat) use ($a): bool {
            $isi = view('surat.laporan-mingguan', $surat->buildViewData())->render();

            return $surat->hasTo($a->email) && $surat->dariAi
                && str_contains($isi, 'Penayangan: minggu ini 1.021, minggu lalu 1.014')
                && str_contains($isi, 'Waktu tonton (menit): minggu ini 70') && str_contains($isi, 'Subscriber hilang: minggu ini 1')
                && str_contains($isi, 'Laporan minggu 21 Desember 2026 sampai 27 Desember 2026')
                && $surat->envelope()->subject === 'Laporan mingguan 21 Desember 2026 sampai 27 Desember 2026'
                && str_contains($isi, 'Episode awal') && str_contains($isi, 'Episode akhir')
                && ! str_contains($isi, 'Sebelum minggu') && ! str_contains($isi, 'Sesudah minggu');
        });
        $this->assertCount(1, $this->ai()->panggilan);
        $this->assertSame(1, DB::table('notifikasi')->where('jenis', 'laporan_siap')->count());

        $this->actingAs($a)->getJson('/api/laporan')
            ->assertOk()
            ->assertJsonPath('meta', ['data_sampai' => '2026-12-27', 'kecukupan' => 'cukup'])
            ->assertJsonPath('data.items.0.minggu', '2026-12-21')
            ->assertJsonPath('data.items.0.minggu_ini', ['views' => 1021, 'menit_ditonton' => 70, 'sub_masuk' => 7, 'sub_keluar' => 1])
            ->assertJsonPath('data.items.0.minggu_lalu.views', 1014)
            ->assertJsonPath('data.items.0.video_terbit.0.judul', 'Episode awal')
            ->assertJsonPath('data.items.0.video_terbit.0.terbit_pada', '2026-12-21T08:00:00+00:00')
            ->assertJsonCount(2, 'data.items.0.video_terbit')
            ->assertJsonPath('data.items.0.narasi_dari_ai', true)
            ->assertJsonPath('data.items.0.terkirim_pada', '2026-12-30T12:00:00+00:00');

        DB::table('video')->where('judul', 'Episode awal')->delete();
        $this->getJson('/api/laporan')->assertJsonCount(1, 'data.items.0.video_terbit');
    }

    public function test_minggu_yang_datanya_belum_ada_tidak_dikirim(): void
    {
        Mail::fake();
        $this->akun('2026-12-26');

        $this->kirim();

        // Hanya minggu lengkap terbaru, bukan minggu yang Minggunya belum ada.
        $this->assertSame(['2026-12-14'], DB::table('laporan_mingguan')->pluck('minggu')->all());
        Mail::assertSentCount(1);
    }

    public function test_tanpa_data_tidak_ada_apa_apa(): void
    {
        Mail::fake();
        $this->akun();
        DB::table('statistik_kanal_harian')->delete();

        $this->kirim();

        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_pengiriman_dimatikan_tidak_berbuat_apa_apa(): void
    {
        Mail::fake();
        config(['laporan.pengiriman_aktif' => false]);
        $this->akun();

        $this->assertSame('Pengiriman dimatikan.', $this->kirim());

        Http::assertNothingSent();
        Mail::assertNothingSent();
        $this->assertSame(0, DB::table('laporan_mingguan')->count());
    }

    public function test_sambungan_smtp_gagal_dicoba_lagi_tanpa_mengulang_narasi(): void
    {
        $this->akun();
        // Port 1 di mesin sendiri (TestCase): ditolak, tidak ada yang keluar.
        config(['mail.default' => 'smtp']);

        $this->kirim(1);

        $this->assertDatabaseHas('laporan_mingguan', ['diklaim_pada' => null, 'terkirim_pada' => null, 'percobaan' => 1]);

        config(['mail.default' => 'array']);
        Mail::fake();
        $this->kirim();
        $this->kirim();

        Mail::assertSentCount(1);
        $this->assertDatabaseHas('laporan_mingguan', ['percobaan' => 2]);
        $this->assertCount(1, $this->ai()->panggilan);
    }

    public function test_percobaan_berhenti_di_lima(): void
    {
        $this->akun();
        $this->pengirimGagal('Failed to authenticate on SMTP server.');

        for ($i = 0; $i < 7; $i++) {
            Artisan::call('laporan:kirim');
        }

        $this->assertDatabaseHas('laporan_mingguan', ['percobaan' => 5, 'terkirim_pada' => null]);
    }

    public function test_gagal_yang_tidak_pasti_tidak_dikirim_ulang(): void
    {
        $this->akun();
        $this->pengirimGagal('Connection to "smtp" timed out.');
        $this->kirim(1);

        config(['mail.default' => 'array']);
        Mail::fake();
        $this->kirim();

        Mail::assertNothingSent();
        $this->assertDatabaseHas('laporan_mingguan', ['percobaan' => 1, 'terkirim_pada' => null]);
        $this->assertNotNull(DB::table('laporan_mingguan')->value('diklaim_pada'));
    }

    public function test_sakelar_mati_laporan_dan_notifikasi_tetap_ada(): void
    {
        Mail::fake();
        $a = $this->akun();
        DB::table('pengaturan')->insert(['user_id' => $a->id, 'email_laporan' => false]);

        $this->kirim();

        Mail::assertNothingSent();
        $this->assertSame(1, DB::table('laporan_mingguan')->count());
        $this->assertSame(1, DB::table('notifikasi')->count());
    }

    public function test_dua_akun_terpisah_dan_kanal_terputus_dilewati(): void
    {
        Mail::fake();
        [$a, $b, $c] = [$this->akun(), $this->akun(), $this->akun()];
        $this->video($a, 'Rahasia A', '2026-12-22 08:00:00');
        $this->video($b, 'Rahasia B', '2026-12-22 08:00:00');
        DB::table('kanal')->where('user_id', $c->id)->update(['status' => 'terputus']);

        $this->kirim();

        Mail::assertSentCount(2);

        foreach ([[$a, 'Rahasia A', 'Rahasia B'], [$b, 'Rahasia B', 'Rahasia A']] as [$user, $milik, $lain]) {
            Mail::assertSent(LaporanMingguanSurat::class, fn (LaporanMingguanSurat $s) => $s->hasTo($user->email)
                && str_contains($s->render(), $milik) && ! str_contains($s->render(), $lain));
            $this->actingAs($user)->getJson('/api/laporan')
                ->assertJsonPath('data.total', 1)
                ->assertJsonPath('data.items.0.kanal_id', $this->uuid('kanal', $this->idKanal($user)));
        }

        foreach ($this->ai()->panggilan as $panggilan) {
            $this->assertFalse(str_contains($panggilan['isi'], 'Rahasia A') && str_contains($panggilan['isi'], 'Rahasia B'));
        }

        $this->actingAs($c)->getJson('/api/laporan')
            ->assertJsonPath('data.items', [])
            ->assertJsonPath('meta', ['data_sampai' => null, 'kecukupan' => 'kosong']);
    }

    public function test_narasi_dikosongkan_tiga_puluh_hari_sejak_judul_dan_laporan_tiga_puluh_enam_bulan(): void
    {
        Mail::fake();
        $a = $this->akun();
        $this->video($a, 'Episode', '2026-12-22 08:00:00');
        $this->kirim();

        // Judul diambil 10 hari sebelum dikirim ke model.
        $this->travel(19)->days();
        Artisan::call('kanal:kosongkan-judul');
        $this->assertNotNull(DB::table('laporan_mingguan')->value('narasi'));

        $this->travel(1)->days();
        Artisan::call('kanal:kosongkan-judul');
        $this->assertNull(DB::table('laporan_mingguan')->value('narasi'));

        $this->travel(37)->months();
        Artisan::call('statistik:hapus-kedaluwarsa');
        $this->assertSame(0, DB::table('laporan_mingguan')->count());
    }

    public function test_narasi_yang_ditolak_memakai_kalimat_baku(): void
    {
        Mail::fake();
        $this->akun();
        $this->ai()->jawab = fn () => new JawabanAi('Views Anda naik 50% menjadi 999999.', 'end_turn', 300, 40);

        $this->kirim();

        $this->assertDatabaseHas('laporan_mingguan', ['narasi' => LayananLaporan::NARASI_BAKU, 'narasi_dari_ai' => false]);
        Mail::assertSentCount(1);
        Mail::assertSent(LaporanMingguanSurat::class, fn (LaporanMingguanSurat $surat): bool => ! $surat->dariAi);
    }

    public function test_narasi_yang_sudah_dikosongkan_tidak_disebut_tulisan_ai(): void
    {
        Mail::fake();
        $this->akun();
        $this->kirim();
        DB::table('laporan_mingguan')->update(['narasi' => null, 'terkirim_pada' => null, 'diklaim_pada' => null]);

        $this->kirim();

        Mail::assertSent(LaporanMingguanSurat::class, fn (LaporanMingguanSurat $surat): bool => $surat->narasi === LayananLaporan::NARASI_BAKU && ! $surat->dariAi);
    }

    public function test_narasi_yang_terputus_sebelum_selesai_tidak_dipanggil_ulang(): void
    {
        Mail::fake();
        Exceptions::fake();
        $this->akun();
        config(['laporan.pengiriman_aktif' => true]);
        $this->kirim();
        DB::table('laporan_mingguan')->update(['narasi' => null, 'narasi_dibuat_pada' => null, 'terkirim_pada' => null, 'diklaim_pada' => null]);
        $this->travel(11)->minutes();

        $this->kirim();

        $this->assertCount(1, $this->ai()->panggilan);
        $this->assertDatabaseHas('laporan_mingguan', ['narasi' => LayananLaporan::NARASI_BAKU]);
    }

    private function kirim(int $kode = 0): string
    {
        $this->assertSame($kode, Artisan::call('laporan:kirim'));

        return trim(Artisan::output());
    }

    private function pengirimGagal(string $pesan): void
    {
        Mail::extend('gagal', fn () => new class($pesan) extends AbstractTransport
        {
            public function __construct(private readonly string $pesan)
            {
                parent::__construct();
            }

            protected function doSend(SentMessage $message): void
            {
                throw new TransportException($this->pesan);
            }

            public function __toString(): string
            {
                return 'gagal';
            }
        });
        config(['mail.default' => 'gagal', 'mail.mailers.gagal' => ['transport' => 'gagal']]);
    }
}
