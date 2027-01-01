<?php

namespace App\Http\Controllers\Umum\Helper;

use App\Isolasi\PenggunaAktif;
use App\Models\Akun\Undangan;
use App\Models\Akun\User;
use App\Models\Kanal\Kanal;
use App\Models\Rencana\KalenderItem;
use App\Models\Tanya\Percakapan;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Satu-satunya jalur hapus baris beranak (tidak ada foreign key): induk dikunci FOR UPDATE, lalu anak dulu.
 * Tabel anak baru wajib ditambahkan di sini. Selain akun, modul, dan menu (milik semua akun), method bekerja
 * atas pengguna aktif.
 */
class LayananHapus
{
    /** Percobaan ulang bila berselisih kunci dengan penulis lain. */
    private const PERCOBAAN = 3;

    public function __construct(private readonly PenggunaAktif $pengguna) {}

    /** Semua data akun, sesi, dan undangannya. Catatan pemakaian AI tetap, tanpa identitas. */
    public function akun(User $user): void
    {
        DB::transaction(function () use ($user): void {
            if (User::whereKey($user->id)->lockForUpdate()->value('id') === null) {
                return;
            }

            $milik = fn (string $tabel): Builder => DB::table($tabel)->where('user_id', $user->id);

            // Induk di bawah akun dikunci dulu: penulisnya hanya mengunci induk terdekat.
            foreach (['kanal', 'percakapan', 'video', 'kalender_item'] as $induk) {
                $milik($induk)->orderBy('id')->lockForUpdate()->pluck('id');
            }

            foreach ([
                'pesan', 'percakapan', 'statistik_video_harian', 'ringkasan_video', 'draf_episode', 'tahap_persiapan',
                'kalender_item', 'video', 'statistik_kanal_harian', 'ringkasan_periode', 'rekam_jalan',
                'laporan_mingguan', 'notifikasi', 'kanal', 'rencana_mingguan', 'ide', 'pengaturan', 'susunan_widget',
                'modul_pengguna', 'anggaran_ai',
            ] as $tabel) {
                $milik($tabel)->delete();
            }

            // Sesudah anggaran_ai: urutan kunci sama dengan BukuBiaya.
            $milik('pemakaian_ai')->update(['user_id' => null]);

            DB::table((string) config('session.table'))->where('user_id', $user->id)->delete();
            Undangan::where('email', $user->email)->delete();
            User::whereKey($user->id)->delete();
        }, self::PERCOBAAN);
    }

    /**
     * Kanal beserta seluruh datanya.
     *
     * @param  Closure|null  $syarat  diperiksa lagi di bawah kunci; kanal yang tidak lagi memenuhi dibiarkan
     * @return bool true bila terhapus
     */
    public function kanal(Kanal $kanal, ?Closure $syarat = null): bool
    {
        return DB::transaction(function () use ($kanal, $syarat): bool {
            $kueri = Kanal::whereKey($kanal->id);

            if ($syarat !== null) {
                $kueri->where($syarat);
            }

            if ($kueri->lockForUpdate()->value('id') === null) {
                return false;
            }

            $milik = fn (string $tabel): Builder => DB::table($tabel)->where('user_id', $this->pengguna->id());
            $percakapan = $milik('percakapan')->where('kanal_id', $kanal->id)->orderBy('id')->lockForUpdate()->pluck('id')->all();
            $milik('pesan')->whereIn('percakapan_id', $percakapan)->delete();
            $milik('percakapan')->whereIn('id', $percakapan)->delete();
            $this->video($milik('video')->where('kanal_id', $kanal->id));

            foreach (['statistik_kanal_harian', 'ringkasan_periode', 'rekam_jalan', 'laporan_mingguan', 'notifikasi'] as $tabel) {
                $milik($tabel)->where('kanal_id', $kanal->id)->delete();
            }

            $milik('kanal')->where('id', $kanal->id)->delete();

            return true;
        }, self::PERCOBAAN);
    }

    /**
     * Video yang sudah tidak ada di daftar unggahan. Pemanggil memastikan daftarnya utuh dan tidak kosong,
     * sudah mengunci kanal, dan berada dalam transaksi.
     *
     * @param  list<string>  $idYoutube  yang masih ada
     */
    public function videoHilang(Kanal $kanal, array $idYoutube): void
    {
        $this->video(DB::table('video')->where('user_id', $this->pengguna->id())
            ->where('kanal_id', $kanal->id)->whereNotIn('youtube_video_id', $idYoutube));
    }

    /**
     * @param  Closure|null  $syarat  diperiksa lagi di bawah kunci
     */
    public function percakapan(int $id, ?Closure $syarat = null): void
    {
        DB::transaction(function () use ($id, $syarat): void {
            $kueri = Percakapan::whereKey($id);

            if ($syarat !== null) {
                $kueri->where($syarat);
            }

            if ($kueri->lockForUpdate()->value('id') === null) {
                return;
            }

            $user = $this->pengguna->id();
            DB::table('pesan')->where('user_id', $user)->where('percakapan_id', $id)->delete();
            DB::table('percakapan')->where('user_id', $user)->where('id', $id)->delete();
        }, self::PERCOBAAN);
    }

    /** Item kalender beserta tahap dan drafnya. Notifikasinya urusan pemanggil. */
    public function item(int $id): void
    {
        DB::transaction(function () use ($id): void {
            if (KalenderItem::whereKey($id)->lockForUpdate()->value('id') === null) {
                return;
            }

            $user = $this->pengguna->id();

            foreach (['tahap_persiapan', 'draf_episode'] as $tabel) {
                DB::table($tabel)->where('user_id', $user)->where('kalender_item_id', $id)->delete();
            }

            DB::table('kalender_item')->where('user_id', $user)->where('id', $id)->delete();
        }, self::PERCOBAAN);
    }

    /** Modul beserta menunya dan pilihan semua pengguna untuknya. Pemanggil menolak modul bawaan. */
    public function modul(int $id): void
    {
        DB::transaction(function () use ($id): void {
            if (DB::table('modul')->where('id', $id)->lockForUpdate()->value('id') === null) {
                return;
            }

            foreach (DB::table('menu')->where('modul_id', $id)->pluck('id') as $menu) {
                $this->menu((int) $menu);
            }

            DB::table('modul_pengguna')->where('modul_id', $id)->delete();
            DB::table('modul')->where('butuh_id', $id)->update(['butuh_id' => null]);
            DB::table('modul')->where('id', $id)->delete();
        }, self::PERCOBAAN);
    }

    /** Menu beserta sub menunya. */
    public function menu(int $id): void
    {
        DB::transaction(function () use ($id): void {
            if (DB::table('menu')->where('id', $id)->lockForUpdate()->value('id') === null) {
                return;
            }

            DB::table('menu')->where('induk_id', $id)->delete();
            DB::table('menu')->where('id', $id)->delete();
        }, self::PERCOBAAN);
    }

    /** Video dikunci dulu supaya tidak dipasang ke item kalender selagi dihapus. */
    private function video(Builder $video): void
    {
        $id = $video->orderBy('id')->lockForUpdate()->pluck('id')->all();

        if ($id === []) {
            return;
        }

        $milik = fn (string $tabel): Builder => DB::table($tabel)->where('user_id', $this->pengguna->id());
        $milik('statistik_video_harian')->whereIn('video_id', $id)->delete();
        $milik('ringkasan_video')->whereIn('video_id', $id)->delete();
        $milik('kalender_item')->whereIn('video_id', $id)->update(['video_id' => null]);
        $milik('video')->whereIn('id', $id)->delete();
    }
}
