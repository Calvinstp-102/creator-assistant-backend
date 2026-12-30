<?php

namespace App\Isolasi;

use Closure;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/**
 * Pemilik data yang sedang dikerjakan: dari sesi, atau disetel job dan perintah.
 */
class PenggunaAktif
{
    private ?int $id = null;

    public function id(): int
    {
        $id = $this->id ?? Auth::id();

        // Gagal tertutup: tanpa pengguna tidak ada kueri yang boleh jalan.
        if ($id === null) {
            throw new RuntimeException('Data milik pengguna diakses tanpa pengguna aktif.');
        }

        return (int) $id;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $kerja
     * @return T
     */
    public function sebagai(int $userId, Closure $kerja): mixed
    {
        $lama = $this->id;
        $this->id = $userId;

        // finally supaya pengguna job tidak terbawa ke pekerjaan berikutnya.
        try {
            return $kerja();
        } finally {
            $this->id = $lama;
        }
    }
}
