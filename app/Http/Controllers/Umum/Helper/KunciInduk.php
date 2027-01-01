<?php

namespace App\Http\Controllers\Umum\Helper;

use App\Models\Akun\User;
use App\Models\Kanal\Kanal;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Pengganti penjagaan foreign key: penulis baris anak mengunci induknya (kunci berbagi) dan memeriksa
 * induk masih ada, dalam transaksi yang sama. LayananHapus mengunci induk yang sama dengan FOR UPDATE.
 * Urutan kunci selalu: akun dulu, baru anaknya.
 */
final class KunciInduk
{
    public static function akun(int $userId): bool
    {
        return User::whereKey($userId)->sharedLock()->value('id') !== null;
    }

    public static function wajibAkun(int $userId): void
    {
        if (! self::akun($userId)) {
            throw (new ModelNotFoundException)->setModel(User::class);
        }
    }

    /** Hanya kanal milik pengguna aktif. */
    public static function kanal(int $kanalId): bool
    {
        return Kanal::whereKey($kanalId)->sharedLock()->value('id') !== null;
    }
}
