<?php

namespace App\Models\Umum;

use App\Isolasi\MilikPengguna;
use Illuminate\Database\Eloquent\Model;

/**
 * Sakelar modul milik satu pengguna. Tidak ada baris berarti menyala.
 *
 * @property int $modul_id
 * @property bool $aktif
 */
class ModulPengguna extends Model
{
    use BerUuid, MilikPengguna;

    protected $table = 'modul_pengguna';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['modul_id' => 'integer', 'aktif' => 'boolean'];
    }
}
