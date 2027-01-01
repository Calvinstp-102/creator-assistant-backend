<?php

namespace App\Models\Laporan;

use App\Isolasi\MilikPengguna;
use App\Models\Umum\BerUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property string $jenis
 * @property array<string, int|string|bool> $data
 * @property Carbon|null $dibaca_pada
 * @property Carbon $dibuat_pada
 */
class Notifikasi extends Model
{
    use BerUuid, MilikPengguna;

    public const LAPORAN_SIAP = 'laporan_siap';

    public const LAMA_TIDAK_UPLOAD = 'lama_tidak_upload';

    public const KANAL_TERPUTUS = 'kanal_terputus';

    public const JADWAL_DEKAT = 'jadwal_dekat';

    public const TAHAP_TENGGAT = 'tahap_tenggat';

    public const IDE_LAMA = 'ide_lama';

    public const MOMEN_DEKAT = 'momen_dekat';

    public const TARGET_BELUM = 'target_belum';

    public const TONGGAK_SUBSCRIBER = 'tonggak_subscriber';

    /** Jenis yang dikirim lewat email pengingat gabungan. */
    public const PENGINGAT = [
        self::LAMA_TIDAK_UPLOAD, self::JADWAL_DEKAT, self::TAHAP_TENGGAT, self::IDE_LAMA,
        self::MOMEN_DEKAT, self::TARGET_BELUM, self::TONGGAK_SUBSCRIBER,
    ];

    /** Lebih tua dari ini tidak lagi diemail. */
    public const HARI_MASIH_DIEMAIL = 3;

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
