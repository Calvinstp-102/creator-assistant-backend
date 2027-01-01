<?php

namespace App\Models\Episode;

use App\Isolasi\MilikPengguna;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property int $kalender_item_id
 * @property string $tahap
 * @property string $tenggat
 * @property Carbon|null $selesai_pada
 * @property list<array{teks: string, selesai: bool}> $daftar_periksa
 */
class TahapPersiapan extends Model
{
    use MilikPengguna;

    /** Urutan tampil. */
    public const URUTAN = ['riset', 'rekam', 'edit', 'unggah', 'klip', 'bagikan'];

    /** Tenggat bawaan: sekian hari sebelum jadwal. */
    public const SEBELUM_TAYANG = ['riset' => 7, 'rekam' => 5, 'edit' => 3, 'unggah' => 1];

    /** Tenggat: sekian hari sesudah terbit. */
    public const SESUDAH_TERBIT = ['klip' => 1, 'bagikan' => 2];

    public const DAFTAR_BAWAAN = [
        'riset' => ['Tentukan pokok bahasan', 'Kumpulkan referensi', 'Susun kerangka'],
        'rekam' => ['Siapkan alat dan lokasi', 'Rekam sesuai kerangka', 'Periksa suara dan gambar'],
        'edit' => ['Buang bagian yang tidak perlu', 'Rapikan suara', 'Buat thumbnail'],
        'unggah' => ['Tulis judul dan deskripsi', 'Pasang thumbnail', 'Atur jadwal tayang'],
        'klip' => ['Pilih momen terbaik', 'Potong jadi klip pendek'],
        'bagikan' => ['Bagikan ke media sosial', 'Balas komentar awal'],
    ];

    public $timestamps = false;

    protected $table = 'tahap_persiapan';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['selesai_pada' => 'datetime', 'daftar_periksa' => 'array'];
    }

    /**
     * Tanpa daftar periksa, untuk kalender bulanan.
     *
     * @return array{tahap: string, tenggat: string, selesai_pada: string|null}
     */
    public function ringkasJadwal(): array
    {
        return [
            'tahap' => $this->tahap,
            'tenggat' => $this->tenggat,
            'selesai_pada' => $this->selesai_pada?->toIso8601String(),
        ];
    }

    /**
     * @return array{tahap: string, tenggat: string, selesai_pada: string|null, daftar_periksa: list<array{teks: string, selesai: bool}>}
     */
    public function ringkas(): array
    {
        return [
            ...$this->ringkasJadwal(),
            // jsonb tidak menjaga urutan kunci.
            'daftar_periksa' => array_map(
                fn (array $b): array => ['teks' => $b['teks'], 'selesai' => $b['selesai']],
                $this->daftar_periksa,
            ),
        ];
    }
}
