<?php

namespace App\Models;

use App\Isolasi\MilikPengguna;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property int $kanal_id
 * @property string|null $judul
 * @property string|null $judul_pada
 * @property Carbon $dibuat_pada
 * @property Carbon $diperbarui_pada
 */
class Percakapan extends Model
{
    use MilikPengguna;

    public $timestamps = false;

    protected $table = 'percakapan';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['user_id' => 'integer', 'kanal_id' => 'integer', 'dibuat_pada' => 'datetime', 'diperbarui_pada' => 'datetime'];
    }

    /**
     * @return array{id: int, judul: string|null, diperbarui_pada: string}
     */
    public function ringkas(): array
    {
        return ['id' => $this->id, 'judul' => $this->judul, 'diperbarui_pada' => $this->diperbarui_pada->toIso8601String()];
    }
}
