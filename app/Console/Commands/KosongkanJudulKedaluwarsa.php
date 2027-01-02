<?php

namespace App\Console\Commands;

use App\Http\Controllers\Umum\Helper\LayananHapus;
use App\Isolasi\PenggunaAktif;
use App\Models\Kanal\Kanal;
use App\Models\Kanal\Video;
use App\Models\Laporan\LaporanMingguan;
use App\Models\Tanya\Percakapan;
use App\Models\Tanya\Pesan;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class KosongkanJudulKedaluwarsa extends Command
{
    protected $signature = 'kanal:kosongkan-judul';

    protected $description = 'Mengosongkan judul kanal, metadata video, dan narasi laporan, serta menghapus chat yang lewat batas simpan';

    public function handle(PenggunaAktif $pengguna, LayananHapus $hapus): int
    {
        $batas = now()->subDays(Kanal::HARI_SIMPAN_JUDUL);
        $lewat = fn (Builder $kueri) => $kueri->where('judul_diambil_pada', '<=', $batas);
        $videoLewat = fn (Builder $kueri) => $kueri->where('metadata_diambil_pada', '<=', $batas);
        // Narasi bisa memuat judul: dihitung dari judul tertua yang dikirim ke model.
        $narasiLewat = fn (Builder $kueri) => $kueri->whereNotNull('narasi')
            ->whereRaw('coalesce(narasi_judul_pada, narasi_dibuat_pada) <= ?', [$batas]);

        // Chat bisa memuat judul: pesan dihitung dari metadata tertua yang terbawa.
        $pesanLewat = fn (Builder $kueri) => $kueri->whereRaw('coalesce(judul_pada, dibuat_pada) <= ?', [$batas]);
        $percakapanLama = fn (Builder $kueri) => $kueri->where('diperbarui_pada', '<=', $batas);
        // Judul percakapan dikosongkan walau percakapannya masih dipakai.
        $judulLewat = fn (Builder $kueri) => $kueri->whereNotNull('judul')
            ->whereRaw('coalesce(judul_pada, dibuat_pada) <= ?', [$batas]);

        // Lintas pengguna hanya untuk daftar user_id; perubahannya per pengguna.
        $pemilik = Kanal::withoutGlobalScope('pengguna')->where($lewat)->distinct()->pluck('user_id')
            ->merge(Video::withoutGlobalScope('pengguna')->where($videoLewat)->distinct()->pluck('user_id'))
            ->merge(LaporanMingguan::withoutGlobalScope('pengguna')->where($narasiLewat)->distinct()->pluck('user_id'))
            ->merge(Pesan::withoutGlobalScope('pengguna')->where($pesanLewat)->distinct()->pluck('user_id'))
            ->merge(Percakapan::withoutGlobalScope('pengguna')->where($percakapanLama)->distinct()->pluck('user_id'))
            ->merge(Percakapan::withoutGlobalScope('pengguna')->where($judulLewat)->distinct()->pluck('user_id'))
            ->unique();

        $jumlah = 0;
        $jumlahVideo = 0;
        $jumlahNarasi = 0;
        $jumlahPesan = 0;
        foreach ($pemilik as $userId) {
            $pengguna->sebagai((int) $userId, function () use ($hapus, $lewat, $videoLewat, $narasiLewat, $pesanLewat, $percakapanLama, $judulLewat, &$jumlah, &$jumlahVideo, &$jumlahNarasi, &$jumlahPesan): void {
                $jumlahPesan += Pesan::where($pesanLewat)->delete();
                foreach (Percakapan::where($percakapanLama)->pluck('id') as $id) {
                    $hapus->percakapan((int) $id, $percakapanLama);
                }
                Percakapan::where($judulLewat)->update(['judul' => null, 'judul_pada' => null]);
                $jumlahNarasi += LaporanMingguan::where($narasiLewat)->update(['narasi' => null]);
                $jumlah += Kanal::where($lewat)->update(['judul' => null, 'judul_diambil_pada' => null]);
                // Baris video tetap supaya angkanya tidak ikut terhapus.
                $jumlahVideo += Video::where($videoLewat)->update([
                    'judul' => null,
                    'thumbnail_url' => null,
                    'terbit_pada' => null,
                    'durasi' => null,
                    'metadata_diambil_pada' => null,
                ]);
            });
        }

        $this->info("Judul dikosongkan: {$jumlah}, video: {$jumlahVideo}, narasi: {$jumlahNarasi}, pesan chat: {$jumlahPesan}");

        return self::SUCCESS;
    }
}
