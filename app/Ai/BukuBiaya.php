<?php

namespace App\Ai;

use App\Http\Controllers\Umum\Helper\KunciInduk;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Satu-satunya pintu anggaran_ai dan pemakaian_ai. Urutan kunci selalu: akun, global, pengguna, pemakaian_ai.
 */
class BukuBiaya
{
    public const CHAT = 'chat';

    public const DRAF = 'draf';

    /** Tujuan yang berbagi satu kuota pesan. */
    private const BERKUOTA = [self::CHAT, self::DRAF];

    /** Ruang nama kunci advisory untuk kuota. */
    private const KUNCI_KUOTA = 4201;

    private const MENIT_PESANAN = 10;

    /** Cadangan token untuk pembungkus pesan di sisi API. */
    private const TOKEN_TAMBAHAN = 500;

    /** Jumlah byte dipakai sebagai batas atas jumlah token. */
    public function biayaMaksimum(string $sistem, string $isi, ?int $maksToken = null): int
    {
        $sekali = $this->biayaPanggilan(strlen($sistem) + strlen($isi) + self::TOKEN_TAMBAHAN, $maksToken);

        return (int) ceil($sekali * (1 + (int) config('ai.percobaan_ulang')));
    }

    /**
     * Batas atas satu pesan chat: tiap panggilan mengirim ulang semua balasan dan hasil alat sebelumnya.
     *
     * @param  int  $byteAwal  sistem, definisi alat, riwayat, dan pertanyaan
     * @return list<int> biaya maksimum panggilan ke-1, ke-2, dan seterusnya
     */
    public function biayaPanggilanChat(int $byteAwal): array
    {
        // Putaran alat, satu jawaban, dan satu jawaban ulang.
        $jumlah = (int) config('ai.chat.putaran_alat') + 2;
        $tambah = (int) config('ai.maks_token') + (int) config('ai.chat.byte_hasil_per_putaran') + self::TOKEN_TAMBAHAN;

        return array_map(fn (int $ke) => (int) ceil(
            $this->biayaPanggilan($byteAwal + 2 * self::TOKEN_TAMBAHAN + $ke * $tambah)
            * (1 + (int) config('ai.percobaan_ulang'))
        ), range(0, $jumlah - 1));
    }

    private function biayaPanggilan(int $token, ?int $maksToken = null): float
    {
        $masuk = max($this->harga('masuk'), $this->harga('cache_tulis'));

        return $token * $masuk + ($maksToken ?? (int) config('ai.maks_token')) * $this->harga('keluar');
    }

    private function harga(string $jenis): float
    {
        $harga = config('ai.harga.'.config('ai.model').'.'.$jenis);

        // Model tanpa harga tidak boleh dipanggil dengan biaya 0.
        if (! is_float($harga) && ! is_int($harga)) {
            throw new RuntimeException('Harga model belum dikonfigurasi.');
        }

        return (float) $harga;
    }

    public function biayaNyata(JawabanAi $j): int
    {
        return (int) ceil(
            $j->tokenMasuk * $this->harga('masuk')
            + $j->tokenKeluar * $this->harga('keluar')
            + $j->tokenCacheTulis * $this->harga('cache_tulis')
            + $j->tokenCacheBaca * $this->harga('cache_baca')
        );
    }

    /**
     * Menahan biaya sebelum memanggil model. null bila salah satu batas akan terlewati.
     *
     * @throws KuotaHabis hanya untuk tujuan chat dan draf
     */
    public function pesan(int $userId, int $biaya, string $tujuan = 'laporan'): ?int
    {
        $this->sapu();
        $bulan = Carbon::now('UTC')->startOfMonth()->toDateString();

        return DB::transaction(function () use ($userId, $biaya, $tujuan, $bulan): ?int {
            // Akun dikunci paling dulu; yang sudah dihapus tidak mendapat baris anggaran.
            if (! KunciInduk::akun($userId)) {
                return null;
            }

            $muat = true;

            foreach ([null, $userId] as $pemilik) {
                DB::table('anggaran_ai')->insertOrIgnore([
                    'user_id' => $pemilik,
                    'cakupan' => $pemilik === null ? 'global' : 'pengguna',
                    'bulan' => $bulan,
                ]);
                $ada = $this->anggaran($bulan, $pemilik)->lockForUpdate()->first();
                $batas = (int) config($pemilik === null ? 'ai.batas_global' : 'ai.batas_pengguna');
                $muat = $muat && $ada !== null && (int) $ada->dipesan + (int) $ada->terpakai + $biaya <= $batas;
            }

            if (in_array($tujuan, self::BERKUOTA, true)) {
                // Baris anggaran berganti tiap bulan UTC; kuota dihitung menurut zona pengguna.
                DB::select('select pg_advisory_xact_lock(?, ?)', [self::KUNCI_KUOTA, $userId]);

                if (! $this->adaKuota($this->kuota($userId))) {
                    throw new KuotaHabis;
                }
            }

            if (! $muat) {
                return null;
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

    /**
     * Pesan chat dan draf terpakai hari dan bulan ini menurut zona pengguna. Dibaca dari buku biaya,
     * jadi menghapus percakapan tidak mengembalikan kuota.
     *
     * @return array{harian: array{terpakai: int, batas: int}, bulanan: array{terpakai: int, batas: int}}
     */
    public function kuota(int $userId): array
    {
        $kini = CarbonImmutable::now((string) DB::table('users')->where('id', $userId)->value('zona_waktu'));
        $terpakai = fn (CarbonImmutable $sejak): int => DB::table('pemakaian_ai')
            ->where('user_id', $userId)
            ->whereIn('tujuan', self::BERKUOTA)
            ->where('created_at', '>=', $sejak->utc()->toDateTimeString())
            // Gagal tanpa biaya: pengguna tidak mendapat apa-apa.
            ->whereNot(fn (Builder $k) => $k->where('status', 'gagal')->where('biaya_mikro_usd', 0))
            ->count();

        return [
            'harian' => ['terpakai' => $terpakai($kini->startOfDay()), 'batas' => (int) config('ai.chat.kuota_harian')],
            'bulanan' => ['terpakai' => $terpakai($kini->startOfMonth()), 'batas' => (int) config('ai.chat.kuota_bulanan')],
        ];
    }

    /** @param  array{harian: array{terpakai: int, batas: int}, bulanan: array{terpakai: int, batas: int}}  $kuota */
    public function adaKuota(array $kuota): bool
    {
        return $kuota['harian']['terpakai'] < $kuota['harian']['batas']
            && $kuota['bulanan']['terpakai'] < $kuota['bulanan']['batas'];
    }

    /** Mengganti pesanan dengan biaya nyata dari jawaban. */
    public function selesaikan(int $id, JawabanAi $jawaban): void
    {
        $this->tutup($id, 'selesai', $this->biayaNyata($jawaban), $this->token($jawaban));
    }

    /**
     * Gagal sesudah ada panggilan yang berhasil: yang sudah terpakai tetap dihitung,
     * ditambah batas atas panggilan yang gagal bila mungkin tertagih.
     */
    public function gagalSebagian(int $id, JawabanAi $terpakai, int $tambahan): void
    {
        $this->tutup($id, 'gagal', $this->biayaNyata($terpakai) + $tambahan, $this->token($terpakai));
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

    /** @return array<string, int> */
    private function token(JawabanAi $j): array
    {
        return [
            'token_masuk' => $j->tokenMasuk,
            'token_keluar' => $j->tokenKeluar,
            'token_cache_tulis' => $j->tokenCacheTulis,
            'token_cache_baca' => $j->tokenCacheBaca,
        ];
    }

    private function anggaran(string $bulan, ?int $userId): Builder
    {
        $kueri = DB::table('anggaran_ai')->where('bulan', $bulan);

        return $userId === null
            ? $kueri->whereNull('user_id')->where('cakupan', 'global')
            : $kueri->where('user_id', $userId)->where('cakupan', 'pengguna');
    }
}
