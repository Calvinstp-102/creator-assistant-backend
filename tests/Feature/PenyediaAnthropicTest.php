<?php

namespace Tests\Feature;

use App\Ai\GalatAi;
use App\Ai\PenyediaAnthropic;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** HTTP tiruan: tidak ada yang keluar dari mesin. */
class PenyediaAnthropicTest extends TestCase
{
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
