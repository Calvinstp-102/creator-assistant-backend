<?php

namespace App\Models;

use App\Isolasi\MilikPengguna;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Tanggal disimpan dan dikirim apa adanya (Y-m-d), tanpa konversi zona.
 *
 * @property int $id
 * @property int $user_id
 * @property string $judul
 * @property string|null $jadwal_pada
 * @property string $status
 * @property string|null $terbit_pada
 * @property int|null $video_id
 */
class KalenderItem extends Model
{
    use MilikPengguna;

    public const STATUS = ['ide', 'dijadwalkan', 'terbit', 'batal'];

    public const TERBIT = 'terbit';

    public const DIJADWALKAN = 'dijadwalkan';

    protected $table = 'kalender_item';

    protected $guarded = [];

    /** @return HasMany<TahapPersiapan, $this> */
    public function tahap(): HasMany
    {
        return $this->hasMany(TahapPersiapan::class);
    }

    /**
     * @return array{id: int, judul: string, jadwal_pada: string|null, status: string, terbit_pada: string|null, video_id: int|null}
     */
    public function ringkas(): array
    {
        return [
            'id' => $this->id,
            'judul' => $this->judul,
            'jadwal_pada' => $this->jadwal_pada,
            'status' => $this->status,
            'terbit_pada' => $this->terbit_pada,
            'video_id' => $this->video_id,
        ];
    }
}
