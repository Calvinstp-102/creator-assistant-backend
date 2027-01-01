<?php

namespace Tests\Feature;

use App\Ai\GalatAi;
use App\Ai\PenyediaAnthropic;
use App\Http\Controllers\Tanya\Helper\AlatChat;
use App\Models\Akun\User;
use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** HTTP tiruan: tidak ada yang keluar dari mesin. */
class PenyediaAnthropicTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['ai.kunci' => 'kunci-palsu']);
    }

    public function test_parameter_permintaan_dan_teks_sesudah_thinking(): void
    {
        $mock = new MockHandler([new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5',
            'content' => [['type' => 'thinking', 'thinking' => '', 'signature' => 's'], ['type' => 'text', 'text' => 'Halo.']],
            'stop_reason' => 'end_turn', 'stop_sequence' => null,
            'usage' => ['input_tokens' => 12, 'output_tokens' => 34],
        ]))]);

        $jawaban = $this->penyedia($mock)->hasilkan('sistem', 'isi');

        $this->assertSame(['Halo.', 'end_turn', 12, 34], [$jawaban->teks, $jawaban->stopReason, $jawaban->tokenMasuk, $jawaban->tokenKeluar]);
        $permintaan = $mock->getLastRequest();
        $this->assertNotNull($permintaan);
        $this->assertSame('https://api.anthropic.com/v1/messages', (string) $permintaan->getUri());
        $this->assertEquals([
            'model' => 'claude-haiku-5-5',
            'max_tokens' => 2000,
            'output_config' => ['effort' => 'low'],
            'system' => 'sistem',
            'messages' => [['role' => 'user', 'content' => 'isi']],
        ], json_decode((string) $permintaan->getBody(), true));
    }

    public function test_loop_alat_mengirim_balik_blok_apa_adanya(): void
    {
        $balasan = fn (string $stop, array $isi) => new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5',
            'content' => $isi, 'stop_reason' => $stop, 'stop_sequence' => null,
            'usage' => ['input_tokens' => 1, 'output_tokens' => 2],
        ]));
        $mock = new MockHandler([
            $balasan('tool_use', [
                ['type' => 'thinking', 'thinking' => '', 'signature' => 'tanda'],
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'jadwal_konten', 'input' => (object) []],
            ]),
            $balasan('end_turn', [['type' => 'text', 'text' => 'Selesai.']]),
        ]);
        $penyedia = $this->penyedia($mock);
        // Daftar alat mengikuti sakelar modul pengguna.
        $this->actingAs(User::factory()->create());
        $alat = app(AlatChat::class)->definisi();
        $pesan = [['role' => 'user', 'content' => 'isi']];

        $satu = $penyedia->putaran('sistem', $pesan, $alat);
        $this->assertSame([['id' => 'toolu_1', 'nama' => 'jadwal_konten', 'input' => []]], $satu->panggilan);
        $pesan[] = ['role' => 'assistant', 'content' => $satu->isi];
        $pesan[] = ['role' => 'user', 'content' => [['type' => 'tool_result', 'toolUseID' => 'toolu_1', 'content' => '{}']]];
        $penyedia->putaran('sistem', $pesan, $alat);

        $kirim = json_decode((string) $mock->getLastRequest()?->getBody());
        $this->assertSame('jadwal_konten', $kirim->tools[3]->name);
        $this->assertEquals((object) [], $kirim->tools[3]->input_schema->properties);
        $this->assertFalse($kirim->tools[3]->input_schema->additionalProperties);
        $this->assertSame(['id'], $kirim->tools[2]->input_schema->required);
        $this->assertEquals((object) ['type' => 'thinking', 'thinking' => '', 'signature' => 'tanda'], $kirim->messages[1]->content[0]);
        $this->assertEquals((object) [], $kirim->messages[1]->content[1]->input);
        $this->assertSame('toolu_1', $kirim->messages[2]->content[0]->tool_use_id);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function kegagalan(): array
    {
        return [
            'ditolak 400' => ['400', false],
            'batas laju' => ['429', false],
            'galat server' => ['500', true],
            'tidak tersambung' => ['sambung', false],
            'waktu habis' => ['waktu', true],
        ];
    }

    #[DataProvider('kegagalan')]
    public function test_kegagalan_dibedakan_menurut_kemungkinan_tertagih(string $jenis, bool $tertagih): void
    {
        $permintaan = new Request('POST', 'https://api.anthropic.com/v1/messages');
        $mock = new MockHandler([match ($jenis) {
            'sambung' => new ConnectException('gagal', $permintaan),
            'waktu' => new NetworkTimeoutException('habis', $permintaan),
            default => new Response((int) $jenis, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"x","message":"y"}}'),
        }]);

        try {
            $this->penyedia($mock)->hasilkan('sistem', 'isi');
            $this->fail('Seharusnya gagal.');
        } catch (GalatAi $e) {
            $this->assertSame($tertagih, $e->mungkinTertagih);
        }

        // Tanpa percobaan ulang: antrean tiruan hanya satu.
        $this->assertSame(0, $mock->count());
    }

    public function test_putaran_diulang_sekali_hanya_bila_belum_terkirim(): void
    {
        $permintaan = new Request('POST', 'https://api.anthropic.com/v1/messages');
        $putus = new ConnectException('gagal', $permintaan);
        $berhasil = new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5',
            'content' => [['type' => 'text', 'text' => 'Halo.']], 'stop_reason' => 'end_turn', 'stop_sequence' => null,
            'usage' => ['input_tokens' => 1, 'output_tokens' => 2],
        ]));
        $pesan = [['role' => 'user', 'content' => 'isi']];

        $mock = new MockHandler([$putus, $berhasil]);
        $this->assertSame('Halo.', $this->penyedia($mock)->putaran('sistem', $pesan, [])->jawaban->teks);
        $this->assertSame(0, $mock->count());

        // Dua kali putus: berhenti; yang ketiga tidak dipakai.
        $mock = new MockHandler([$putus, $putus, $berhasil]);
        $this->assertFalse($this->galat(fn () => $this->penyedia($mock)->putaran('sistem', $pesan, []))->mungkinTertagih);
        $this->assertSame(1, $mock->count());

        $mock = new MockHandler([new NetworkTimeoutException('habis', $permintaan), $berhasil]);
        $this->assertTrue($this->galat(fn () => $this->penyedia($mock)->putaran('sistem', $pesan, []))->mungkinTertagih);
        $this->assertSame(1, $mock->count());

        // Narasi laporan tidak diulang.
        $mock = new MockHandler([$putus, $berhasil]);
        $this->galat(fn () => $this->penyedia($mock)->hasilkan('sistem', 'isi'));
        $this->assertSame(1, $mock->count());
    }

    private function galat(Closure $panggil): GalatAi
    {
        try {
            $panggil();
        } catch (GalatAi $e) {
            return $e;
        }

        $this->fail('Seharusnya gagal.');
    }

    public function test_tanpa_kunci_tidak_siap(): void
    {
        config(['ai.kunci' => '']);

        $this->assertFalse((new PenyediaAnthropic)->siap());
    }

    private function penyedia(MockHandler $mock): PenyediaAnthropic
    {
        return new PenyediaAnthropic(new Client(['handler' => HandlerStack::create($mock), 'http_errors' => false]));
    }
}
