<?php

namespace App\Layanan;

use App\Isolasi\PenggunaAktif;
use App\Mail\PengingatGabungan;
use App\Models\Ide;
use App\Models\KalenderItem;
use App\Models\Notifikasi;
use App\Models\Pengaturan;
use App\Models\TahapPersiapan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * periksa, jadwal, tahap, dan ide hanya membuat notifikasi; kirim mengumpulkannya jadi satu email.
 * Semua method bekerja atas pengguna aktif.
 */
class LayananPengingat
{
    public function __construct(
        private readonly PenggunaAktif $pengguna,
        private readonly LayananNotifikasi $notifikasi,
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

    /**
     * Satu email berisi semua pengingat yang belum diemail, paling banyak sekali per hari lokal.
     * false bila email gagal dikirim.
     */
    public function kirim(): bool
    {
        if (! Pengaturan::aktif()->email_pengingat) {
            return true;
        }

        $notifikasi = Notifikasi::whereIn('jenis', Notifikasi::PENGINGAT)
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
     * @return array{array{upload: array{hari: int, terakhir: string}|null, jadwal: list<array{judul: string, tanggal: string, sisa: int}>, tahap: list<array{judul: string, tahap: string, tenggat: string}>, ide: list<array{judul: string, hari: int}>}, list<int>}
     */
    private function susun(Collection $notifikasi, CarbonImmutable $hariIni): array
    {
        $upload = null;
        $jadwal = $tahap = $ide = [];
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

        return [['upload' => $upload, 'jadwal' => array_values($jadwal), 'tahap' => $tahap, 'ide' => $ide], $dipakai];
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
