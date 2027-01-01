<?php

namespace App\Models\Kanal;

use App\Isolasi\MilikPengguna;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $kanal_id
 * @property string $status
 * @property string|null $sebab
 */
class RekamJalan extends Model
{
    use MilikPengguna;

    public const BERJALAN = 'berjalan';

    public const SUKSES = 'sukses';

    /** Angka kanal tersimpan, angka harian per video belum. */
    public const SEBAGIAN = 'sebagian';

    public const GAGAL = 'gagal';

    /** Lama riwayat jalan disimpan. */
    public const HARI_SIMPAN = 30;

    public $timestamps = false;

    protected $table = 'rekam_jalan';

    protected $guarded = [];
}
