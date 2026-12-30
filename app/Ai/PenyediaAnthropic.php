<?php

namespace App\Ai;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Messages\OutputConfig\Effort;
use Anthropic\Messages\TextBlock;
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

    public function hasilkan(string $sistem, string $isi): JawabanAi
    {
        // try-catch: galat diringkas jadi "mungkin tertagih atau tidak" untuk pembukuan biaya.
        try {
            // Kunci dan alamat eksplisit: SDK tidak boleh mengambilnya dari lingkungan atau profil mesin.
            $klien = new Client(
                apiKey: (string) config('ai.kunci'),
                baseUrl: (string) config('ai.alamat'),
                requestOptions: [
                    'transporter' => $this->pengirim
                        ?? new GuzzleClient(['timeout' => (float) config('ai.batas_waktu'), 'connect_timeout' => 5]),
                    'maxRetries' => (int) config('ai.percobaan_ulang'),
                ],
            );

            $pesan = $klien->messages->create(
                maxTokens: (int) config('ai.maks_token'),
                messages: [['role' => 'user', 'content' => $isi]],
                model: (string) config('ai.model'),
                outputConfig: ['effort' => Effort::from((string) config('ai.effort'))],
                system: $sistem,
            );
        } catch (APIStatusException $e) {
            // 4xx = ditolak sebelum diproses; 408 dan 5xx tidak pasti.
            $status = (int) $e->status;

            throw new GalatAi($status >= 500 || $status === 408, "status {$status}");
        } catch (APIConnectionException $e) {
            throw new GalatAi(! $this->belumTerkirim($e), 'sambungan');
        } catch (Throwable $e) {
            throw new GalatAi(true, $e::class);
        }

        $teks = '';

        // Bisa didahului blok thinking.
        foreach ($pesan->content as $blok) {
            if ($blok instanceof TextBlock) {
                $teks .= $blok->text;
            }
        }

        $pakai = $pesan->usage;

        return new JawabanAi(
            trim($teks),
            $pesan->stopReason,
            $pakai->inputTokens,
            $pakai->outputTokens,
            (int) $pakai->cacheCreationInputTokens,
            (int) $pakai->cacheReadInputTokens,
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
