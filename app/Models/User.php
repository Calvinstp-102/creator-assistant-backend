<?php

namespace App\Models;

use Closure;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $password
 * @property string $zona_waktu
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use BerUuid, HasFactory, Notifiable;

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

    /**
     * @return array{id: string, nama: string, email: string, zona_waktu: string}
     */
    public function ringkas(): array
    {
        return ['id' => $this->uuid, 'nama' => $this->name, 'email' => $this->email, 'zona_waktu' => $this->zona_waktu];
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
        ];
    }
}
