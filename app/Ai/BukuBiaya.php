<?php

namespace App\Ai;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Satu-satunya pintu anggaran_ai dan pemakaian_ai. Urutan kunci selalu: global, pengguna, pemakaian_ai.
 */
class BukuBiaya
{
    private const MENIT_PESANAN = 10;

    /** Cadangan token untuk pembungkus pesan di sisi API. */
    private const TOKEN_TAMBAHAN = 500;

    /** Jumlah byte dipakai sebagai batas atas jumlah token. */
    public function biayaMaksimum(string $sistem, string $isi): int
    {
        $token = strlen($sistem) + strlen($isi) + self::TOKEN_TAMBAHAN;
        $masuk = max((float) config('ai.harga.masuk'), (float) config('ai.harga.cache_tulis'));
        $sekali = $token * $masuk + (int) config('ai.maks_token') * (float) config('ai.harga.keluar');

        return (int) ceil($sekali * (1 + (int) config('ai.percobaan_ulang')));
    }

    public function biayaNyata(JawabanAi $j): int
    {
        return (int) ceil(
            $j->tokenMasuk * (float) config('ai.harga.masuk')
            + $j->tokenKeluar * (float) config('ai.harga.keluar')
            + $j->tokenCacheTulis * (float) config('ai.harga.cache_tulis')
            + $j->tokenCacheBaca * (float) config('ai.harga.cache_baca')
        );
    }

    /**
     * Menahan biaya sebelum memanggil model. null bila salah satu batas akan terlewati.
     */
    public function pesan(int $userId, int $biaya, string $tujuan = 'laporan'): ?int
    {
        $this->sapu();
        $bulan = Carbon::now('UTC')->startOfMonth()->toDateString();

        return DB::transaction(function () use ($userId, $biaya, $tujuan, $bulan): ?int {
            foreach ([null, $userId] as $pemilik) {
                DB::table('anggaran_ai')->insertOrIgnore([
                    'user_id' => $pemilik,
                    'cakupan' => $pemilik === null ? 'global' : 'pengguna',
                    'bulan' => $bulan,
                ]);
                $ada = $this->anggaran($bulan, $pemilik)->lockForUpdate()->first();
                $batas = (int) config($pemilik === null ? 'ai.batas_global' : 'ai.batas_pengguna');

                if ($ada === null || (int) $ada->dipesan + (int) $ada->terpakai + $biaya > $batas) {
                    return null;
                }
            }

            foreach ([null, $userId] as $pemilik) {
                $this->anggaran($bulan, $pemilik)->increment('dipesan', $biaya);
            }

            return (int) DB::table('pemakaian_ai')->insertGetId([
                'user_id' => $userId,
                'bulan' => $bulan,
                'tujuan' => $tujuan,
                'model' => (string) config('ai.model'),
                'biaya_mikro_usd' => $biaya,
                'status' => 'dipesan',
                'kedaluwarsa_pada' => now()->addMinutes(self::MENIT_PESANAN),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }, 3);
    }

    /** Mengganti pesanan dengan biaya nyata dari jawaban. */
    public function selesaikan(int $id, JawabanAi $jawaban): void
    {
        $this->tutup($id, 'selesai', $this->biayaNyata($jawaban), [
            'token_masuk' => $jawaban->tokenMasuk,
            'token_keluar' => $jawaban->tokenKeluar,
            'token_cache_tulis' => $jawaban->tokenCacheTulis,
            'token_cache_baca' => $jawaban->tokenCacheBaca,
        ]);
    }

    /** Pasti tak tertagih: 0. Tidak pasti: seluruh pesanan dihitung. */
    public function gagal(int $id, bool $mungkinTertagih): void
    {
        $this->tutup($id, 'gagal', $mungkinTertagih ? null : 0);
    }

    /** Pesanan menggantung (proses mati) dihitung terpakai penuh. */
    public function sapu(): void
    {
        $lewat = DB::table('pemakaian_ai')
            ->where('status', 'dipesan')
            ->where('kedaluwarsa_pada', '<=', now())
            ->orderBy('id')
            ->pluck('id');

        foreach ($lewat as $id) {
            $this->tutup((int) $id, 'kedaluwarsa', null);
        }
    }

    /**
     * @param  int|null  $biaya  null = sebesar pesanan
     * @param  array<string, int>  $token
     */
    private function tutup(int $id, string $status, ?int $biaya, array $token = []): void
    {
        $pesanan = DB::table('pemakaian_ai')->where('id', $id)->first();

        if ($pesanan === null) {
            return;
        }

        // Baris anggaran pengguna bisa sudah hilang bersama akunnya.
        $pemilik = $pesanan->user_id === null ? [null] : [null, (int) $pesanan->user_id];
        $dipesan = (int) $pesanan->biaya_mikro_usd;
        $bulan = (string) $pesanan->bulan;

        DB::transaction(function () use ($id, $status, $biaya, $token, $pemilik, $dipesan, $bulan): void {
            foreach ($pemilik as $p) {
                $this->anggaran($bulan, $p)->lockForUpdate()->first();
            }

            // Syarat 'dipesan': jawaban telat sesudah disapu tidak dihitung dua kali.
            $berubah = DB::table('pemakaian_ai')->where('id', $id)->where('status', 'dipesan')->update($token + [
                'status' => $status,
                'biaya_mikro_usd' => $biaya ?? $dipesan,
                'updated_at' => now(),
            ]);

            if ($berubah !== 1) {
                return;
            }

            foreach ($pemilik as $p) {
                $this->anggaran($bulan, $p)->incrementEach(['dipesan' => -$dipesan, 'terpakai' => $biaya ?? $dipesan]);
            }
        }, 3);
    }

    private function anggaran(string $bulan, ?int $userId): Builder
    {
        $kueri = DB::table('anggaran_ai')->where('bulan', $bulan);

        return $userId === null
            ? $kueri->whereNull('user_id')->where('cakupan', 'global')
            : $kueri->where('user_id', $userId)->where('cakupan', 'pengguna');
    }
}
