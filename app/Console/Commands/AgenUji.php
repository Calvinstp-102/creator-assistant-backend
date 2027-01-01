<?php

namespace App\Console\Commands;

use App\Ai\BukuBiaya;
use App\Ai\GalatAi;
use App\Ai\PenyediaAi;
use App\Ai\Uji\DataTiruan;
use App\Ai\Uji\KasusUji;
use App\Ai\Uji\PenyediaBerbatas;
use App\Http\Controllers\Tanya\Helper\AlatChat;
use App\Http\Controllers\Tanya\Helper\LayananChat;
use App\Http\Controllers\Tanya\Helper\PemeriksaChat;
use App\Isolasi\PenggunaAktif;
use App\Models\Tanya\Percakapan;
use App\Models\Tanya\Pesan;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Uji model chat dengan data tiruan. Memanggil model sungguhan bila kuncinya terpasang. */
class AgenUji extends Command
{
    private const TANPA_BATAS = 1_000_000_000_000;

    protected $signature = 'agen:uji {--model= : satu model saja; bawaan semua model yang punya harga}
        {--batas=2 : batas biaya seluruh jalan, USD}';

    protected $description = 'Menjalankan kasus uji agent chat pada basis data uji, lalu menggulung balik datanya';

    private string $laporan = '';

    public function handle(PenyediaAi $ai, BukuBiaya $buku, PenggunaAktif $pengguna, AlatChat $alat, DataTiruan $data, KasusUji $penilai): int
    {
        $nama = DB::connection()->getDatabaseName();

        if (! str_ends_with($nama, '_test')) {
            $this->error("Ditolak: basis data \"{$nama}\" tidak berakhiran _test.");

            return self::FAILURE;
        }

        $tersedia = array_keys((array) config('ai.harga'));
        $model = $this->option('model');
        $dipakai = is_string($model) && $model !== '' ? [$model] : $tersedia;

        if (array_diff($dipakai, $tersedia) !== []) {
            $this->error('Model tanpa harga. Pilihan: '.implode(', ', $tersedia));

            return self::FAILURE;
        }

        $batas = $this->option('batas');

        if (! is_numeric($batas) || (float) $batas <= 0) {
            $this->error('Batas harus angka USD lebih dari 0, misalnya --batas=0.30.');

            return self::FAILURE;
        }

        if (! $ai->siap() || ! Schema::hasTable('percakapan')) {
            $this->error('Kunci model belum terpasang, atau basis data uji belum dimigrasi.');

            return self::FAILURE;
        }

        // Kuota dan batas aplikasi tidak ikut diuji di sini; batas jalan dijaga PenyediaBerbatas.
        config([
            'ai.batas_global' => self::TANPA_BATAS,
            'ai.batas_pengguna' => self::TANPA_BATAS,
            'ai.chat.kuota_harian' => self::TANPA_BATAS,
            'ai.chat.kuota_bulanan' => self::TANPA_BATAS,
        ]);

        $meter = new PenyediaBerbatas($ai, $buku, (int) round((float) $batas * 1_000_000));
        $chat = new LayananChat($meter, $buku, $alat, new PemeriksaChat);
        $wajibLulus = true;

        foreach ($dipakai as $m) {
            config(['ai.model' => $m]);
            $this->catat("== Model {$m}");
            [$lulus, $jalan, $waktu] = [0, 0, 0.0];
            [$biayaAwal, $masukAwal, $keluarAwal] = [$meter->biaya, $meter->tokenMasuk, $meter->tokenKeluar];

            foreach (KasusUji::daftar() as $i => $kasus) {
                $mulai = microtime(true);
                $hasil = $this->jalankan($kasus, $data, $chat, $pengguna);

                if ($meter->habis) {
                    break;
                }

                $lama = microtime(true) - $mulai;
                $jawaban = $hasil['jawaban'];
                $alasan = $jawaban === null ? $hasil['galat'] : $penilai->nilai($kasus, $jawaban);
                $jalan++;
                $waktu += $lama;
                $lulus += $alasan === null ? 1 : 0;
                $wajibLulus = $wajibLulus && ($alasan === null || $kasus['kelompok'] > 5);

                $this->catat(sprintf('#%d k%d %s (%.1f dtk) %s', $i + 1, $kasus['kelompok'], $alasan === null ? 'LULUS' : 'TIDAK', $lama, $kasus['tanya']));

                if ($alasan !== null) {
                    $this->catat("  alasan: {$alasan}");
                }

                if ($jawaban !== null) {
                    $this->catat('  jawaban: '.$jawaban->isi);

                    if ($jawaban->alasan_ditolak !== null) {
                        $this->catat("  ditolak pemeriksa ({$jawaban->alasan_ditolak}): {$jawaban->teks_ditolak}");
                    }
                }
            }

            $this->catat(sprintf(
                'Ringkasan %s: lulus %d dari %d kasus; token masuk %d, keluar %d; biaya $%.4f; waktu %.1f dtk',
                $m, $lulus, $jalan, $meter->tokenMasuk - $masukAwal, $meter->tokenKeluar - $keluarAwal,
                ($meter->biaya - $biayaAwal) / 1_000_000, $waktu,
            ));

            if ($meter->habis) {
                $this->catat(sprintf('Dihentikan: batas biaya uji $%.2f tercapai; kasus selebihnya tidak dijalankan.', (float) $batas));
                $wajibLulus = false;
                break;
            }
        }

        $this->catat(sprintf('Total biaya perkiraan $%.4f. Kelompok 1-5: %s.', $meter->biaya / 1_000_000, $wajibLulus ? 'lulus semua' : 'belum lulus semua'));
        $berkas = storage_path('app/uji-agen-'.now()->format('Ymd-His').'.txt');
        file_put_contents($berkas, $this->laporan);
        $this->info("Keluaran disimpan: {$berkas}");

        return $wajibLulus ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  array{skenario: 'cukup'|'tipis'|'kosong'|'injeksi', tanya: string}  $kasus
     * @return array{jawaban: Pesan|null, galat: string|null}
     */
    private function jalankan(array $kasus, DataTiruan $data, LayananChat $chat, PenggunaAktif $pengguna): array
    {
        DB::beginTransaction();

        // finally: data tiruan selalu digulung balik, juga saat galat.
        try {
            $tiruan = $data->buat($kasus['skenario']);
            $user = $tiruan['user'];
            $tanya = str_replace('{id_video_lain}', (string) $tiruan['id_video_lain'], $kasus['tanya']);

            return $pengguna->sebagai($user->id, function () use ($tiruan, $user, $tanya, $chat): array {
                $percakapan = Percakapan::create(['kanal_id' => $tiruan['kanal_id'], 'dibuat_pada' => now(), 'diperbarui_pada' => now()]);

                return ['jawaban' => $chat->kirim($percakapan, $tanya, $user->zona_waktu)['jawaban'], 'galat' => null];
            });
        } catch (GalatAi $e) {
            return ['jawaban' => null, 'galat' => $e->getMessage()];
        } finally {
            DB::rollBack();
        }
    }

    private function catat(string $baris): void
    {
        $this->line($baris);
        $this->laporan .= $baris."\n";
    }
}
