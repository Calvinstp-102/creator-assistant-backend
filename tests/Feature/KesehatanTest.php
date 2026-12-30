<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class KesehatanTest extends TestCase
{
    public function test_sehat_bila_basis_data_tersambung(): void
    {
        $this->getJson('/api/kesehatan')
            ->assertOk()
            ->assertJsonPath('data.status', 'sehat')
            ->assertJsonPath('meta.kecukupan', 'cukup')
            ->assertJsonStructure(['data', 'meta' => ['data_sampai', 'kecukupan']]);
    }

    public function test_503_tanpa_detail_bila_basis_data_mati(): void
    {
        // Port 1 tidak didengarkan siapa pun.
        config(['database.connections.pgsql.port' => 1]);
        DB::purge();

        $this->getJson('/api/kesehatan')
            ->assertStatus(503)
            ->assertExactJson([
                'kode' => 'basis_data_tidak_tersedia',
                'pesan' => 'Basis data tidak dapat dihubungi.',
            ]);
    }
}
