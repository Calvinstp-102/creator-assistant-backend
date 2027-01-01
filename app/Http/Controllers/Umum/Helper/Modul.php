<?php

namespace App\Http\Controllers\Umum\Helper;

use App\Isolasi\PenggunaAktif;
use App\Models\Umum\Modul as BarisModul;
use App\Models\Umum\ModulPengguna;

/**
 * Keadaan modul bagi pengguna aktif: wajib, atau aktif untuk semua akun, tidak dimatikan pengguna itu,
 * dan modul yang dibutuhkannya menyala. Sengaja tanpa cache statis.
 */
class Modul
{
    private const SELALU = ['akun', 'kanal'];

    private const INGATAN = 'modul.keadaan';

    /** Nama yang tidak dikenal dianggap mati. */
    public static function aktif(string $nama): bool
    {
        return in_array($nama, self::SELALU, true) || (self::keadaan()[$nama]['nyala'] ?? false);
    }

    /**
     * Semua modul menurut urutan tampil, berkunci kode.
     *
     * @return array<string, array{modul: BarisModul, butuh: string|null, saya: bool, nyala: bool}>
     */
    public static function keadaan(): array
    {
        $pengguna = app(PenggunaAktif::class)->id();
        $permintaan = request();
        // Hanya permintaan HTTP yang diingat; perintah dan job berganti pengguna dan harus membaca ulang.
        $diingat = $permintaan->route() !== null;
        $kunci = self::INGATAN.".{$pengguna}";

        if ($diingat && $permintaan->attributes->has($kunci)) {
            return $permintaan->attributes->get($kunci);
        }

        $hasil = self::baca();

        if ($diingat) {
            $permintaan->attributes->set($kunci, $hasil);
        }

        return $hasil;
    }

    /** Dipanggil sesudah sakelar diubah dalam permintaan yang sama. */
    public static function lupakan(): void
    {
        request()->attributes->remove(self::INGATAN.'.'.app(PenggunaAktif::class)->id());
    }

    /**
     * @return array<string, array{modul: BarisModul, butuh: string|null, saya: bool, nyala: bool}>
     */
    private static function baca(): array
    {
        $modul = BarisModul::orderBy('urut')->orderBy('id')->get()->keyBy('id');
        $pilihan = ModulPengguna::pluck('aktif', 'modul_id');

        // $dilalui memutus rantai butuh yang melingkar: dianggap mati.
        $nyala = function (BarisModul $m, array $dilalui = []) use (&$nyala, $modul, $pilihan): bool {
            if ($m->wajib || in_array($m->kode, self::SELALU, true)) {
                return true;
            }

            if (! $m->aktif || ! ($pilihan[$m->id] ?? true) || isset($dilalui[$m->id])) {
                return false;
            }

            if ($m->butuh_id === null) {
                return true;
            }

            $butuh = $modul->get($m->butuh_id);

            return $butuh !== null && $nyala($butuh, $dilalui + [$m->id => true]);
        };

        $hasil = [];

        foreach ($modul as $m) {
            $hasil[$m->kode] = [
                'modul' => $m,
                'butuh' => $m->butuh_id === null ? null : $modul->get($m->butuh_id)?->kode,
                'saya' => $m->wajib || (bool) ($pilihan[$m->id] ?? true),
                'nyala' => $nyala($m),
            ];
        }

        return $hasil;
    }
}
