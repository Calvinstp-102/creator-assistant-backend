<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class GalatApiTest extends TestCase
{
    public function test_rute_tak_dikenal_404(): void
    {
        $this->get('/api/tidak-ada')
            ->assertNotFound()
            ->assertExactJson(['kode' => 'tidak_ditemukan', 'pesan' => 'Data atau alamat tidak ditemukan.']);
    }

    public function test_metode_salah_405(): void
    {
        $this->postJson('/api/kesehatan')
            ->assertStatus(405)
            ->assertJsonPath('kode', 'metode_tidak_diizinkan');
    }

    public function test_validasi_422(): void
    {
        Route::post('/api/uji-validasi', fn (Request $request) => $request->validate(['nama' => 'required']));

        $this->postJson('/api/uji-validasi')
            ->assertStatus(422)
            ->assertJsonPath('kode', 'validasi_gagal')
            ->assertJsonStructure(['kode', 'pesan']);
    }

    public function test_batas_laju_429_membawa_retry_after(): void
    {
        config(['cache.default' => 'array']);
        Route::middleware('throttle:1,1')->get('/api/uji-laju', fn () => []);

        $this->getJson('/api/uji-laju')->assertOk();
        $this->getJson('/api/uji-laju')
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('kode', 'terlalu_banyak_permintaan');
    }

    public function test_503_dari_abort(): void
    {
        Route::get('/api/uji-mati', fn () => abort(503, 'rahasia internal'));

        $this->getJson('/api/uji-mati')
            ->assertStatus(503)
            ->assertExactJson(['kode' => 'layanan_tidak_tersedia', 'pesan' => 'Layanan sedang tidak tersedia.']);
    }

    public function test_500_tanpa_detail_walau_debug_menyala(): void
    {
        config(['app.debug' => true]);
        Route::get('/api/uji-rusak', fn () => throw new RuntimeException('rahasia internal'));

        $this->getJson('/api/uji-rusak')
            ->assertStatus(500)
            ->assertExactJson(['kode' => 'galat_server', 'pesan' => 'Terjadi kesalahan di server.']);
    }
}
