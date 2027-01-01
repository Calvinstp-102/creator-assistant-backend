<?php

namespace App\Models\Kanal;

use App\Isolasi\MilikPengguna;
use Illuminate\Database\Eloquent\Model;

class RingkasanPeriode extends Model
{
    use MilikPengguna;

    public const PERIODE = [7, 28, 90];

    public $timestamps = false;

    protected $table = 'ringkasan_periode';

    protected $guarded = [];
}
