<?php

namespace App\Models\Akun;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $email
 * @property string $token_hash
 * @property Carbon $kedaluwarsa_pada
 * @property Carbon|null $dipakai_pada
 */
#[Fillable(['email', 'token_hash', 'kedaluwarsa_pada', 'dipakai_pada'])]
class Undangan extends Model
{
    public const HARI_BERLAKU = 7;

    protected $table = 'undangan';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['kedaluwarsa_pada' => 'datetime', 'dipakai_pada' => 'datetime'];
    }

    public static function hash(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }
}
