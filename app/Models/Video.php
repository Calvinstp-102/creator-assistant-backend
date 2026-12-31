<?php

namespace App\Models;

use App\Isolasi\MilikPengguna;
use Illuminate\Database\Eloquent\Model;

class Video extends Model
{
    use BerUuid, MilikPengguna;

    public $timestamps = false;

    protected $table = 'video';

    protected $guarded = [];
}
