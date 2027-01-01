<?php

namespace App\Http\Controllers\Episode\Helper;

use App\Models\Episode\TahapPersiapan;
use App\Models\Rencana\KalenderItem;
use Carbon\CarbonImmutable;

/**
 * Semua method bekerja atas pengguna aktif; pemanggil sudah mengunci item dalam transaksi.
 */
class LayananPersiapan
{
    /** Terbit lebih lama dari ini tidak memicu klip dan bagikan. */
    private const MAKS_HARI_TERBIT = 7;

    /** Riset sampai unggah, mundur dari jadwal. Yang sudah ada tidak ditimpa. */
    public function siapkan(KalenderItem $item): void
    {
        $jadwal = CarbonImmutable::parse((string) $item->jadwal_pada);

        foreach (TahapPersiapan::SEBELUM_TAYANG as $tahap => $hari) {
            $this->tambah($item, $tahap, $jadwal->subDays($hari)->toDateString());
        }
    }

    /** Menyesuaikan tahap sesudah item berubah. Nilai lama null bila item baru dibuat. */
    public function sesuaikan(KalenderItem $item, ?string $statusLama, ?string $jadwalLama, ?string $terbitLama, string $hariIni): void
    {
        if ($item->jadwal_pada !== null) {
            if ($jadwalLama !== null) {
                $this->geser($item, array_keys(TahapPersiapan::SEBELUM_TAYANG), $jadwalLama, $item->jadwal_pada);
            } else {
                $this->hitungUlang($item, $item->jadwal_pada);
            }
        }

        $sesudah = array_keys(TahapPersiapan::SESUDAH_TERBIT);

        if ($item->status !== KalenderItem::TERBIT || $item->terbit_pada === null) {
            if ($statusLama === KalenderItem::TERBIT) {
                $this->buangBelumSelesai($item, $sesudah);
            }

            return;
        }

        if ($statusLama === KalenderItem::TERBIT && $terbitLama === $item->terbit_pada) {
            return;
        }

        $terbit = CarbonImmutable::parse($item->terbit_pada);

        if ($terbit->lt(CarbonImmutable::parse($hariIni)->subDays(self::MAKS_HARI_TERBIT))) {
            $this->buangBelumSelesai($item, $sesudah);

            return;
        }

        if ($terbitLama !== null) {
            $this->geser($item, $sesudah, $terbitLama, $item->terbit_pada);
        }

        foreach (TahapPersiapan::SESUDAH_TERBIT as $tahap => $hari) {
            $this->tambah($item, $tahap, $terbit->addDays($hari)->toDateString());
        }
    }

    /** Jadwal diisi lagi sesudah dikosongkan: tanggal lama tidak diketahui, jadi tenggat kembali ke bawaan. */
    private function hitungUlang(KalenderItem $item, string $jadwal): void
    {
        foreach (TahapPersiapan::SEBELUM_TAYANG as $tahap => $hari) {
            TahapPersiapan::where('kalender_item_id', $item->id)->where('tahap', $tahap)->whereNull('selesai_pada')
                ->update(['tenggat' => CarbonImmutable::parse($jadwal)->subDays($hari)->toDateString()]);
        }
    }

    /** @param list<string> $tahap */
    private function buangBelumSelesai(KalenderItem $item, array $tahap): void
    {
        TahapPersiapan::where('kalender_item_id', $item->id)->whereIn('tahap', $tahap)->whereNull('selesai_pada')->delete();
    }

    /**
     * Tenggat yang belum selesai ikut bergeser sejauh geseran tanggalnya, jadi tenggat yang diubah sendiri tetap berjarak sama.
     *
     * @param  list<string>  $tahap
     */
    private function geser(KalenderItem $item, array $tahap, string $lama, string $baru): void
    {
        $hari = (int) CarbonImmutable::parse($lama)->diffInDays(CarbonImmutable::parse($baru));

        if ($hari === 0) {
            return;
        }

        foreach (TahapPersiapan::where('kalender_item_id', $item->id)->whereIn('tahap', $tahap)->whereNull('selesai_pada')->get() as $baris) {
            $baris->tenggat = CarbonImmutable::parse($baris->tenggat)->addDays($hari)->toDateString();
            $baris->save();
        }
    }

    private function tambah(KalenderItem $item, string $tahap, string $tenggat): void
    {
        $butir = array_map(
            fn (string $teks): array => ['teks' => $teks, 'selesai' => false],
            TahapPersiapan::DAFTAR_BAWAAN[$tahap],
        );

        TahapPersiapan::query()->insertOrIgnore([
            'user_id' => $item->user_id,
            'kalender_item_id' => $item->id,
            'tahap' => $tahap,
            'tenggat' => $tenggat,
            'daftar_periksa' => json_encode($butir, JSON_THROW_ON_ERROR),
        ]);
    }
}
