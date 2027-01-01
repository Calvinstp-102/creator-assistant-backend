<?php

namespace App\Models\Umum;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * uuid adalah satu-satunya id yang keluar ke API dan AI; primary key hanya untuk relasi dan kueri.
 * upsert dan insertOrIgnore melewati model: untuk itu ada bawaan uuidv7() di basis data.
 *
 * @property string $uuid
 */
trait BerUuid
{
    protected static function bootBerUuid(): void
    {
        static::creating(function (Model $model): void {
            if ($model->getAttribute('uuid') === null) {
                $model->setAttribute('uuid', (string) Str::uuid7());
            }
        });
    }
}
