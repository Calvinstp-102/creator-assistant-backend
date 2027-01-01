<?php

namespace App\Models\Kanal;

use App\Isolasi\MilikPengguna;
use App\Models\Umum\BerUuid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property string $youtube_channel_id
 * @property string|null $judul
 * @property string|null $refresh_token
 * @property string $status
 * @property string|null $status_sebab
 * @property Carbon|null $terputus_pada
 * @property Carbon|null $judul_diambil_pada
 * @property Carbon|null $izin_dicek_pada
 * @property Carbon|null $direkam_pada
 * @property int|null $tonggak_subscriber
 */
#[Fillable(['youtube_channel_id', 'judul', 'judul_diambil_pada', 'refresh_token', 'status', 'status_sebab', 'terputus_pada'])]
#[Hidden(['refresh_token'])]
class Kanal extends Model
{
    use BerUuid, MilikPengguna;

    public const AKTIF = 'aktif';

    public const TERPUTUS = 'terputus';

    public const TOKEN_MATI = 'token_mati';

    /** Lama data kanal terputus disimpan sebelum dihapus. */
    public const HARI_SIMPAN = 7;

    /** Batas simpan metadata platform (CRA-003). */
    public const HARI_SIMPAN_JUDUL = 30;

    protected $table = 'kanal';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'refresh_token' => 'encrypted',
            'terputus_pada' => 'datetime',
            'judul_diambil_pada' => 'datetime',
            'izin_dicek_pada' => 'datetime',
            'direkam_pada' => 'datetime',
            'tonggak_subscriber' => 'integer',
        ];
    }

    public function dihapusPada(): ?Carbon
    {
        return $this->terputus_pada?->copy()->addDays(self::HARI_SIMPAN);
    }
}
