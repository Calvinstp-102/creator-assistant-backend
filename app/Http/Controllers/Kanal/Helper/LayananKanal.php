<?php

namespace App\Http\Controllers\Kanal\Helper;

use App\Google\GalatGoogle;
use App\Google\KlienGoogle;
use App\Google\TokenGoogle;
use App\Http\Controllers\Laporan\Helper\LayananLaporan;
use App\Http\Controllers\Laporan\Helper\LayananNotifikasi;
use App\Mail\KanalTerputus;
use App\Models\Akun\Pengaturan;
use App\Models\Akun\User;
use App\Models\Kanal\Kanal;
use App\Models\Laporan\Notifikasi;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Semua method bekerja atas pengguna aktif.
 */
class LayananKanal
{
    public function __construct(
        private readonly KlienGoogle $google,
        private readonly LayananNotifikasi $notifikasi,
    ) {}

    /**
     * Menyimpan kanal hasil OAuth. Mengembalikan kode hasil untuk halaman kanal.
     */
    public function sambungkan(User $user, TokenGoogle $token): string
    {
        if (array_diff(KlienGoogle::SCOPE, $token->scope) !== []) {
            return $this->tolak($token, 'izin_tidak_lengkap');
        }

        if ($token->refresh === null) {
            return $this->tolak($token, 'tanpa_refresh_token');
        }

        // try-catch: token sudah terbit, jadi harus dibereskan bila kanal gagal dibaca.
        try {
            $kanal = $this->google->kanalSaya($token->akses);
        } catch (GalatGoogle $e) {
            $this->buang($token);

            throw $e;
        }

        if ($kanal === null) {
            return $this->tolak($token, 'tanpa_kanal');
        }

        $hasil = DB::transaction(function () use ($user, $token, $kanal): string {
            // Dua balikan bersamaan tidak boleh menghasilkan dua kanal.
            // Akun bisa dihapus selagi pengguna di layar Google.
            if (User::whereKey($user->id)->lockForUpdate()->first() === null) {
                return 'gagal_google';
            }

            // Dikunci supaya tidak dihapus perintah kedaluwarsa di antara baca dan simpan.
            $lama = Kanal::lockForUpdate()->first();

            if ($lama !== null && $lama->youtube_channel_id !== $kanal['id']) {
                return 'kanal_berbeda';
            }

            ($lama ?? new Kanal)->fill([
                'youtube_channel_id' => $kanal['id'],
                'judul' => $kanal['judul'],
                'judul_diambil_pada' => $kanal['judul'] === null ? null : now(),
                'refresh_token' => $token->refresh,
                'status' => Kanal::AKTIF,
                'status_sebab' => null,
                'terputus_pada' => null,
            ])->save();

            return 'tersambung';
        });

        return $hasil === 'tersambung' ? $hasil : $this->tolak($token, $hasil);
    }

    /**
     * Access token untuk kanal aktif; null bila kanal terputus.
     */
    public function tokenAkses(Kanal $kanal): ?string
    {
        if ($kanal->refresh_token === null) {
            return null;
        }

        // try-catch: hanya invalid_grant yang berarti izin mati, gangguan lain diteruskan.
        try {
            $token = $this->google->segarkan($kanal->refresh_token);
            $kanal->izin_dicek_pada = now();
            $kanal->save();

            return $token;
        } catch (GalatGoogle $e) {
            if ($e->kodeGoogle !== 'invalid_grant') {
                throw $e;
            }
        }

        $this->tandaiTokenMati($kanal);

        return null;
    }

    /**
     * false bila akses di Google harus dicabut sendiri oleh pengguna.
     */
    public function cabut(Kanal $kanal): bool
    {
        // Token mati berarti izinnya sudah tidak berlaku di Google.
        if ($kanal->refresh_token === null) {
            return $kanal->status_sebab === Kanal::TOKEN_MATI;
        }

        return $this->google->cabut($kanal->refresh_token);
    }

    private function tandaiTokenMati(Kanal $kanal): void
    {
        // Syarat token lama: sambung ulang yang terjadi bersamaan tidak tertimpa, email sekali saja.
        $berubah = Kanal::whereKey($kanal->id)
            ->where('refresh_token', $kanal->getRawOriginal('refresh_token'))
            ->update([
                'refresh_token' => null,
                'status' => Kanal::TERPUTUS,
                'status_sebab' => Kanal::TOKEN_MATI,
                'terputus_pada' => now(),
            ]);

        $kanal->refresh();

        $hapusPada = $kanal->dihapusPada();

        if ($berubah !== 1 || $hapusPada === null) {
            return;
        }

        $this->notifikasi->buat(
            Notifikasi::KANAL_TERPUTUS,
            $this->kunciTerputus($kanal),
            // email_tertunda tidak dikirim API; notifikasi tanpa tanda ini tidak pernah diemail ulang.
            ['dihapus_pada' => $hapusPada->toIso8601String(), 'email_tertunda' => true],
            $kanal->id,
        );

        $this->emailTerputus($kanal);
    }

    /**
     * Mengirim email kanal terputus yang belum terkirim; aman dipanggil tiap jalan.
     * diemail_pada diklaim sebelum kirim dan hanya dilepas bila email pasti belum keluar.
     */
    public function emailTerputus(Kanal $kanal): void
    {
        $hapusPada = $kanal->dihapusPada();

        if ($kanal->status_sebab !== Kanal::TOKEN_MATI || $hapusPada === null || ! Pengaturan::aktif()->email_kanal_terputus) {
            return;
        }

        $notifikasi = fn () => Notifikasi::where('jenis', Notifikasi::KANAL_TERPUTUS)
            ->where('kunci_dedup', $this->kunciTerputus($kanal));

        if ($notifikasi()->where('data->email_tertunda', true)->whereNull('diemail_pada')->update(['diemail_pada' => now()]) !== 1) {
            return;
        }

        $user = User::findOrFail($kanal->user_id);

        // try-catch: email yang gagal tidak boleh menggagalkan rekaman.
        try {
            Mail::to($user->email)->send(new KanalTerputus($hapusPada->setTimezone($user->zona_waktu)));
        } catch (Throwable $e) {
            if (LayananLaporan::belumTerkirim($e)) {
                $notifikasi()->update(['diemail_pada' => null]);
            }

            Log::warning('Email kanal terputus gagal.', ['kanal_id' => $kanal->id, 'jenis' => $e::class]);
        }
    }

    private function kunciTerputus(Kanal $kanal): string
    {
        return "kanal_terputus:{$kanal->id}:{$kanal->terputus_pada?->getTimestamp()}";
    }

    private function tolak(TokenGoogle $token, string $kode): string
    {
        $this->buang($token);

        return $kode;
    }

    /**
     * Mencabut token yang tidak dipakai. Dilewati bila ada kanal aktif: pencabutan
     * mengenai seluruh izin akun Google, jadi token kanal itu ikut mati.
     */
    private function buang(TokenGoogle $token): void
    {
        if (! Kanal::where('status', Kanal::AKTIF)->exists()) {
            $this->google->cabut($token->refresh ?? $token->akses);
        }
    }
}
