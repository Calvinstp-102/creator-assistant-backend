<?php

namespace App\Models\Kanal;

use App\Isolasi\MilikPengguna;
use Illuminate\Database\Eloquent\Model;

class StatistikKanalHarian extends Model
{
    use MilikPengguna;

    public $timestamps = false;

    protected $table = 'statistik_kanal_harian';

    protected $guarded = [];
}
