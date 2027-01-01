<?php

namespace App\Models\Umum;

use Illuminate\Database\Eloquent\Model;

/**
 * Menu dan sub menu (dua tingkat), berlaku untuk semua akun. Tanpa modul dan alamat = kepala kelompok.
 *
 * @property int $id
 * @property int|null $induk_id
 * @property int|null $modul_id
 * @property string $nama
 * @property string|null $alamat
 * @property string|null $ikon
 * @property int $urut
 * @property bool $aktif
 */
class Menu extends Model
{
    use BerUuid;

    protected $table = 'menu';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['induk_id' => 'integer', 'modul_id' => 'integer', 'urut' => 'integer', 'aktif' => 'boolean'];
    }
}
