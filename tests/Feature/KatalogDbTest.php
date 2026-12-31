<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Aturan basis data, diperiksa terhadap katalog PostgreSQL. */
class KatalogDbTest extends TestCase
{
    use RefreshDatabase;

    /** Bawaan Laravel. Tabel lain dianggap tabel aplikasi, jadi tabel baru ikut diperiksa. */
    public const TABEL_LARAVEL = ['cache', 'cache_locks', 'failed_jobs', 'job_batches', 'jobs', 'migrations', 'password_reset_tokens', 'sessions'];

    public function test_tidak_ada_foreign_key(): void
    {
        $ada = DB::select("select conrelid::regclass::text || '.' || conname as nama from pg_constraint
            where contype = 'f' and connamespace = current_schema()::regnamespace");

        $this->assertSame([], array_column($ada, 'nama'));
    }

    public function test_semua_tabel_aplikasi_ber_uuid_unik(): void
    {
        $tabel = array_values(array_diff(
            array_column(DB::select('select tablename from pg_tables where schemaname = current_schema()'), 'tablename'),
            self::TABEL_LARAVEL,
        ));
        // Kolom uuid wajib, berbawaan uuidv7(), dan punya indeks unik sendiri.
        $sah = array_column(DB::select("select c.table_name from information_schema.columns c
            where c.table_schema = current_schema() and c.column_name = 'uuid' and c.data_type = 'uuid'
                and c.is_nullable = 'NO' and c.column_default = 'uuidv7()'
                and exists (select 1 from pg_indexes i where i.schemaname = c.table_schema and i.tablename = c.table_name
                    and i.indexdef like 'CREATE UNIQUE INDEX % (uuid)')"), 'table_name');

        $this->assertNotEmpty($tabel);
        $this->assertSame([], array_values(array_diff($tabel, $sah)));
    }
}
