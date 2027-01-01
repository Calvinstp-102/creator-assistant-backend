<?php

namespace App\Models\Laporan;

use App\Isolasi\MilikPengguna;
use App\Models\Umum\BerUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property int $kanal_id
 * @property string $minggu
 * @property string $sampai
 * @property array{minggu_ini: array<string, int|null>, minggu_lalu: array<string, int|null>|null, video: list<int>} $angka
 * @property string|null $narasi
 * @property bool $narasi_dari_ai
 * @property Carbon|null $narasi_dibuat_pada
 * @property Carbon|null $diklaim_pada
 * @property Carbon|null $terkirim_pada
 * @property int $percobaan
 */
class LaporanMingguan extends Model
{
    use BerUuid, MilikPengguna;

    public $timestamps = false;

    protected $table = 'laporan_mingguan';

    protected $guarded = [];

    /**
     * Urutan kunci tetap; jsonb tidak mempertahankannya.
     *
     * @param  array<string, int|null>|null  $angka
     * @return array<string, int|null>|null
     */
    public static function urutAngka(?array $angka): ?array
    {
        return $angka === null ? null : [
            'views' => $angka['views'] ?? null,
            'menit_ditonton' => $angka['menit_ditonton'] ?? null,
            'sub_masuk' => $angka['sub_masuk'] ?? null,
            'sub_keluar' => $angka['sub_keluar'] ?? null,
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'kanal_id' => 'integer',
            'angka' => 'array',
            'narasi_dari_ai' => 'boolean',
            'narasi_dibuat_pada' => 'datetime',
            'diklaim_pada' => 'datetime',
            'terkirim_pada' => 'datetime',
            'percobaan' => 'integer',
        ];
    }
}
