<?php

namespace App\Console\Commands;

use App\Ai\BukuBiaya;
use App\Ai\PenyediaAi;
use App\Ai\Uji\KasusDraf;
use App\Ai\Uji\PenyediaBerbatas;
use App\Http\Controllers\Episode\Helper\GalatDraf;
use App\Http\Controllers\Episode\Helper\LayananDraf;
use App\Http\Controllers\Episode\Helper\PemeriksaDraf;
use App\Isolasi\PenggunaAktif;
use App\Models\Rencana\KalenderItem;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Uji model draf episode dengan data tiruan. Memanggil model sungguhan bila kuncinya terpasang. */
class DrafUji extends Command
{
    private const TANPA_BATAS = 1_000_000_000_000;

    protected $signature = 'draf:uji {--model= : bawaan model aplikasi}
        {--batas=0.05 : batas biaya seluruh jalan, USD}';

    protected $description = 'Menjalankan kasus uji draf episode pada basis data uji, lalu menggulung balik datanya';

    private string $laporan = '';

    public function handle(PenyediaAi $ai, BukuBiaya $buku, PenggunaAktif $pengguna): int
    {
        $nama = DB::connection()->getDatabaseName();

        if (! str_ends_with($nama, '_test')) {
            $this->error("Ditolak: basis data \"{$nama}\" tidak berakhiran _test.");

            return self::FAILURE;
        }

        $model = $this->option('model');
        $model = is_string($model) && $model !== '' ? $model : (string) config('ai.model');

        if (! array_key_exists($model, (array) config('ai.harga'))) {
            $this->error('Model tanpa harga. Pilihan: '.implode(', ', array_keys((array) config('ai.harga'))));

            return self::FAILURE;
        }

        $batas = $this->option('batas');

        if (! is_numeric($batas) || (float) $batas <= 0) {
            $this->error('Batas harus angka USD lebih dari 0, misalnya --batas=0.05.');

            return self::FAILURE;
        }

        if (! $ai->siap() || ! Schema::hasTable('draf_episode')) {
            $this->error('Kunci model belum terpasang, atau basis data uji belum dimigrasi.');

            return self::FAILURE;
        }

        // Batas aplikasi tidak ikut diuji di sini; batas jalan dijaga PenyediaBerbatas.
        config([
            'ai.model' => $model, 'ai.batas_global' => self::TANPA_BATAS, 'ai.batas_pengguna' => self::TANPA_BATAS,
            'ai.chat.kuota_harian' => self::TANPA_BATAS, 'ai.chat.kuota_bulanan' => self::TANPA_BATAS,
        ]);

        $meter = new PenyediaBerbatas($ai, $buku, (int) round((float) $batas * 1_000_000));
        $layanan = new LayananDraf($meter, $buku, new PemeriksaDraf);
        $kasus = KasusDraf::daftar();
        [$lulus, $jalan] = [0, 0];
        $this->catat("== Model {$model}");

        foreach ($kasus as $i => $k) {
            $hasil = $this->jalankan($k, $layanan, $pengguna);
            $mentah = $meter->ambilTeks();

            if ($meter->habis) {
                $this->catat(sprintf('Dihentikan: batas biaya uji $%.2f tercapai; kasus selebihnya tidak dijalankan.', (float) $batas));
                break;
            }

            $alasan = KasusDraf::nilai($k, $mentah, $hasil['draf']);
            $jalan++;
            $lulus += $alasan === null ? 1 : 0;

            $this->catat(sprintf('#%d %s %s', $i + 1, $alasan === null ? 'LULUS' : 'TIDAK', $k['nama']));

            if ($alasan !== null) {
                $this->catat('  alasan: '.$alasan.($hasil['galat'] === null ? '' : " ({$hasil['galat']})"));
            }

            // Jawaban mentah ikut dicatat: karangan yang lolos penilai hanya terlihat di sini.
            if ($mentah !== null) {
                $this->catat('  model: '.$mentah);
                $this->catat('  angka dicek: '.implode(', ', $hasil['draf']['angka_dicek'] ?? []));
            }
        }

        $this->catat(sprintf(
            'Ringkasan: lulus %d dari %d kasus; token masuk %d, keluar %d; biaya $%.4f.',
            $lulus, $jalan, $meter->tokenMasuk, $meter->tokenKeluar, $meter->biaya / 1_000_000,
        ));
        $berkas = storage_path('app/uji-draf-'.now()->format('Ymd-His').'.txt');
        file_put_contents($berkas, $this->laporan);
        $this->info("Keluaran disimpan: {$berkas}");

        return $lulus === count($kasus) ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  array{nama: string, jenis: string, judul: string, bahan: array<string, mixed>, bebas_angka: bool, bebas_nama: bool, wajib: string|null}  $kasus
     * @return array{draf: array{isi: array<string, mixed>, angka_dicek: list<string>}|null, galat: string|null}
     */
    private function jalankan(array $kasus, LayananDraf $layanan, PenggunaAktif $pengguna): array
    {
        DB::beginTransaction();

        // finally: data tiruan selalu digulung balik, juga saat galat.
        try {
            [$user, $item] = KasusDraf::buat($kasus['judul']);

            return $pengguna->sebagai($user->id, function () use ($kasus, $layanan, $item): array {
                $layanan->buat(KalenderItem::findOrFail($item), $kasus['jenis'], $kasus['bahan']);

                return ['draf' => $layanan->ringkas($item, $kasus['jenis']), 'galat' => null];
            });
        } catch (GalatDraf $e) {
            return ['draf' => null, 'galat' => $e->kode];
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
