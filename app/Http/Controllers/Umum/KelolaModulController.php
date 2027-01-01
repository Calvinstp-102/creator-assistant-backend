<?php

namespace App\Http\Controllers\Umum;

use App\Http\Controllers\Umum\Helper\LayananHapus;
use App\Models\Umum\Modul;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class KelolaModulController extends KelolaController
{
    private const PESAN = [
        'kode.*' => 'Kode diawali huruf kecil, hanya huruf kecil, angka, dan garis bawah, paling banyak 40.',
        'nama.*' => 'Nama wajib diisi, teks biasa paling banyak 60 karakter.',
        'aktif.*' => 'Isian aktif harus true atau false.',
        'urut.*' => 'Urutan harus bilangan 0 sampai 32767.',
    ];

    public function tampil(int $status = 200): JsonResponse
    {
        $modul = Modul::orderBy('urut')->orderBy('id')->get();
        $kode = $modul->pluck('kode', 'id');

        return $this->sukses(['modul' => $modul->map(fn (Modul $m): array => [
            'id' => $m->uuid,
            'kode' => $m->kode,
            'nama' => $m->nama,
            'aktif' => $m->aktif,
            'wajib' => $m->wajib,
            'butuh' => $m->butuh_id === null ? null : $kode->get($m->butuh_id),
            'bawaan' => $m->bawaan,
            'urut' => $m->urut,
        ])->all()], $status);
    }

    public function tambah(Request $request): JsonResponse
    {
        $request->validate([
            'kode' => ['bail', 'required', 'string', 'max:40', 'regex:/^[a-z][a-z0-9_]*\z/'],
            'nama' => ['bail', 'required', 'string', 'max:60', self::SATU_BARIS],
        ], self::PESAN);
        $kode = $request->string('kode')->toString();
        $nama = $request->string('nama')->toString();

        $this->terkunci(function () use ($kode, $nama): void {
            if (Modul::where('kode', $kode)->exists()) {
                throw ValidationException::withMessages(['kode' => 'Kode modul sudah dipakai.']);
            }

            Modul::create([
                'kode' => $kode,
                'nama' => $nama,
                'urut' => min((int) Modul::max('urut') + 1, self::MAKS_URUT),
            ]);
        });

        return $this->tampil(201);
    }

    public function ubah(Request $request, string $id): JsonResponse
    {
        $isi = $request->validate([
            'nama' => ['bail', 'sometimes', 'required', 'string', 'max:60', self::SATU_BARIS],
            'aktif' => ['sometimes', 'required', 'boolean'],
            'urut' => ['bail', 'sometimes', 'required', 'integer', 'between:0,'.self::MAKS_URUT],
        ], self::PESAN);

        $this->terkunci(function () use ($request, $isi, $id): void {
            $modul = Modul::where('uuid', $id)->lockForUpdate()->firstOrFail();

            if (array_key_exists('aktif', $isi)) {
                $isi['aktif'] = $request->boolean('aktif');

                if ($modul->wajib && ! $isi['aktif']) {
                    throw ValidationException::withMessages(['aktif' => 'Modul ini wajib menyala.']);
                }
            }

            $modul->update($isi);
        });

        return $this->tampil();
    }

    public function hapus(LayananHapus $layanan, string $id): JsonResponse
    {
        $this->terkunci(function () use ($layanan, $id): void {
            $modul = Modul::where('uuid', $id)->firstOrFail();

            if ($modul->bawaan) {
                throw ValidationException::withMessages(['id' => 'Modul bawaan tidak bisa dihapus.']);
            }

            $layanan->modul($modul->id);
        });

        return $this->tampil();
    }
}
