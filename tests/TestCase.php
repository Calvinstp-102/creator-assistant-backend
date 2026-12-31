<?php

namespace Tests;

use App\Ai\PenyediaAi;
use App\Ai\PenyediaTiruan;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Uji tidak boleh memanggil Google sungguhan.
        Http::preventStrayRequests();

        // Klien SDK tidak lewat Http: model selalu tiruan, pengiriman mati kecuali uji menyalakannya.
        $this->app->instance(PenyediaAi::class, new PenyediaTiruan);
        // Bila uji memilih smtp, tujuannya port tertutup di mesin ini, tanpa kredensial.
        config([
            'ai.kunci' => null,
            'laporan.pengiriman_aktif' => false,
            'mail.mailers.smtp.url' => null,
            'mail.mailers.smtp.host' => '127.0.0.1',
            'mail.mailers.smtp.port' => 1,
            'mail.mailers.smtp.username' => null,
            'mail.mailers.smtp.password' => null,
        ]);
    }

    protected function tearDown(): void
    {
        // Controller memanggil set_time_limit; di Windows batasnya waktu nyata dan terbawa ke seluruh proses uji.
        set_time_limit(0);

        parent::tearDown();
    }

    public function createApplication(): Application
    {
        $app = parent::createApplication();

        // Diperiksa sebelum trait seperti RefreshDatabase sempat mengosongkan DB.
        self::pastikanDbUji($app);

        if ($app->make('config')->get('mail.default') !== 'array') {
            throw new RuntimeException('Uji dibatalkan: pengirim email bukan array.');
        }

        return $app;
    }

    public static function pastikanDbUji(Application $app): void
    {
        $nama = $app->make('db')->connection()->getDatabaseName();

        if (! str_ends_with($nama, '_test')) {
            throw new RuntimeException("Uji dibatalkan: basis data \"{$nama}\" tidak berakhiran _test.");
        }
    }
}
