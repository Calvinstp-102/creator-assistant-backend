<?php

namespace Tests\Feature;

use App\Models\Akun\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SusunanWidgetTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/susunan-widget';

    private const BUATAN = [
        'jenis' => 'buatan', 'lebar' => 6, 'judul' => 'Subscriber <baru>', 'angka' => 'sub_masuk',
        'bentuk' => 'batang', 'rentang' => 28,
    ];

    public function test_simpan_baca_ganti_dan_kembali_ke_bawaan(): void
    {
        $this->actingAs(User::factory()->create());

        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.isi', null);

        $isi = [['jenis' => 'subhari', 'lebar' => 12], self::BUATAN, self::BUATAN, ['jenis' => 'pv', 'lebar' => 3]];
        $this->putJson(self::URL, ['isi' => $isi])->assertOk()->assertJsonPath('data.isi.1.judul', 'Subscriber <baru>');

        $tersimpan = $this->getJson(self::URL)->assertOk()->json('data.isi');
        $this->assertEquals($isi, $tersimpan);
        $this->assertSame(['subhari', 'buatan', 'buatan', 'pv'], array_column($tersimpan, 'jenis'));
        $uuid = DB::table('susunan_widget')->value('uuid');

        // Semua widget dihapus bukan berarti kembali ke bawaan.
        $this->putJson(self::URL, ['isi' => []])->assertOk()->assertJsonPath('data.isi', []);
        $this->getJson(self::URL)->assertJsonPath('data.isi', []);
        $this->assertSame([$uuid], DB::table('susunan_widget')->pluck('uuid')->all());

        $this->deleteJson(self::URL)->assertOk()->assertJsonPath('data.isi', null);
        $this->deleteJson(self::URL)->assertOk();
        $this->getJson(self::URL)->assertJsonPath('data.isi', null);
        $this->assertDatabaseCount('susunan_widget', 0);
    }

    public function test_dua_akun_terpisah_dan_tamu_ditolak(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->putJson(self::URL, ['isi' => []])->assertUnauthorized();
        $this->deleteJson(self::URL)->assertUnauthorized();

        [$a, $b] = [User::factory()->create(), User::factory()->create()];
        $this->actingAs($a)->putJson(self::URL, ['isi' => [['jenis' => 'pv', 'lebar' => 3]]])->assertOk();

        $this->actingAs($b)->getJson(self::URL)->assertJsonPath('data.isi', null);
        $this->deleteJson(self::URL)->assertOk();
        $this->assertDatabaseHas('susunan_widget', ['user_id' => $a->id]);

        $this->putJson(self::URL, ['isi' => [['jenis' => 'wt', 'lebar' => 4]]])->assertOk();
        $this->actingAs($a)->getJson(self::URL)->assertJsonPath('data.isi.0.jenis', 'pv');
        $this->assertDatabaseCount('susunan_widget', 2);
    }

    public function test_batas_dua_puluh_empat_widget_dan_judul_enam_puluh(): void
    {
        $this->actingAs(User::factory()->create());
        $widget = ['judul' => str_repeat('é', 60)] + self::BUATAN;

        $this->putJson(self::URL, ['isi' => array_fill(0, 24, $widget)])->assertOk()->assertJsonCount(24, 'data.isi');
        $this->putJson(self::URL, ['isi' => array_fill(0, 25, $widget)])->assertStatus(422);
    }

    /**
     * @return array<string, array{array<mixed>}>
     */
    public static function badanDitolak(): array
    {
        $satu = fn (array $w): array => [['isi' => [$w]]];
        $pv = ['jenis' => 'pv', 'lebar' => 3];
        $tanpa = fn (string $kunci): array => array_diff_key(self::BUATAN, [$kunci => true]);

        return [
            'tanpa isi' => [[]],
            'isi null' => [['isi' => null]],
            'isi teks' => [['isi' => 'pv']],
            'isi objek' => [['isi' => ['a' => $pv]]],
            'kunci badan' => [['isi' => [], 'user_id' => 1]],
            'widget bukan objek' => [['isi' => ['pv']]],
            'widget kosong' => $satu([]),
            'bawaan ganda' => [['isi' => [$pv, ['jenis' => 'pv', 'lebar' => 6]]]],
            'jenis asing' => $satu(['jenis' => 'penonton', 'lebar' => 3]),
            'jenis larik' => $satu(['jenis' => ['pv'], 'lebar' => 3]),
            'tanpa lebar' => $satu(['jenis' => 'pv']),
            'lebar 5' => $satu(['jenis' => 'pv', 'lebar' => 5]),
            'lebar larik' => $satu(['jenis' => 'pv', 'lebar' => [3]]),
            'kunci asing' => $satu($pv + ['warna' => 'merah']),
            'bawaan berjudul' => $satu($pv + ['judul' => 'x']),
            'bawaan berjudul null' => $satu($pv + ['judul' => null]),
            'buatan kunci asing' => $satu(self::BUATAN + ['warna' => 'merah']),
            'tanpa judul' => $satu($tanpa('judul')),
            'judul spasi' => $satu(['judul' => '   '] + self::BUATAN),
            'judul 61' => $satu(['judul' => str_repeat('a', 61)] + self::BUATAN),
            'judul dua baris' => $satu(['judul' => "a\nb"] + self::BUATAN),
            'judul angka' => $satu(['judul' => 7] + self::BUATAN),
            'tanpa angka' => $satu($tanpa('angka')),
            'angka asing' => $satu(['angka' => 'pendapatan'] + self::BUATAN),
            'tanpa bentuk' => $satu($tanpa('bentuk')),
            'bentuk asing' => $satu(['bentuk' => 'pai'] + self::BUATAN),
            'tanpa rentang' => $satu($tanpa('rentang')),
            'rentang 14' => $satu(['rentang' => 14] + self::BUATAN),
        ];
    }

    /**
     * @param  array<mixed>  $badan
     */
    #[DataProvider('badanDitolak')]
    public function test_isian_di_luar_daftar_ditolak_tanpa_mengubah_yang_tersimpan(array $badan): void
    {
        $this->actingAs(User::factory()->create());
        $this->putJson(self::URL, ['isi' => [['jenis' => 'wt', 'lebar' => 4]]])->assertOk();

        $this->putJson(self::URL, $badan)->assertStatus(422)->assertJsonPath('kode', 'validasi_gagal');

        $this->getJson(self::URL)->assertJsonPath('data.isi.0.jenis', 'wt')->assertJsonCount(1, 'data.isi');
    }
}
