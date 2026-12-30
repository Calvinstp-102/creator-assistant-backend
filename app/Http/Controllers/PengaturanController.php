<?php

namespace App\Http\Controllers;

use App\Isolasi\PenggunaAktif;
use App\Models\Pengaturan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PengaturanController extends Controller
{
    public function tampil(): JsonResponse
    {
        return $this->sukses($this->isi(Pengaturan::aktif()));
    }

    public function simpan(Request $request, PenggunaAktif $pengguna): JsonResponse
    {
        $isian = $request->validate([
            'hari_tanpa_upload' => ['required', 'integer', 'min:1', 'max:365'],
            'email_laporan' => ['required', 'boolean'],
            'email_pengingat' => ['required', 'boolean'],
            'email_kanal_terputus' => ['required', 'boolean'],
        ], [
            'hari_tanpa_upload.*' => 'Ambang hari harus 1 sampai 365.',
            'email_laporan.*' => 'Sakelar email laporan wajib diisi.',
            'email_pengingat.*' => 'Sakelar email pengingat wajib diisi.',
            'email_kanal_terputus.*' => 'Sakelar email kanal terputus wajib diisi.',
        ]);

        // upsert: dua simpan bersamaan tidak bertabrakan di kunci unik.
        Pengaturan::upsert(
            [[
                'user_id' => $pengguna->id(),
                'hari_tanpa_upload' => (int) $isian['hari_tanpa_upload'],
                'email_laporan' => (bool) $isian['email_laporan'],
                'email_pengingat' => (bool) $isian['email_pengingat'],
                'email_kanal_terputus' => (bool) $isian['email_kanal_terputus'],
            ]],
            ['user_id'],
            array_keys(Pengaturan::BAWAAN),
        );

        return $this->sukses($this->isi(Pengaturan::aktif()));
    }

    /**
     * @return array<string, int|bool>
     */
    private function isi(Pengaturan $p): array
    {
        return [
            'hari_tanpa_upload' => $p->hari_tanpa_upload,
            'email_laporan' => $p->email_laporan,
            'email_pengingat' => $p->email_pengingat,
            'email_kanal_terputus' => $p->email_kanal_terputus,
        ];
    }
}
