<?php

namespace App\Models\Episode;

use App\Isolasi\MilikPengguna;
use App\Models\Umum\BerUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property string $judul
 * @property string|null $catatan
 * @property string $status
 * @property Carbon $disentuh_pada
 */
class Ide extends Model
{
    use BerUuid, MilikPengguna;

    public const AKTIF = 'aktif';

    public const DIPAKAI = 'dipakai';

    public const ARSIP = 'arsip';

    /** Sesudah sekian hari tidak disentuh, ide diingatkan. */
    public const HARI_LAMA = 30;

    protected $table = 'ide';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['disentuh_pada' => 'datetime'];
    }

    /**
     * @return array{id: string, judul: string, catatan: string|null, status: string, disentuh_pada: string}
     */
    public function ringkas(): array
    {
        return [
            'id' => $this->uuid,
            'judul' => $this->judul,
            'catatan' => $this->catatan,
            'status' => $this->status,
            'disentuh_pada' => $this->disentuh_pada->toIso8601String(),
        ];
    }
}
