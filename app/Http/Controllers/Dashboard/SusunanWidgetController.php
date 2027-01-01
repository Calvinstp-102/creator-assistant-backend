<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Umum\Controller;
use App\Http\Controllers\Umum\Helper\KunciInduk;
use App\Isolasi\PenggunaAktif;
use App\Models\Dashboard\SusunanWidget;
use App\Models\Kanal\RingkasanPeriode;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SusunanWidgetController extends Controller
{
    private const BUATAN = 'buatan';

    /** Jenis bawaan; pasangan frontend/src/modules/dashboard/susunan.ts. */
    private const BAWAAN = ['pv', 'wt', 'sd', 'ts', 'cpv', 'cwt', 'video', 'hari', 'target', 'tanya', 'pita', 'subhari'];

    private const LEBAR = [3, 4, 6, 8, 9, 12];

    private const ANGKA = ['views', 'menit_ditonton', 'sub_masuk', 'sub_keluar'];

    private const BENTUK = ['angka', 'batang', 'tabel'];

    private const MAKS_WIDGET = 24;

    private const MAKS_JUDUL = 60;

    public function tampil(): JsonResponse
    {
        return $this->sukses(['isi' => SusunanWidget::first()?->isi]);
    }

    public function simpan(Request $request, PenggunaAktif $pengguna): JsonResponse
    {
        $isi = $this->isian($request);

        // upsert: dua simpan bersamaan tidak bertabrakan di kunci unik. upsert tidak menjalankan cast.
        DB::transaction(function () use ($isi, $pengguna): void {
            KunciInduk::wajibAkun($pengguna->id());
            SusunanWidget::upsert(
                [['user_id' => $pengguna->id(), 'isi' => json_encode($isi, JSON_THROW_ON_ERROR)]],
                ['user_id'],
                ['isi'],
            );
        });

        return $this->tampil();
    }

    public function hapus(): JsonResponse
    {
        SusunanWidget::query()->delete();

        return $this->sukses(['isi' => null]);
    }

    /**
     * Kunci di luar daftar ditolak, bukan dibuang.
     *
     * @return list<array<string, int|string>>
     */
    private function isian(Request $request): array
    {
        if (array_diff(array_keys($request->all()), ['isi']) !== []) {
            throw ValidationException::withMessages(['isi' => 'Hanya isian isi yang diterima.']);
        }

        // Jumlah diperiksa lebih dulu supaya larik raksasa tidak sampai ke aturan per widget.
        $request->validate(
            ['isi' => ['present', 'array', 'list', 'max:'.self::MAKS_WIDGET]],
            [
                'isi.max' => 'Paling banyak '.self::MAKS_WIDGET.' widget.',
                'isi.*' => 'Susunan widget harus berupa daftar.',
            ],
        );

        $request->validate([
            'isi' => [function (string $atribut, mixed $nilai, Closure $gagal): void {
                $bawaan = array_filter(
                    array_column((array) $nilai, 'jenis'),
                    fn (mixed $j): bool => is_string($j) && $j !== self::BUATAN,
                );

                if (count($bawaan) !== count(array_unique($bawaan))) {
                    $gagal('Widget bawaan tidak boleh ganda.');
                }
            }],
            'isi.*' => ['bail', 'required', 'array', function (string $atribut, mixed $nilai, Closure $gagal): void {
                $kunci = ['jenis', 'lebar'];

                if (($nilai['jenis'] ?? null) === self::BUATAN) {
                    array_push($kunci, 'judul', 'angka', 'bentuk', 'rentang');
                }

                if (array_diff(array_keys((array) $nilai), $kunci) !== []) {
                    $gagal('Widget memuat isian yang tidak dikenal.');
                }
            }],
            'isi.*.jenis' => ['bail', 'required', 'string', Rule::in([...self::BAWAAN, self::BUATAN])],
            'isi.*.lebar' => ['bail', 'required', 'integer', Rule::in(self::LEBAR)],
            // Teks biasa satu baris: tanpa karakter kontrol dan pemisah baris.
            'isi.*.judul' => [
                'bail', 'required_if:isi.*.jenis,'.self::BUATAN, 'string', 'max:'.self::MAKS_JUDUL,
                'not_regex:/[\p{Cc}\p{Zl}\p{Zp}]/u',
            ],
            'isi.*.angka' => ['bail', 'required_if:isi.*.jenis,'.self::BUATAN, 'string', Rule::in(self::ANGKA)],
            'isi.*.bentuk' => ['bail', 'required_if:isi.*.jenis,'.self::BUATAN, 'string', Rule::in(self::BENTUK)],
            'isi.*.rentang' => [
                'bail', 'required_if:isi.*.jenis,'.self::BUATAN, 'integer', Rule::in(RingkasanPeriode::PERIODE),
            ],
        ], [
            'isi.*.jenis.*' => 'Jenis widget tidak dikenal.',
            'isi.*.lebar.*' => 'Lebar widget harus 3, 4, 6, 8, 9, atau 12 kolom.',
            'isi.*.judul.*' => 'Judul wajib diisi, teks biasa paling banyak '.self::MAKS_JUDUL.' karakter.',
            'isi.*.angka.*' => 'Angka widget tidak dikenal.',
            'isi.*.bentuk.*' => 'Bentuk widget tidak dikenal.',
            'isi.*.rentang.*' => 'Rentang harus 7, 28, atau 90 hari.',
            'isi.*.required' => 'Widget tidak boleh kosong.',
            'isi.*.array' => 'Widget tidak valid.',
        ]);

        /** @var list<array<string, mixed>> $widget */
        $widget = $request->input('isi');

        return array_map(function (array $w): array {
            $hasil = ['jenis' => (string) $w['jenis'], 'lebar' => (int) $w['lebar']];

            return $w['jenis'] !== self::BUATAN ? $hasil : $hasil + [
                'judul' => (string) $w['judul'],
                'angka' => (string) $w['angka'],
                'bentuk' => (string) $w['bentuk'],
                'rentang' => (int) $w['rentang'],
            ];
        }, $widget);
    }
}
