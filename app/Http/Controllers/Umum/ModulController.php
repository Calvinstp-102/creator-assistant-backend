<?php

namespace App\Http\Controllers\Umum;

use App\Http\Controllers\Umum\Helper\KunciInduk;
use App\Http\Controllers\Umum\Helper\Modul;
use App\Isolasi\PenggunaAktif;
use App\Models\Akun\User;
use App\Models\Umum\Menu;
use App\Models\Umum\Modul as BarisModul;
use App\Models\Umum\ModulPengguna;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ModulController extends Controller
{
    public function tampil(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $keadaan = Modul::keadaan();

        return $this->sukses([
            'pengelola' => $user->pengelola === true,
            'modul' => array_values(array_map(fn (array $k): array => [
                'id' => $k['modul']->uuid,
                'kode' => $k['modul']->kode,
                'nama' => $k['modul']->nama,
                'wajib' => $k['modul']->wajib,
                'butuh' => $k['butuh'],
                'aktif_semua' => $k['modul']->aktif,
                'aktif_saya' => $k['saya'],
                'nyala' => $k['nyala'],
            ], $keadaan)),
            'menu' => $this->menu($keadaan),
        ]);
    }

    public function atur(Request $request, PenggunaAktif $pengguna, string $id): JsonResponse
    {
        $request->validate(
            ['aktif' => ['required', 'boolean']],
            ['aktif.*' => 'Isian aktif harus true atau false.'],
        );
        $aktif = $request->boolean('aktif');

        DB::transaction(function () use ($pengguna, $id, $aktif): void {
            // Akun dulu, baru modul: urutan sama dengan hapus akun.
            KunciInduk::wajibAkun($pengguna->id());
            $modul = BarisModul::where('uuid', $id)->sharedLock()->firstOrFail();

            if ($modul->wajib) {
                throw ValidationException::withMessages(['aktif' => 'Modul ini wajib menyala.']);
            }

            // upsert: dua simpan bersamaan tidak bertabrakan di kunci unik.
            ModulPengguna::upsert(
                [['user_id' => $pengguna->id(), 'modul_id' => $modul->id, 'aktif' => $aktif]],
                ['user_id', 'modul_id'],
                ['aktif'],
            );
        });

        Modul::lupakan();

        return $this->tampil($request);
    }

    /**
     * Menu aktif yang modulnya nyala; kepala kelompok tanpa sub menu yang tampil dibuang.
     *
     * @param  array<string, array{modul: BarisModul, butuh: string|null, saya: bool, nyala: bool}>  $keadaan
     * @return list<array<string, mixed>>
     */
    private function menu(array $keadaan): array
    {
        $kode = [];

        foreach ($keadaan as $nama => $k) {
            if ($k['nyala']) {
                $kode[$k['modul']->id] = $nama;
            }
        }

        $semua = Menu::where('aktif', true)->orderBy('urut')->orderBy('id')->get();
        $baris = fn (Menu $m): array => [
            'id' => $m->uuid,
            'nama' => $m->nama,
            'alamat' => $m->alamat,
            'ikon' => $m->ikon,
            'modul' => $m->modul_id === null ? null : $kode[$m->modul_id],
        ];
        $tampil = fn (Menu $m): bool => $m->modul_id === null || isset($kode[$m->modul_id]);

        return array_values($semua->whereNull('induk_id')->filter($tampil)
            ->map(fn (Menu $induk): array => $baris($induk) + [
                'anak' => array_values($semua->where('induk_id', $induk->id)->filter($tampil)->map($baris)->all()),
            ])
            ->filter(fn (array $m): bool => $m['alamat'] !== null || $m['anak'] !== [])
            ->all());
    }
}
