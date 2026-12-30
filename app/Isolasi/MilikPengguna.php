<?php

namespace App\Isolasi;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

trait MilikPengguna
{
    protected static function bootMilikPengguna(): void
    {
        static::addGlobalScope('pengguna', function (Builder $kueri): void {
            $kueri->where($kueri->qualifyColumn('user_id'), app(PenggunaAktif::class)->id());
        });

        static::creating(function (Model $model): void {
            if ($model->getAttribute('user_id') === null) {
                $model->setAttribute('user_id', app(PenggunaAktif::class)->id());
            }
        });

        // Simpan dan hapus lewat instance tidak melewati global scope.
        $pastikan = function (Model $model): void {
            $id = app(PenggunaAktif::class)->id();

            foreach ([$model->getAttribute('user_id'), $model->getOriginal('user_id')] as $pemilik) {
                if ($pemilik !== null && (int) $pemilik !== $id) {
                    throw new RuntimeException('Data milik pengguna lain tidak boleh diubah.');
                }
            }
        };
        static::saving($pastikan);
        static::deleting($pastikan);
    }
}
