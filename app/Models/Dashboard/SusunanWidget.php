<?php

namespace App\Models\Dashboard;

use App\Isolasi\MilikPengguna;
use App\Models\Umum\BerUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * Susunan widget halaman Data milik satu pengguna.
 *
 * @property list<array<string, mixed>> $isi
 */
class SusunanWidget extends Model
{
    use BerUuid, MilikPengguna;

    protected $table = 'susunan_widget';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['isi' => 'array'];
    }
}
