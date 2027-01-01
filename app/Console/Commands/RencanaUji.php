<?php

namespace App\Console\Commands;

use App\Ai\BukuBiaya;
use App\Ai\PenyediaAi;
use App\Ai\Uji\KasusRencana;
use App\Ai\Uji\PenyediaBerbatas;
use App\Http\Controllers\Rencana\Helper\GalatRencana;
use App\Http\Controllers\Rencana\Helper\LayananRencana;
use App\Http\Controllers\Rencana\Helper\PemeriksaRencana;
use App\Isolasi\PenggunaAktif;
use App\Models\Rencana\RencanaMingguan;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Uji model usul rencana dengan data tiruan. Memanggil model sungguhan bila kuncinya terpasang. */
class RencanaUji extends Command
{
    private const TANPA_BATAS = 1_000_000_000_000;

    protected $signature = 'rencana:uji {--model= : bawaan model aplikasi}
        {--batas=0.05 : batas biaya seluruh jalan, USD}';

    protected $description = 'Menjalankan kasus uji usul rencana pada basis data uji, lalu menggulung balik datanya';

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

        if (! $ai->siap() || ! Schema::hasTable('rencana_mingguan')) {
            $this->error('Kunci model belum terpasang, atau basis data uji belum dimigrasi.');

            return self::FAILURE;
        }

        // Batas aplikasi tidak ikut diuji di sini; batas jalan dijaga PenyediaBerbatas.
        config(['ai.model' => $model, 'ai.batas_global' => self::TANPA_BATAS, 'ai.batas_pengguna' => self::TANPA_BATAS]);

        $meter = new PenyediaBerbatas($ai, $buku, (int) round((float) $batas * 1_000_000));
        $layanan = new LayananRencana($meter, $buku, new PemeriksaRencana);
        $kasus = KasusRencana::daftar();
        [$lulus, $jalan] = [0, 0];
        $this->catat("== Model {$model}");

        foreach ($kasus as $i => $k) {
            $hasil = $this->jalankan($k, $layanan, $pengguna);
            $mentah = $meter->ambilTeks();

            if ($meter->habis) {
                $this->catat(sprintf('Dihentikan: batas biaya uji $%.2f tercapai; kasus selebihnya tidak dijalankan.', (float) $batas));
                break;
            }

            $alasan = match (true) {
                $k['jumlah'] === 0 => $hasil['galat'] === 'minggu_penuh' && $mentah === null ? null : 'seharusnya minggu_penuh tanpa memanggil',
                $hasil['galat'] !== null => $hasil['galat'],
                default => KasusRencana::nilai($k, $hasil['usulan']),
            };
            $jalan++;
            $lulus += $alasan === null ? 1 : 0;

            $this->catat(sprintf('#%d %s %s', $i + 1, $alasan === null ? 'LULUS' : 'TIDAK', $k['nama']));

            if ($alasan !== null) {
                $this->catat("  alasan: {$alasan}");
            }

            // Jawaban mentah ikut dicatat: butir yang dibuang dan alasan yang dikosongkan hanya terlihat di sini.
            if ($mentah !== null) {
                $this->catat('  model: '.$mentah);
                $klaim = KasusRencana::klaimMentah($mentah);
                $this->catat('  klaim di keluaran mentah: '.($klaim === [] ? '-' : implode(', ', $klaim)));
                $this->catat('  usul: '.json_encode($hasil['usulan'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
        }

        $this->catat(sprintf(
            'Ringkasan: lulus %d dari %d kasus; token masuk %d, keluar %d; biaya $%.4f.',
            $lulus, $jalan, $meter->tokenMasuk, $meter->tokenKeluar, $meter->biaya / 1_000_000,
        ));
        $berkas = storage_path('app/uji-rencana-'.now()->format('Ymd-His').'.txt');
        file_put_contents($berkas, $this->laporan);
        $this->info("Keluaran disimpan: {$berkas}");

        return $lulus === count($kasus) ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  array{nama: string, ide: list<array{string, string|null}>, target: int|null, terisi: int, jumlah: int, dari_ide: int}  $kasus
     * @return array{usulan: list<array{tanggal: string, judul: string, ide_id: int|null, asal: string, alasan: string|null}>, galat: string|null}
     */
    private function jalankan(array $kasus, LayananRencana $layanan, PenggunaAktif $pengguna): array
    {
        DB::beginTransaction();

        // finally: data tiruan selalu digulung balik, juga saat galat.
        try {
            $minggu = LayananRencana::mingguDepan('Asia/Jakarta');
            $user = KasusRencana::buat($kasus, $minggu);

            return $pengguna->sebagai($user->id, function () use ($layanan, $minggu): array {
                $layanan->buat($minggu);

                return ['usulan' => RencanaMingguan::firstOrFail()->usulan, 'galat' => null];
            });
        } catch (GalatRencana $e) {
            return ['usulan' => [], 'galat' => $e->kode];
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
