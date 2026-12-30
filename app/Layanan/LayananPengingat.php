<?php

namespace App\Layanan;

use App\Isolasi\PenggunaAktif;
use App\Mail\PengingatJadwal;
use App\Mail\PengingatUpload;
use App\Models\KalenderItem;
use App\Models\Notifikasi;
use App\Models\Pengaturan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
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

    /**
     * Pengingat H-3 dan H-1 untuk episode dijadwalkan. Tahap yang terlewat menyusul selama jadwal belum lewat.
     * false bila email gagal dikirim.
     */
    public function jadwal(): bool
    {
        $user = User::findOrFail($this->pengguna->id());
        $hariIni = CarbonImmutable::parse(CarbonImmutable::now($user->zona_waktu)->toDateString());

        // Item dikunci sampai notifikasinya tersimpan: hapus yang bersamaan tidak meninggalkan salinan judul.
        $baru = DB::transaction(function () use ($hariIni): array {
            $items = KalenderItem::where('status', KalenderItem::DIJADWALKAN)
                ->whereBetween('jadwal_pada', [$hariIni->toDateString(), $hariIni->addDays(3)->toDateString()])
                ->orderBy('jadwal_pada')->orderBy('id')->lockForUpdate()->get();
            $baru = [];

            foreach ($items as $item) {
                $tanggal = (string) $item->jadwal_pada;
                $sisa = (int) $hariIni->diffInDays(CarbonImmutable::parse($tanggal));
                $tahap = $sisa >= 2 ? 'h3' : 'h1';
                $data = ['kalender_item_id' => $item->id, 'judul' => $item->judul, 'jadwal_pada' => $tanggal, 'sisa_hari' => $sisa];

                if ($this->notifikasi->buat(Notifikasi::JADWAL_DEKAT, "jadwal:{$item->id}:{$tanggal}:{$tahap}", $data)) {
                    $baru[] = $data;
                }
            }

            return $baru;
        });

        if ($baru === [] || ! Pengaturan::aktif()->email_pengingat) {
            return true;
        }

        try {
            Mail::to($user->email)->send(new PengingatJadwal($baru));
        } catch (Throwable $e) {
            Log::warning('Email pengingat jadwal gagal.', ['user_id' => $user->id, 'jenis' => $e::class]);

            return false;
        }

        return true;
    }
}
