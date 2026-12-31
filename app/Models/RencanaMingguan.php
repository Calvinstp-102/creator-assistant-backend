<?php

namespace App\Models;

use App\Isolasi\MilikPengguna;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $user_id
 * @property string $minggu
 * @property string $status
 * @property list<array{tanggal: string, judul: string, ide_id: int|null, asal: string, alasan: string|null}> $usulan
 * @property int $jumlah_dibuat
 */
class RencanaMingguan extends Model
{
    use MilikPengguna;

    public const USUL = 'usul';

    public const DISETUJUI = 'disetujui';

    /** Batas panggilan model per minggu rencana. */
    public const MAKS_BUAT = 3;

    public $timestamps = false;

    protected $table = 'rencana_mingguan';

    protected $guarded = [];

    /**
     * Urutan kunci tetap; jsonb tidak mempertahankannya.
     *
     * @return array{id: int, status: string, usulan: list<array{tanggal: string, judul: string, ide_id: int|null, asal: string, alasan: string|null}>}
     */
    public function ringkas(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'usulan' => array_map(fn (array $u) => [
                'tanggal' => $u['tanggal'],
                'judul' => $u['judul'],
                'ide_id' => $u['ide_id'],
                'asal' => $u['asal'],
                'alasan' => $u['alasan'],
            ], $this->usulan),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['user_id' => 'integer', 'usulan' => 'array', 'jumlah_dibuat' => 'integer'];
    }
}
