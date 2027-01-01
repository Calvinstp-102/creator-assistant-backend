<?php

namespace App\Models\Episode;

use App\Isolasi\MilikPengguna;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property int $kalender_item_id
 * @property string $jenis
 * @property array<string, mixed> $bahan
 * @property array<string, mixed> $isi
 * @property list<string> $angka_dicek
 * @property Carbon $dibuat_pada
 */
class DrafEpisode extends Model
{
    use MilikPengguna;

    public const KERANGKA = 'kerangka';

    public const PAKET = 'paket';

    public $timestamps = false;

    protected $table = 'draf_episode';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['bahan' => 'array', 'isi' => 'array', 'angka_dicek' => 'array', 'dibuat_pada' => 'datetime'];
    }
}
