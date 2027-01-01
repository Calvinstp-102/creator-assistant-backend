<?php

namespace App\Models\Akun;

use App\Models\Umum\BerUuid;
use Closure;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $password
 * @property string $zona_waktu
 * @property int|null $setuju_versi
 * @property Carbon|null $setuju_pada
 * @property bool|null $pengelola null pada instance yang baru dibuat dan belum dimuat ulang
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'pengelola'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use BerUuid, HasFactory, Notifiable;

    /**
     * Tebakan bawaan tidak mengenal model di folder modul.
     *
     * @var class-string<UserFactory>
     */
    protected static $factory = UserFactory::class;

    /**
     * Aturan sandi baru (undangan dan ganti sandi). bcrypt hanya membaca 72 byte pertama, jadi batasnya byte.
     *
     * @return list<string|Closure>
     */
    public static function aturanSandi(): array
    {
        return ['required', 'string', 'min:10', function (string $atribut, mixed $nilai, Closure $gagal): void {
            if (is_string($nilai) && strlen($nilai) > 72) {
                $gagal('Sandi paling panjang 72 byte; huruf beraksen dan emoji dihitung lebih dari satu.');
            }
        }];
    }

    public static function versiKetentuan(): int
    {
        return (int) config('persetujuan.versi');
    }

    public function sudahSetuju(): bool
    {
        return $this->setuju_versi === self::versiKetentuan();
    }

    /**
     * @param  Builder<User>  $kueri
     */
    #[Scope]
    protected function setuju(Builder $kueri): void
    {
        $kueri->where('setuju_versi', self::versiKetentuan());
    }

    /**
     * @return array{id: string, nama: string, email: string, zona_waktu: string, perlu_setuju: bool, versi_ketentuan: int}
     */
    public function ringkas(): array
    {
        return [
            'id' => $this->uuid, 'nama' => $this->name, 'email' => $this->email, 'zona_waktu' => $this->zona_waktu,
            'perlu_setuju' => ! $this->sudahSetuju(), 'versi_ketentuan' => self::versiKetentuan(),
        ];
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'setuju_versi' => 'integer',
            'setuju_pada' => 'datetime',
            'pengelola' => 'boolean',
        ];
    }
}
