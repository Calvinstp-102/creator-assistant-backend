<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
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
