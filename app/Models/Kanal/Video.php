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

    /**
     * Untuk tampilan saja, tidak untuk bahan AI. Butuh kolom thumbnail_url dan youtube_video_id.
     *
     * @return array{thumbnail: string|null, tautan: string}
     */
    public function gambar(): array
    {
        return [
            'thumbnail' => $this->getAttribute('thumbnail_url'),
            'tautan' => 'https://www.youtube.com/watch?v='.rawurlencode((string) $this->getAttribute('youtube_video_id')),
        ];
    }
}
