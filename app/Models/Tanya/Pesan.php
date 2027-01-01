<?php

namespace App\Models\Tanya;

use App\Isolasi\MilikPengguna;
use App\Models\Umum\BerUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property int $percakapan_id
 * @property string $peran
 * @property string $isi
 * @property bool $ditolak
 * @property list<array{judul: string, kolom: list<string>, baris: list<list<int|string|null>>}>|null $data_mentah
 * @property string|null $teks_ditolak
 * @property string|null $alasan_ditolak
 * @property string|null $judul_pada
 * @property Carbon $dibuat_pada
 */
class Pesan extends Model
{
    use BerUuid, MilikPengguna;

    public const PENGGUNA = 'pengguna';

    public const ASISTEN = 'asisten';

    public $timestamps = false;

    protected $table = 'pesan';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['user_id' => 'integer', 'ditolak' => 'boolean', 'data_mentah' => 'array', 'dibuat_pada' => 'datetime'];
    }

    /**
     * Teks yang ditolak dan alasannya hanya untuk diagnosis, tidak ikut dikirim.
     *
     * @return array<string, mixed>
     */
    public function ringkas(): array
    {
        return [
            'id' => $this->uuid,
            'peran' => $this->peran,
            'isi' => $this->isi,
            'ditolak' => $this->ditolak,
            'data_mentah' => $this->data_mentah,
            'dibuat_pada' => $this->dibuat_pada->toIso8601String(),
        ];
    }
}
