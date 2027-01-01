<?php

namespace App\Http\Controllers\Umum;

use Closure;
use Illuminate\Support\Facades\DB;

/** Dasar pengelolaan modul dan menu (milik semua akun, khusus pengelola). */
abstract class KelolaController extends Controller
{
    protected const MAKS_URUT = 32767;

    /** Teks biasa satu baris: tanpa karakter kontrol dan pemisah baris. */
    protected const SATU_BARIS = 'not_regex:/[\p{Cc}\p{Zl}\p{Zp}]/u';

    /**
     * Satu penulis struktur modul dan menu pada satu waktu: aturan dua tingkat dan keunikan diperiksa di kode.
     *
     * @param  Closure(): void  $kerja
     */
    protected function terkunci(Closure $kerja): void
    {
        DB::transaction(function () use ($kerja): void {
            DB::statement("select pg_advisory_xact_lock(hashtext('kelola_modul_menu'))");
            $kerja();
        });
    }
}
