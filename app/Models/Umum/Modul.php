<?php

namespace App\Models\Umum;

use Illuminate\Database\Eloquent\Model;

/**
 * Daftar modul, berlaku untuk semua akun (bukan milik pengguna).
 *
 * @property int $id
 * @property string $kode
 * @property string $nama
 * @property bool $aktif
 * @property bool $wajib
 * @property int|null $butuh_id
 * @property bool $bawaan
 * @property int $urut
 */
class Modul extends Model
{
    use BerUuid;

    protected $table = 'modul';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['aktif' => 'boolean', 'wajib' => 'boolean', 'butuh_id' => 'integer', 'bawaan' => 'boolean', 'urut' => 'integer'];
    }
}
