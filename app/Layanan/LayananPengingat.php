<?php

namespace App\Layanan;

use App\Isolasi\PenggunaAktif;
use App\Mail\PengingatUpload;
use App\Models\KalenderItem;
use App\Models\Notifikasi;
use App\Models\Pengaturan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * "Lama tidak upload" dihitung dari kalender pengguna, bukan dari YouTube.
 */
class LayananPengingat
{
    public function __construct(
        private readonly PenggunaAktif $pengguna,
        private readonly LayananNotifikasi $notifikasi,
    ) {}

    /** false bila email gagal dikirim. */
    public function periksa(): bool
    {
        $terakhir = KalenderItem::where('status', KalenderItem::TERBIT)->max('terbit_pada');

        if (! is_string($terakhir)) {
            return true;
        }

        $user = User::findOrFail($this->pengguna->id());
        $pengaturan = Pengaturan::aktif();
        $hariIni = CarbonImmutable::parse(CarbonImmutable::now($user->zona_waktu)->toDateString());
        $hari = (int) CarbonImmutable::parse($terakhir)->diffInDays($hariIni);

        // Paling banyak satu pengingat per 24 jam, juga bila tanggal terbit terakhir diubah.
        $baruSaja = Notifikasi::where('jenis', Notifikasi::LAMA_TIDAK_UPLOAD)
            ->where('dibuat_pada', '>', now()->subDay())
            ->exists();

        if ($hari < $pengaturan->hari_tanpa_upload || $baruSaja) {
            return true;
        }

        $baru = $this->notifikasi->buat(
            Notifikasi::LAMA_TIDAK_UPLOAD,
            "lama_tidak_upload:{$terakhir}",
            ['hari' => $hari, 'terakhir_terbit' => $terakhir],
        );

        if (! $baru || ! $pengaturan->email_pengingat) {
            return true;
        }

        // try-catch: gagal kirim tidak menghentikan pengguna lain; notifikasinya tetap ada.
        try {
            Mail::to($user->email)->send(new PengingatUpload($hari, $terakhir));
        } catch (Throwable $e) {
            Log::warning('Email pengingat gagal.', ['user_id' => $user->id, 'jenis' => $e::class]);

            return false;
        }

        return true;
    }
}
