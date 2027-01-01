<?php

namespace Tests\Feature;

use App\Mail\KanalTerputus;
use App\Mail\LaporanMingguanSurat;
use App\Mail\PengingatGabungan;
use App\Models\Akun\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class DesainTahapTujuhTest extends TestCase
{
    use RefreshDatabase;

    public function test_satu_item_kalender_hanya_untuk_pemiliknya(): void
    {
        [$a, $b] = [User::factory()->create(), User::factory()->create()];
        $id = DB::table('kalender_item')->insertGetId(['user_id' => $a->id, 'judul' => 'Punya A', 'jadwal_pada' => '2027-01-10', 'status' => 'dijadwalkan']);

        $this->getJson("/api/kalender/{$this->uuid('kalender_item', $id)}")->assertUnauthorized();

        $daftar = $this->actingAs($a)->getJson('/api/kalender')->json('data.items.0');
        $this->getJson("/api/kalender/{$this->uuid('kalender_item', $id)}")->assertOk()->assertJsonPath('data', $daftar);
        $this->getJson('/api/kalender/999999')->assertNotFound()->assertJsonStructure(['kode', 'pesan']);

        $this->actingAs($b)->getJson("/api/kalender/{$this->uuid('kalender_item', $id)}")->assertNotFound();
    }

    public function test_saring_ide_dan_jumlah_per_akun(): void
    {
        [$a, $b] = [User::factory()->create(), User::factory()->create()];
        foreach ([[$a, 'aktif', 26], [$a, 'arsip', 1], [$a, 'dipakai', 1], [$b, 'arsip', 3]] as [$user, $status, $banyak]) {
            for ($i = 0; $i < $banyak; $i++) {
                DB::table('ide')->insert(['user_id' => $user->id, 'judul' => "{$status} {$i}", 'status' => $status, 'disentuh_pada' => now()]);
            }
        }
        $jumlah = ['aktif' => 26, 'arsip' => 2];

        $this->actingAs($a)->getJson('/api/ide')->assertJsonPath('data.total', 28)->assertJsonPath('data.jumlah', $jumlah);
        $this->getJson('/api/ide?status=aktif&halaman=2')->assertJsonPath('data.total', 26)
            ->assertJsonPath('data.total_halaman', 2)->assertJsonCount(1, 'data.items')->assertJsonPath('data.jumlah', $jumlah);

        $arsip = $this->getJson('/api/ide?status=arsip')->assertJsonPath('data.total', 2)->assertJsonPath('data.total_halaman', 1);
        $this->assertEqualsCanonicalizing(['arsip', 'dipakai'], $arsip->json('data.items.*.status'));

        foreach (['status=dipakai', 'status=', 'status[]=aktif'] as $salah) {
            $this->getJson("/api/ide?{$salah}")->assertUnprocessable()->assertJsonPath('kode', 'validasi_gagal');
        }

        // Saringan kosong bukan berarti belum ada ide.
        $this->actingAs($b)->getJson('/api/ide?status=aktif')->assertJsonPath('data.total', 0)
            ->assertJsonPath('data.items', [])->assertJsonPath('data.jumlah', ['aktif' => 0, 'arsip' => 3])
            ->assertJsonPath('meta.kecukupan', 'cukup');
    }

    public function test_surat_html_meloloskan_isi_pengguna_dan_tautannya_sah(): void
    {
        $dasar = config('services.frontend.url');
        $jahat = '<img src=x> & "kutip"';
        $aman = '&lt;img src=x&gt; &amp; &quot;kutip&quot;';

        $laporan = new LaporanMingguanSurat('2026-12-21', '2026-12-27', ['views' => 0], null, [$jahat, null], $jahat, false);
        $laporan->assertSeeInHtml($aman, false);
        $laporan->assertDontSeeInHtml('<img src=x', false);
        $laporan->assertSeeInHtml("href=\"{$dasar}/kanal?tab=laporan\"", false);
        $laporan->assertSeeInHtml('(judul tidak tersedia)');
        $laporan->assertSeeInText("{$dasar}/kanal?tab=laporan");

        $pengingat = new PengingatGabungan(
            ['hari' => 14, 'terakhir' => '2026-12-17'],
            [['judul' => $jahat, 'tanggal' => '2027-01-01', 'sisa' => 0]],
            [['judul' => $jahat, 'tahap' => 'riset', 'tenggat' => '2026-12-30']],
            [['judul' => $jahat, 'hari' => 31]],
            [['nama' => 'Tahun Baru', 'tanggal' => '2027-01-01', 'lagi' => 1, 'perkiraan' => false]],
            ['periode' => 'minggu', 'jumlah' => 2, 'terbit' => 1, 'sampai' => '2027-01-03'],
            [5000],
        );
        $pengingat->assertDontSeeInHtml('<img src=x', false);
        $pengingat->assertSeeInHtml('Selamat, kanal Anda mencapai 5.000 subscriber.');
        $pengingat->assertSeeInHtml("href=\"{$dasar}/kalender\"", false);
        $pengingat->assertSeeInHtml("href=\"{$dasar}/ide\"", false);

        $terputus = new KanalTerputus(Carbon::parse('2027-01-06 10:00', 'Asia/Jakarta'));
        $terputus->assertSeeInHtml('6 Januari 2027, 10.00');
        $terputus->assertSeeInHtml("href=\"{$dasar}/kanal\"", false);
    }

    public function test_laporan_menunjukkan_sumber_youtube_dan_menandai_tulisan_ai(): void
    {
        $surat = fn (bool $dariAi) => new LaporanMingguanSurat('2026-12-21', '2026-12-27', ['views' => 0], null, [], 'Narasi.', $dariAi);
        $keterangan = 'Tulisan AI ini bukan dari YouTube.';

        foreach ([true, false] as $dariAi) {
            $laporan = $surat($dariAi);
            $laporan->assertSeeInHtml('alt="YouTube"', false);
            $laporan->assertSeeInText('Sumber data: YouTube');
        }

        $surat(true)->assertSeeInHtml($keterangan);
        $surat(true)->assertSeeInText($keterangan);
        $surat(false)->assertDontSeeInHtml($keterangan);
        $surat(false)->assertDontSeeInText($keterangan);

        $email = $this->rakit($surat(true));
        $this->assertCount(2, $email->getAttachments());
        // Bagian isi dirender sebelum bingkai, jadi logo YouTube tertanam lebih dulu dari kop.
        $logo = $email->getAttachments()[0];
        $this->assertSame('inline', $logo->getDisposition());
        $this->assertSame(file_get_contents(resource_path('gambar/youtube-email.png')), $logo->getBody());
        $this->assertMatchesRegularExpression(
            '~<a href="https://www\.youtube\.com"[^>]*><img src="cid:'.preg_quote($logo->getContentId(), '~').'" width="118" height="40" alt="YouTube"~',
            (string) $email->getHtmlBody(),
        );
    }

    public function test_pengingat_menunjukkan_sumber_youtube_hanya_bila_ada_tonggak(): void
    {
        $surat = fn (int ...$tonggak) => new PengingatGabungan(['hari' => 14, 'terakhir' => '2026-12-17'], [], [], [], [], null, array_values($tonggak));

        $surat(1000)->assertSeeInHtml('alt="YouTube"', false);
        $surat(1000)->assertSeeInText('Sumber data: YouTube');
        $surat()->assertDontSeeInHtml('alt="YouTube"', false);
        $surat()->assertDontSeeInText('Sumber data: YouTube');

        // Dua tonggak sekaligus tetap satu logo.
        $this->assertCount(2, $this->rakit($surat(1000, 5000))->getAttachments());
        $this->assertCount(1, $this->rakit($surat())->getAttachments());
    }

    /** Mailer 'array': surat dirakit utuh tanpa dikirim ke mana pun. */
    private function rakit(Mailable $surat): Email
    {
        $email = Mail::mailer('array')->to('uji@example.test')->send($surat)?->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $email);

        return $email;
    }

    public function test_logo_kop_surat_ditanam_bukan_ditautkan(): void
    {
        // Mailer 'array': surat dirakit utuh tanpa dikirim ke mana pun.
        $email = Mail::mailer('array')->to('uji@example.test')
            ->send(new KanalTerputus(Carbon::parse('2027-01-06 10:00', 'Asia/Jakarta')))
            ?->getOriginalMessage();

        $this->assertInstanceOf(Email::class, $email);
        $this->assertCount(1, $email->getAttachments());
        $logo = $email->getAttachments()[0];
        $this->assertSame('inline', $logo->getDisposition());
        $this->assertStringContainsString('src="cid:'.$logo->getContentId().'"', (string) $email->getHtmlBody());
        $this->assertStringContainsString('alt="Creator Assistant"', (string) $email->getHtmlBody());
    }
}
