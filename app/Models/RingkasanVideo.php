<?php

namespace App\Models;

use App\Isolasi\MilikPengguna;
use Illuminate\Database\Eloquent\Model;

class RingkasanVideo extends Model
{
    use MilikPengguna;

    public $timestamps = false;

    protected $table = 'ringkasan_video';

    protected $guarded = [];
}
