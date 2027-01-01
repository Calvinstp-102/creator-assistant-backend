<?php

namespace App\Http\Controllers\Umum;

use App\Http\Controllers\Umum\Helper\LayananHapus;
use App\Models\Umum\Menu;
use App\Models\Umum\Modul;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class KelolaMenuController extends KelolaController
{
    /** Pasangan BENTUK di frontend/src/global/components/IkonGaris.vue. */
    private const IKON = [
        'hari', 'jadwal', 'ide', 'kanal', 'tanya', 'lonceng', 'sistem', 'terang', 'gelap', 'atur', 'buka', 'kirim',
        'tambah', 'tutup', 'geser', 'naik', 'turun',
    ];

    /** Jalur dalam aplikasi: "//host" dan "/\host" dibaca peramban sebagai alamat luar. */
    private const ALAMAT = 'regex:/^\/(?!\/)[^\\\\\p{Cc}\p{Zl}\p{Zp}]*\z/u';

    private const PESAN = [
        'nama.*' => 'Nama wajib diisi, teks biasa paling banyak 60 karakter.',
        'induk_id.*' => 'Induk menu tidak dikenal.',
        'modul.*' => 'Modul tidak dikenal.',
        'alamat.*' => 'Alamat harus jalur dalam aplikasi, diawali satu garis miring, paling banyak 200 karakter.',
        'ikon.*' => 'Ikon tidak dikenal.',
        'aktif.*' => 'Isian aktif harus true atau false.',
        'urutan.*' => 'Urutan harus memuat semua menu di tingkat itu, masing-masing sekali.',
    ];

    public function tampil(int $status = 200): JsonResponse
    {
        $semua = Menu::orderBy('urut')->orderBy('id')->get();
        $kode = Modul::pluck('kode', 'id');
        $baris = fn (Menu $m): array => [
            'id' => $m->uuid,
            'nama' => $m->nama,
            'alamat' => $m->alamat,
            'ikon' => $m->ikon,
            'modul' => $m->modul_id === null ? null : $kode->get($m->modul_id),
            'aktif' => $m->aktif,
            'urut' => $m->urut,
        ];

        return $this->sukses(['menu' => array_values($semua->whereNull('induk_id')->map(
            fn (Menu $induk): array => $baris($induk) + [
                'anak' => array_values($semua->where('induk_id', $induk->id)->map($baris)->all()),
            ],
        )->all())], $status);
    }

    public function tambah(Request $request): JsonResponse
    {
        $isi = $this->isian($request, ['bail', 'required']);

        $this->terkunci(function () use ($isi): void {
            $this->simpan(new Menu, $isi);
        });

        return $this->tampil(201);
    }

    public function ubah(Request $request, string $id): JsonResponse
    {
        $isi = $this->isian($request, ['bail', 'sometimes', 'required']);

        $this->terkunci(function () use ($isi, $id): void {
            $this->simpan(Menu::where('uuid', $id)->lockForUpdate()->firstOrFail(), $isi);
        });

        return $this->tampil();
    }

    public function urutkan(Request $request): JsonResponse
    {
        $request->validate([
            'induk_id' => ['bail', 'present', 'nullable', 'string', 'uuid'],
            'urutan' => ['bail', 'required', 'array', 'list', 'max:100'],
            'urutan.*' => ['bail', 'required', 'string', 'uuid', 'distinct:ignore_case'],
        ], self::PESAN);
        $indukUuid = $request->input('induk_id');
        /** @var list<string> $urutan */
        $urutan = array_map(strtolower(...), $request->input('urutan'));

        $this->terkunci(function () use ($indukUuid, $urutan): void {
            $indukId = $indukUuid === null ? null : $this->induk((string) $indukUuid)->id;
            $menu = Menu::where('induk_id', $indukId)->lockForUpdate()->get()->keyBy('uuid');

            if ($menu->count() !== count($urutan) || array_diff($urutan, $menu->keys()->all()) !== []) {
                throw ValidationException::withMessages(['urutan' => self::PESAN['urutan.*']]);
            }

            foreach ($urutan as $i => $uuid) {
                $menu[$uuid]->update(['urut' => $i + 1]);
            }
        });

        return $this->tampil();
    }

    public function hapus(LayananHapus $layanan, string $id): JsonResponse
    {
        $this->terkunci(function () use ($layanan, $id): void {
            $layanan->menu(Menu::where('uuid', $id)->firstOrFail()->id);
        });

        return $this->tampil();
    }

    /**
     * @param  list<string>  $wajibNama
     * @return array<string, mixed> hanya isian yang dikirim
     */
    private function isian(Request $request, array $wajibNama): array
    {
        $isi = $request->validate([
            'nama' => [...$wajibNama, 'string', 'max:60', self::SATU_BARIS],
            'induk_id' => ['bail', 'sometimes', 'nullable', 'string', 'uuid'],
            'modul' => ['bail', 'sometimes', 'nullable', 'string', 'max:40'],
            'alamat' => ['bail', 'sometimes', 'nullable', 'string', 'max:200', self::ALAMAT],
            'ikon' => ['bail', 'sometimes', 'nullable', 'string', Rule::in(self::IKON)],
            'aktif' => ['sometimes', 'required', 'boolean'],
        ], self::PESAN);

        if (array_key_exists('aktif', $isi)) {
            $isi['aktif'] = $request->boolean('aktif');
        }

        return $isi;
    }

    /**
     * Aturan dua tingkat diperiksa atas hasil akhir. Dipanggil di dalam terkunci().
     *
     * @param  array<string, mixed>  $isi
     */
    private function simpan(Menu $menu, array $isi): void
    {
        $indukLama = $menu->induk_id;

        if (array_key_exists('induk_id', $isi)) {
            $menu->induk_id = $isi['induk_id'] === null ? null : $this->induk((string) $isi['induk_id'])->id;
        }

        if (array_key_exists('modul', $isi)) {
            $menu->modul_id = $isi['modul'] === null ? null : (Modul::where('kode', $isi['modul'])->value('id')
                ?? throw ValidationException::withMessages(['modul' => self::PESAN['modul.*']]));
        }

        $menu->fill(array_intersect_key($isi, array_flip(['nama', 'alamat', 'ikon', 'aktif'])));

        if (($menu->modul_id === null) !== ($menu->alamat === null)) {
            throw ValidationException::withMessages(['alamat' => 'Modul dan alamat diisi keduanya, atau dikosongkan keduanya.']);
        }

        if ($menu->induk_id !== null && $menu->alamat === null) {
            throw ValidationException::withMessages(['alamat' => 'Sub menu harus punya modul dan alamat.']);
        }

        if ($menu->exists && ($menu->induk_id !== null || $menu->alamat !== null)
            && Menu::where('induk_id', $menu->id)->exists()) {
            throw ValidationException::withMessages(['alamat' => 'Menu yang punya sub menu harus tetap kepala kelompok.']);
        }

        if (! $menu->exists || $menu->induk_id !== $indukLama) {
            $menu->urut = min((int) Menu::where('induk_id', $menu->induk_id)->max('urut') + 1, self::MAKS_URUT);
        }

        $menu->save();
    }

    /** Hanya kepala kelompok di tingkat atas yang boleh punya sub menu. */
    private function induk(string $uuid): Menu
    {
        $induk = Menu::where('uuid', $uuid)->first();

        if ($induk === null || $induk->induk_id !== null || $induk->alamat !== null) {
            throw ValidationException::withMessages(['induk_id' => 'Induk harus menu kepala kelompok.']);
        }

        return $induk;
    }
}
