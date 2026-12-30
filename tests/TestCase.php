<?php

namespace Tests;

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
    }

    public function createApplication(): Application
    {
        $app = parent::createApplication();

        // Diperiksa sebelum trait seperti RefreshDatabase sempat mengosongkan DB.
        self::pastikanDbUji($app);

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
