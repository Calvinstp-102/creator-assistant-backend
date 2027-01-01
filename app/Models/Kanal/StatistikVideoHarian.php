<?php

namespace App\Models\Kanal;

use App\Isolasi\MilikPengguna;
use Illuminate\Database\Eloquent\Model;

class StatistikVideoHarian extends Model
{
    use MilikPengguna;

    public $timestamps = false;

    protected $table = 'statistik_video_harian';

    protected $guarded = [];
}
