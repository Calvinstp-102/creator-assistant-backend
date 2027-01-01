<?php

namespace App\Models\Akun;

use App\Isolasi\MilikPengguna;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $hari_tanpa_upload
 * @property bool $email_laporan
 * @property bool $email_pengingat
 * @property bool $email_kanal_terputus
 * @property int|null $target_jumlah
 * @property string $target_periode
 * @property bool $ingatkan_momen
 */
class Pengaturan extends Model
{
    use MilikPengguna;

    public const BAWAAN = [
        'hari_tanpa_upload' => 14,
        'email_laporan' => true,
        'email_pengingat' => true,
        'email_kanal_terputus' => true,
        'target_jumlah' => null,
        'target_periode' => 'minggu',
        'ingatkan_momen' => true,
    ];

    protected $table = 'pengaturan';

    protected $guarded = [];

    protected $attributes = self::BAWAAN;

    /** Pengaturan pengguna aktif, bawaan bila belum pernah disimpan. */
    public static function aktif(): self
    {
        return self::query()->first() ?? new self;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'hari_tanpa_upload' => 'integer',
            'email_laporan' => 'boolean',
            'email_pengingat' => 'boolean',
            'email_kanal_terputus' => 'boolean',
            'target_jumlah' => 'integer',
            'ingatkan_momen' => 'boolean',
        ];
    }
}
