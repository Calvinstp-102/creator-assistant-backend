<?php

namespace App\Http\Controllers\Akun;

use App\Http\Controllers\Umum\Controller;
use App\Http\Controllers\Umum\Helper\KunciInduk;
use App\Isolasi\PenggunaAktif;
use App\Models\Akun\Pengaturan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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
            // present: null (target mati) harus dikirim terang-terangan.
            'target_jumlah' => ['present', 'nullable', 'integer', 'min:1', 'max:31'],
            'target_periode' => ['required', 'string', 'in:minggu,bulan'],
            'ingatkan_momen' => ['required', 'boolean'],
        ], [
            'target_jumlah.*' => 'Target harus 1 sampai 31, atau kosong.',
            'target_periode.*' => 'Periode target harus minggu atau bulan.',
            'ingatkan_momen.*' => 'Sakelar pengingat momen wajib diisi.',
            'hari_tanpa_upload.*' => 'Ambang hari harus 1 sampai 365.',
            'email_laporan.*' => 'Sakelar email laporan wajib diisi.',
            'email_pengingat.*' => 'Sakelar email pengingat wajib diisi.',
            'email_kanal_terputus.*' => 'Sakelar email kanal terputus wajib diisi.',
        ]);

        // upsert: dua simpan bersamaan tidak bertabrakan di kunci unik.
        DB::transaction(function () use ($isian, $pengguna): void {
            KunciInduk::wajibAkun($pengguna->id());
            Pengaturan::upsert(
                [[
                    'user_id' => $pengguna->id(),
                    'hari_tanpa_upload' => (int) $isian['hari_tanpa_upload'],
                    'email_laporan' => (bool) $isian['email_laporan'],
                    'email_pengingat' => (bool) $isian['email_pengingat'],
                    'email_kanal_terputus' => (bool) $isian['email_kanal_terputus'],
                    'target_jumlah' => $isian['target_jumlah'] === null ? null : (int) $isian['target_jumlah'],
                    'target_periode' => $isian['target_periode'],
                    'ingatkan_momen' => (bool) $isian['ingatkan_momen'],
                ]],
                ['user_id'],
                array_keys(Pengaturan::BAWAAN),
            );
        });

        return $this->sukses($this->isi(Pengaturan::aktif()));
    }

    /**
     * @return array<string, int|bool|string|null>
     */
    private function isi(Pengaturan $p): array
    {
        return [
            'hari_tanpa_upload' => $p->hari_tanpa_upload,
            'email_laporan' => $p->email_laporan,
            'email_pengingat' => $p->email_pengingat,
            'email_kanal_terputus' => $p->email_kanal_terputus,
            'target_jumlah' => $p->target_jumlah,
            'target_periode' => $p->target_periode,
            'ingatkan_momen' => $p->ingatkan_momen,
        ];
    }
}
