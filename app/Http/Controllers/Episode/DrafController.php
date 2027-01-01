<?php

namespace App\Http\Controllers\Episode;

use App\Ai\BukuBiaya;
use App\Ai\PenyediaAi;
use App\Http\Controllers\Episode\Helper\GalatDraf;
use App\Http\Controllers\Episode\Helper\LayananDraf;
use App\Http\Controllers\Episode\Helper\PemeriksaDraf;
use App\Http\Controllers\Umum\Controller;
use App\Models\Akun\User;
use App\Models\Episode\DrafEpisode;
use App\Models\Rencana\KalenderItem;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class DrafController extends Controller
{
    /** Di atas ai.draf.batas_waktu. */
    private const DETIK_BUAT = 180;

    private const MAKS_BYTE_TRANSKRIP = 90000;

    private const MIN_CATATAN = 30;

    public function __construct(private readonly LayananDraf $layanan) {}

    public function tampil(string $id, Request $request, PenyediaAi $ai, BukuBiaya $buku): JsonResponse
    {
        return $this->keadaan($this->item($id, 'view'), $request, $ai, $buku, 200);
    }

    public function buat(string $id, string $jenis, Request $request, PenyediaAi $ai, BukuBiaya $buku): JsonResponse
    {
        $item = $this->item($id, 'update');
        set_time_limit(self::DETIK_BUAT);

        // try-catch: tiap penolakan punya kode sendiri di kontrak.
        try {
            $this->layanan->buat($item, $jenis, $jenis === DrafEpisode::KERANGKA ? $this->bahanKerangka($request) : $this->bahanPaket($request));
        } catch (GalatDraf $e) {
            throw new HttpResponseException(new JsonResponse(['kode' => $e->kode, 'pesan' => $e->pesan], $e->status));
        }

        return $this->keadaan($item, $request, $ai, $buku, 201);
    }

    public function simpan(string $id, string $jenis, Request $request, PemeriksaDraf $pemeriksa, PenyediaAi $ai, BukuBiaya $buku): JsonResponse
    {
        $item = $this->item($id, 'update');
        $isi = $pemeriksa->ubahan($jenis, $request->input('isi'), $salah);

        if ($isi === null) {
            throw ValidationException::withMessages(['isi' => $salah]);
        }

        $this->layanan->ubah($item->id, $jenis, $isi);

        return $this->keadaan($item, $request, $ai, $buku, 200);
    }

    private function item(string $id, string $izin): KalenderItem
    {
        $item = KalenderItem::where('uuid', $id)->firstOrFail();
        Gate::authorize($izin, $item);

        return $item;
    }

    private function keadaan(KalenderItem $item, Request $request, PenyediaAi $ai, BukuBiaya $buku, int $status): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $kuota = $buku->kuota($user->id);
        $kerangka = $this->layanan->ringkas($item->id, DrafEpisode::KERANGKA);
        $paket = $this->layanan->ringkas($item->id, DrafEpisode::PAKET);

        return $this->sukses([
            'kerangka' => $kerangka,
            'paket' => $paket,
            'batas' => config('ai.draf.batas'),
            'tersedia' => $ai->siap() && $buku->adaKuota($kuota),
            'kuota' => $kuota,
        ], $status, $kerangka === null && $paket === null ? 'kosong' : 'cukup');
    }

    /** @return array{ada_tamu: bool, topik: string, tamu: string|null} */
    private function bahanKerangka(Request $request): array
    {
        $isian = $request->validate([
            'ada_tamu' => ['required', 'boolean'],
            'topik' => ['bail', 'required', 'string', 'min:10', 'max:1000', $this->tanpaNul()],
            'tamu' => ['bail', 'nullable', 'string', 'max:300', $this->tanpaNul()],
        ], [
            'ada_tamu.*' => 'Pilih ada tamu atau tanpa tamu.',
            'topik.*' => 'Topik wajib diisi, 10 sampai 1000 huruf.',
            'tamu.*' => 'Keterangan tamu paling panjang 300 huruf.',
        ]);
        $adaTamu = (bool) $isian['ada_tamu'];

        return [
            'ada_tamu' => $adaTamu,
            'topik' => (string) $isian['topik'],
            'tamu' => $adaTamu && isset($isian['tamu']) ? (string) $isian['tamu'] : null,
        ];
    }

    /**
     * @return array{catatan: string|null, transkrip: string|null}
     *
     * @throws GalatDraf
     */
    private function bahanPaket(Request $request): array
    {
        $isian = $request->validate([
            'catatan' => ['bail', 'nullable', 'string', 'max:4000', $this->tanpaNul()],
            'transkrip' => ['bail', 'nullable', 'string', function (string $atribut, mixed $nilai, Closure $gagal): void {
                if (is_string($nilai) && strlen($nilai) > self::MAKS_BYTE_TRANSKRIP) {
                    $gagal('Transkrip terlalu panjang (paling banyak 90.000 byte).');
                }
            }],
        ], [
            'catatan.*' => 'Catatan paling panjang 4000 huruf.',
            'transkrip.string' => 'Transkrip harus berupa teks.',
        ]);
        $catatan = isset($isian['catatan']) ? (string) $isian['catatan'] : null;
        $transkrip = isset($isian['transkrip']) ? (string) $isian['transkrip'] : null;

        if ($transkrip === null && mb_strlen((string) $catatan) < self::MIN_CATATAN) {
            throw new GalatDraf('bahan_kurang');
        }

        return ['catatan' => $catatan, 'transkrip' => $transkrip];
    }

    /** NUL tidak bisa disimpan di jsonb. */
    private function tanpaNul(): Closure
    {
        return function (string $atribut, mixed $nilai, Closure $gagal): void {
            if (is_string($nilai) && str_contains($nilai, "\0")) {
                $gagal('Teks memuat karakter yang tidak didukung.');
            }
        };
    }
}
