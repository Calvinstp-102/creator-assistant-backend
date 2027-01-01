<?php

namespace App\Http\Controllers\Rencana\Helper;

use App\Http\Controllers\Laporan\Helper\LayananLaporan;
use App\Http\Controllers\Laporan\Helper\LayananNotifikasi;
use App\Http\Controllers\Umum\Helper\KunciInduk;
use App\Http\Controllers\Umum\Helper\Modul;
use App\Isolasi\PenggunaAktif;
use App\Mail\PengingatGabungan;
use App\Models\Akun\Pengaturan;
use App\Models\Akun\User;
use App\Models\Episode\Ide;
use App\Models\Episode\TahapPersiapan;
use App\Models\Kanal\Kanal;
use App\Models\Kanal\StatistikKanalHarian;
use App\Models\Laporan\Notifikasi;
use App\Models\Rencana\KalenderItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Selain kirim, method publik hanya membuat notifikasi; kirim mengumpulkannya jadi satu email.
 * Semua method bekerja atas pengguna aktif.
 */
class LayananPengingat
{
    private const HARI_MOMEN = 30;

    /** Menurun: yang pertama cocok adalah yang tertinggi. */
    private const TONGGAK = [1_000_000, 500_000, 100_000, 50_000, 10_000, 5_000, 1_000, 500, 100];

    public function __construct(
        private readonly PenggunaAktif $pengguna,
        private readonly LayananNotifikasi $notifikasi,
        private readonly LayananTarget $sasaran,
    ) {}

    /** "Lama tidak upload" dihitung dari kalender pengguna, bukan dari YouTube. */
    public function periksa(): void
    {
        $terakhir = KalenderItem::where('status', KalenderItem::TERBIT)->max('terbit_pada');

        if (! is_string($terakhir)) {
            return;
        }

        $hari = (int) CarbonImmutable::parse($terakhir)->diffInDays($this->hariIni($this->user()));

        // Paling banyak satu pengingat per 24 jam, juga bila tanggal terbit terakhir diubah.
        $baruSaja = Notifikasi::where('jenis', Notifikasi::LAMA_TIDAK_UPLOAD)
            ->where('dibuat_pada', '>', now()->subDay())
            ->exists();

        if ($hari < Pengaturan::aktif()->hari_tanpa_upload || $baruSaja) {
            return;
        }

        $this->notifikasi->buat(
            Notifikasi::LAMA_TIDAK_UPLOAD,
            "lama_tidak_upload:{$terakhir}",
            ['hari' => $hari, 'terakhir_terbit' => $terakhir],
        );
    }

    /** Pengingat H-3 dan H-1 untuk episode dijadwalkan. Tahap yang terlewat menyusul selama jadwal belum lewat. */
    public function jadwal(): void
    {
        $hariIni = $this->hariIni($this->user());

        // Item dikunci sampai notifikasinya tersimpan: hapus yang bersamaan tidak meninggalkan salinan judul.
        DB::transaction(function () use ($hariIni): void {
            // Akun dulu, sebelum kunci lain: urutan sama dengan hapus akun.
            KunciInduk::wajibAkun($this->pengguna->id());
            $items = KalenderItem::where('status', KalenderItem::DIJADWALKAN)
                ->whereBetween('jadwal_pada', [$hariIni->toDateString(), $hariIni->addDays(3)->toDateString()])
                ->orderBy('jadwal_pada')->orderBy('id')->lockForUpdate()->get();

            foreach ($items as $item) {
                $tanggal = (string) $item->jadwal_pada;
                $sisa = (int) $hariIni->diffInDays(CarbonImmutable::parse($tanggal));
                $tahap = $sisa >= 2 ? 'h3' : 'h1';
                $data = ['kalender_item_id' => $item->id, 'judul' => $item->judul, 'jadwal_pada' => $tanggal, 'sisa_hari' => $sisa];

                $this->notifikasi->buat(Notifikasi::JADWAL_DEKAT, "jadwal:{$item->id}:{$tanggal}:{$tahap}", $data);
            }
        });
    }

    /** Tahap persiapan yang tenggatnya tiba, sekali per tenggat. */
    public function tahap(): void
    {
        $hariIni = $this->hariIni($this->user())->toDateString();

        DB::transaction(function () use ($hariIni): void {
            // Akun dulu, sebelum kunci lain: urutan sama dengan hapus akun.
            KunciInduk::wajibAkun($this->pengguna->id());
            $jatuhTempo = fn () => TahapPersiapan::whereNull('selesai_pada')->where('tenggat', '<=', $hariIni);
            // Item dikunci dulu, baru tahapnya dibaca: urutan kunci sama dengan ubah dan hapus.
            $items = KalenderItem::whereIn('id', $jatuhTempo()->select('kalender_item_id'))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            foreach ($jatuhTempo()->orderBy('tenggat')->orderBy('id')->get() as $tahap) {
                $item = $items->get($tahap->kalender_item_id);

                if ($item === null || $item->status !== $this->statusUntuk($tahap->tahap)) {
                    continue;
                }

                $this->notifikasi->buat(
                    Notifikasi::TAHAP_TENGGAT,
                    "tahap:{$item->id}:{$tahap->tahap}:{$tahap->tenggat}",
                    ['kalender_item_id' => $item->id, 'judul' => $item->judul, 'tahap' => $tahap->tahap, 'tenggat' => $tahap->tenggat],
                );
            }
        });
    }

    /** Ide aktif yang lama tidak disentuh. */
    public function ide(): void
    {
        DB::transaction(function (): void {
            KunciInduk::wajibAkun($this->pengguna->id());
            $lama = Ide::where('status', Ide::AKTIF)->where('disentuh_pada', '<=', now()->subDays(Ide::HARI_LAMA))
                ->orderBy('id')->lockForUpdate()->get();

            foreach ($lama as $ide) {
                $this->notifikasi->buat(
                    Notifikasi::IDE_LAMA,
                    $this->kunciIde($ide),
                    ['ide_id' => $ide->id, 'judul' => $ide->judul, 'hari' => $this->umur($ide)],
                );
            }
        });
    }

    /** Hari besar dalam 30 hari ke depan, sekali per momen dan tanggal. */
    public function momen(): void
    {
        if (! Pengaturan::aktif()->ingatkan_momen) {
            return;
        }

        $hariIni = $this->hariIni($this->user());

        foreach (LayananMomen::semua() as $momen) {
            $lagi = (int) $hariIni->diffInDays(CarbonImmutable::parse($momen['tanggal']));

            if ($lagi < 0 || $lagi > self::HARI_MOMEN) {
                continue;
            }

            $this->notifikasi->buat(
                Notifikasi::MOMEN_DEKAT,
                "momen:{$momen['nama']}:{$momen['tanggal']}",
                [...$momen, 'hari_lagi' => $lagi],
            );
        }
    }

    /** Target yang belum tercapai menjelang akhir periode, sekali per periode. */
    public function target(): void
    {
        $hariIni = $this->hariIni($this->user());
        $t = $this->sasaran->berjalan($hariIni);

        if ($t === null || $t['terbit'] >= $t['jumlah']) {
            return;
        }

        // Mingguan sejak Jumat, bulanan sejak 7 hari terakhir.
        $sejak = CarbonImmutable::parse($t['sampai'])->subDays($t['periode'] === 'bulan' ? 6 : 2);

        if ($hariIni->lt($sejak)) {
            return;
        }

        $this->notifikasi->buat(
            Notifikasi::TARGET_BELUM,
            "target:{$t['periode']}:{$t['mulai']}",
            ['periode' => $t['periode'], 'target' => $t['jumlah'], 'terbit' => $t['terbit'], 'sampai' => $t['sampai']],
        );
    }

    /**
     * Tonggak subscriber baru per kanal. Pemeriksaan pertama sebuah kanal hanya mencatat: capaian lama
     * tidak dirayakan. Catatan tidak pernah turun. Kanal tanpa angka tidak dicatat, supaya angka
     * pertamanya tidak dianggap capaian baru.
     */
    public function tonggak(): void
    {
        $terbaru = StatistikKanalHarian::whereNotNull('sub_total')
            ->selectRaw('distinct on (kanal_id) kanal_id, sub_total')
            ->orderBy('kanal_id')->orderByDesc('tanggal')->get();

        foreach ($terbaru as $baris) {
            $this->catatTonggak((int) $baris->getAttribute('kanal_id'), (int) $baris->getAttribute('sub_total'));
        }
    }

    private function catatTonggak(int $kanalId, int $total): void
    {
        $capai = 0;

        foreach (self::TONGGAK as $batas) {
            if ($total >= $batas) {
                $capai = $batas;
                break;
            }
        }

        DB::transaction(function () use ($kanalId, $capai): void {
            KunciInduk::wajibAkun($this->pengguna->id());
            // Kanal bisa terhapus sejak angkanya dibaca.
            $kanal = Kanal::lockForUpdate()->find($kanalId);

            if ($kanal === null) {
                return;
            }

            $catatan = $kanal->tonggak_subscriber;

            if ($catatan !== null && $capai <= $catatan) {
                return;
            }

            $kanal->tonggak_subscriber = $capai;
            $kanal->save();

            if ($catatan !== null) {
                $this->notifikasi->buat(Notifikasi::TONGGAK_SUBSCRIBER, "tonggak:{$kanalId}:{$capai}", ['jumlah' => $capai], $kanalId);
            }
        });
    }

    /**
     * Satu email berisi semua pengingat yang belum diemail, paling banyak sekali per hari lokal.
     * false bila email gagal dikirim.
     */
    public function kirim(): bool
    {
        if (! Pengaturan::aktif()->email_pengingat) {
            return true;
        }

        // Pengingat episode yang tersisa tidak ikut diemail selama modulnya mati.
        $jenis = Modul::aktif('episode')
            ? Notifikasi::PENGINGAT
            : array_diff(Notifikasi::PENGINGAT, [Notifikasi::TAHAP_TENGGAT, Notifikasi::IDE_LAMA]);

        $notifikasi = Notifikasi::whereIn('jenis', $jenis)
            ->whereNull('diemail_pada')
            ->where('dibuat_pada', '>=', now()->subDays(Notifikasi::HARI_MASIH_DIEMAIL))
            ->orderBy('dibuat_pada')->orderBy('id')->get();

        if ($notifikasi->isEmpty()) {
            return true;
        }

        $user = $this->user();
        $hariIni = $this->hariIni($user);
        [$isi, $dipakai] = $this->susun($notifikasi, $hariIni);

        if ($dipakai === []) {
            return true;
        }

        // Dibentuk sebelum klaim: salah konfigurasi tidak boleh meninggalkan klaim.
        $pengirim = Mail::mailer();
        $lama = DB::table('users')->where('id', $user->id)->value('email_pengingat_tanggal');

        // Klaim tersimpan sebelum kirim: satu proses saja yang lolos hari ini.
        $klaim = DB::table('users')->where('id', $user->id)
            ->where(fn ($k) => $k->whereNull('email_pengingat_tanggal')->orWhere('email_pengingat_tanggal', '<', $hariIni->toDateString()))
            ->update(['email_pengingat_tanggal' => $hariIni->toDateString()]);

        if ($klaim !== 1) {
            return true;
        }

        try {
            $pengirim->to($user->email)->send(new PengingatGabungan(...$isi));
        } catch (Throwable $e) {
            if (LayananLaporan::belumTerkirim($e)) {
                DB::table('users')->where('id', $user->id)->update(['email_pengingat_tanggal' => $lama]);
            }

            // Jenis galat saja: pesan SMTP memuat alamat email.
            Log::warning('Email pengingat gagal.', ['user_id' => $user->id, 'jenis' => $e::class]);

            return false;
        }

        Notifikasi::whereIn('id', $dipakai)->update(['diemail_pada' => now()]);

        return true;
    }

    /**
     * Isi email dari keadaan saat ini: yang sudah selesai, batal, lewat, atau berubah dibuang.
     *
     * @param  Collection<int, Notifikasi>  $notifikasi
     * @return array{array{upload: array{hari: int, terakhir: string}|null, jadwal: list<array{judul: string, tanggal: string, sisa: int}>, tahap: list<array{judul: string, tahap: string, tenggat: string}>, ide: list<array{judul: string, hari: int}>, momen: list<array{nama: string, tanggal: string, lagi: int, perkiraan: bool}>, target: array{periode: string, jumlah: int, terbit: int, sampai: string}|null, tonggak: list<int>}, list<int>}
     */
    private function susun(Collection $notifikasi, CarbonImmutable $hariIni): array
    {
        $upload = $target = null;
        $jadwal = $tahap = $ide = $momen = $tonggak = [];
        $dipakai = [];

        foreach ($notifikasi as $n) {
            $data = $n->data;

            if ($n->jenis === Notifikasi::LAMA_TIDAK_UPLOAD) {
                $terakhir = KalenderItem::where('status', KalenderItem::TERBIT)->max('terbit_pada');

                if (! is_string($terakhir) || $terakhir !== ($data['terakhir_terbit'] ?? null)) {
                    continue;
                }

                $upload = ['hari' => (int) CarbonImmutable::parse($terakhir)->diffInDays($hariIni), 'terakhir' => $terakhir];
            } elseif ($n->jenis === Notifikasi::JADWAL_DEKAT) {
                $item = KalenderItem::find($data['kalender_item_id'] ?? 0);

                if ($item === null || $item->status !== KalenderItem::DIJADWALKAN || $item->jadwal_pada === null
                    || $item->jadwal_pada !== ($data['jadwal_pada'] ?? null) || $item->jadwal_pada < $hariIni->toDateString()) {
                    continue;
                }

                // H-3 dan H-1 yang sama-sama belum diemail cukup satu baris.
                $jadwal[$item->id] = [
                    'judul' => $item->judul,
                    'tanggal' => $item->jadwal_pada,
                    'sisa' => (int) $hariIni->diffInDays(CarbonImmutable::parse($item->jadwal_pada)),
                ];
            } elseif ($n->jenis === Notifikasi::TAHAP_TENGGAT) {
                $item = KalenderItem::find($data['kalender_item_id'] ?? 0);
                $baris = TahapPersiapan::where('kalender_item_id', $data['kalender_item_id'] ?? 0)
                    ->where('tahap', $data['tahap'] ?? '')->whereNull('selesai_pada')->first();

                if ($item === null || $baris === null || $baris->tenggat !== ($data['tenggat'] ?? null)
                    || $item->status !== $this->statusUntuk($baris->tahap)) {
                    continue;
                }

                $tahap[] = ['judul' => $item->judul, 'tahap' => $baris->tahap, 'tenggat' => $baris->tenggat];
            } elseif ($n->jenis === Notifikasi::MOMEN_DEKAT) {
                // Harus masih ada di daftar dengan tanggal yang sama: tanggal perkiraan bisa dikoreksi.
                $baris = collect(LayananMomen::semua())->first(fn (array $m): bool => $m['nama'] === ($data['nama'] ?? null)
                    && $m['tanggal'] === ($data['tanggal'] ?? null));

                if (! Pengaturan::aktif()->ingatkan_momen || $baris === null || $baris['tanggal'] < $hariIni->toDateString()) {
                    continue;
                }

                $momen[] = [
                    'nama' => $baris['nama'],
                    'tanggal' => $baris['tanggal'],
                    'lagi' => (int) $hariIni->diffInDays(CarbonImmutable::parse($baris['tanggal'])),
                    'perkiraan' => $baris['perkiraan'],
                ];
            } elseif ($n->jenis === Notifikasi::TARGET_BELUM) {
                $t = $this->sasaran->berjalan($hariIni);

                if ($t === null || $t['periode'] !== ($data['periode'] ?? null) || $t['sampai'] !== ($data['sampai'] ?? null)
                    || $t['terbit'] >= $t['jumlah']) {
                    continue;
                }

                $target = ['periode' => $t['periode'], 'jumlah' => $t['jumlah'], 'terbit' => $t['terbit'], 'sampai' => $t['sampai']];
            } elseif ($n->jenis === Notifikasi::TONGGAK_SUBSCRIBER) {
                $tonggak[] = (int) ($data['jumlah'] ?? 0);
            } else {
                $baris = Ide::find($data['ide_id'] ?? 0);

                // Disentuh sesudah notifikasi dibuat berarti tidak lama lagi.
                if ($baris === null || $baris->status !== Ide::AKTIF
                    || $baris->disentuh_pada->gt(now()->subDays(Ide::HARI_LAMA))) {
                    continue;
                }

                $ide[] = ['judul' => $baris->judul, 'hari' => $this->umur($baris)];
            }

            $dipakai[] = $n->id;
        }

        usort($momen, fn (array $a, array $b): int => $a['tanggal'] <=> $b['tanggal']);

        return [[
            'upload' => $upload, 'jadwal' => array_values($jadwal), 'tahap' => $tahap, 'ide' => $ide,
            'momen' => $momen, 'target' => $target, 'tonggak' => $tonggak,
        ], $dipakai];
    }

    /** Klip dan bagikan menunggu episode terbit, tahap lain menunggu episode dijadwalkan. */
    private function statusUntuk(string $tahap): string
    {
        return isset(TahapPersiapan::SESUDAH_TERBIT[$tahap]) ? KalenderItem::TERBIT : KalenderItem::DIJADWALKAN;
    }

    /** Memuat disentuh_pada: ide yang disentuh lalu dibiarkan lagi diingatkan lagi. */
    private function kunciIde(Ide $ide): string
    {
        return "ide:{$ide->id}:{$ide->disentuh_pada->getTimestamp()}";
    }

    private function umur(Ide $ide): int
    {
        return (int) $ide->disentuh_pada->diffInDays(now());
    }

    private function user(): User
    {
        return User::findOrFail($this->pengguna->id());
    }

    private function hariIni(User $user): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now($user->zona_waktu)->toDateString());
    }
}
