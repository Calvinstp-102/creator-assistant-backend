<?php

namespace App\Ai;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Messages\AssistantMessageParam;
use Anthropic\Messages\OutputConfig\Effort;
use Anthropic\Messages\TextBlock;
use Anthropic\Messages\Tool;
use Anthropic\Messages\ToolUseBlock;
use Anthropic\Messages\UserMessageParam;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use Psr\Http\Client\ClientInterface;
use Throwable;

class PenyediaAnthropic implements PenyediaAi
{
    public function __construct(private readonly ?ClientInterface $pengirim = null) {}

    public function siap(): bool
    {
        return (string) config('ai.kunci') !== '';
    }

    public function hasilkan(string $sistem, string $isi, ?int $maksToken = null, ?int $batasWaktu = null): JawabanAi
    {
        return $this->kirim($sistem, [['role' => 'user', 'content' => $isi]], [], $maksToken, $batasWaktu)->jawaban;
    }

    /** Chat: diulang sekali hanya bila permintaan pasti belum terkirim, jadi tidak tertagih dua kali. */
    public function putaran(string $sistem, array $pesan, array $alat, ?int $maksToken = null, ?int $batasWaktu = null): PutaranAi
    {
        // try-catch: percobaan ulang; narasi laporan (hasilkan) tidak lewat sini.
        try {
            return $this->kirim($sistem, $pesan, $alat, $maksToken, $batasWaktu);
        } catch (GalatAi $e) {
            if (! $e->belumTerkirim) {
                throw $e;
            }

            return $this->kirim($sistem, $pesan, $alat, $maksToken, $batasWaktu);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $pesan
     * @param  list<array<string, mixed>>  $alat
     */
    private function kirim(string $sistem, array $pesan, array $alat, ?int $maksToken, ?int $batasWaktu): PutaranAi
    {
        // try-catch: galat diringkas jadi "mungkin tertagih atau tidak" untuk pembukuan biaya.
        try {
            // Kunci dan alamat eksplisit: SDK tidak boleh mengambilnya dari lingkungan atau profil mesin.
            $klien = new Client(
                apiKey: (string) config('ai.kunci'),
                baseUrl: (string) config('ai.alamat'),
                requestOptions: [
                    'transporter' => $this->pengirim
                        ?? new GuzzleClient(['timeout' => (float) ($batasWaktu ?? config('ai.batas_waktu')), 'connect_timeout' => 5]),
                    'maxRetries' => (int) config('ai.percobaan_ulang'),
                ],
            );

            $balasan = $klien->messages->create(
                maxTokens: $maksToken ?? (int) config('ai.maks_token'),
                messages: array_map(
                    fn (array $p) => $p['role'] === 'assistant' ? AssistantMessageParam::fromArray($p) : UserMessageParam::fromArray($p),
                    $pesan,
                ),
                model: (string) config('ai.model'),
                outputConfig: ['effort' => Effort::from((string) config('ai.effort'))],
                system: $sistem,
                tools: $alat === [] ? null : array_map(Tool::fromArray(...), $alat),
            );
        } catch (APIStatusException $e) {
            // 4xx = ditolak sebelum diproses; 408 dan 5xx tidak pasti.
            $status = (int) $e->status;

            throw new GalatAi($status >= 500 || $status === 408, "status {$status}");
        } catch (APIConnectionException $e) {
            $belum = $this->belumTerkirim($e);

            throw new GalatAi(! $belum, 'sambungan', $belum);
        } catch (Throwable $e) {
            throw new GalatAi(true, $e::class);
        }

        $teks = '';
        $panggilan = [];

        // Bisa didahului blok thinking.
        foreach ($balasan->content as $blok) {
            if ($blok instanceof TextBlock) {
                $teks .= $blok->text;
            } elseif ($blok instanceof ToolUseBlock) {
                $panggilan[] = ['id' => $blok->id, 'nama' => $blok->name, 'input' => $blok->input];
            }
        }

        $pakai = $balasan->usage;

        return new PutaranAi(
            new JawabanAi(
                trim($teks),
                $balasan->stopReason,
                $pakai->inputTokens,
                $pakai->outputTokens,
                (int) $pakai->cacheCreationInputTokens,
                (int) $pakai->cacheReadInputTokens,
            ),
            $balasan->content,
            $panggilan,
        );
    }

    /** ConnectException Guzzle: gagal sebelum permintaan terkirim (DNS, sambungan, TLS). */
    private function belumTerkirim(Throwable $e): bool
    {
        for ($sebab = $e->getPrevious(); $sebab !== null; $sebab = $sebab->getPrevious()) {
            if ($sebab instanceof ConnectException) {
                return true;
            }
        }

        return false;
    }
}
