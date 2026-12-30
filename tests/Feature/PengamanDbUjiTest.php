<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class PengamanDbUjiTest extends TestCase
{
    public function test_uji_memakai_basis_data_uji(): void
    {
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('creator_assistant_test', DB::connection()->getDatabaseName());
    }

    public function test_menolak_basis_data_tanpa_akhiran_test(): void
    {
        config(['database.connections.pgsql.database' => 'creator_assistant']);
        DB::purge();

        $this->expectException(RuntimeException::class);

        self::pastikanDbUji($this->app);
    }
}
