<?php

namespace App\Models\Kanal;

use App\Isolasi\MilikPengguna;
use App\Models\Umum\BerUuid;
use Illuminate\Database\Eloquent\Model;

class Video extends Model
{
    use BerUuid, MilikPengguna;

    public $timestamps = false;

    protected $table = 'video';

    protected $guarded = [];
}
