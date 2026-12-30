<?php

namespace App\Models;

use App\Isolasi\MilikPengguna;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property string $jenis
 * @property array<string, int|string> $data
 * @property Carbon|null $dibaca_pada
 * @property Carbon $dibuat_pada
 */
class Notifikasi extends Model
{
    use MilikPengguna;

    public const LAPORAN_SIAP = 'laporan_siap';

    public const LAMA_TIDAK_UPLOAD = 'lama_tidak_upload';

    public const KANAL_TERPUTUS = 'kanal_terputus';

    public const JADWAL_DEKAT = 'jadwal_dekat';

    public $timestamps = false;

    protected $table = 'notifikasi';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'data' => 'array',
            'dibaca_pada' => 'datetime',
            'dibuat_pada' => 'datetime',
        ];
    }
}
