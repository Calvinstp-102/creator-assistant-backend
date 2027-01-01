<?php

namespace App\Http\Controllers\Tanya;

use App\Ai\BatasBiaya;
use App\Ai\BukuBiaya;
use App\Ai\GalatAi;
use App\Ai\KuotaHabis;
use App\Ai\PenyediaAi;
use App\Http\Controllers\Tanya\Helper\LayananChat;
use App\Http\Controllers\Umum\Controller;
use App\Http\Controllers\Umum\Helper\LayananHapus;
use App\Models\Akun\User;
use App\Models\Kanal\Kanal;
use App\Models\Tanya\Percakapan;
use App\Models\Tanya\Pesan;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class PercakapanController extends Controller
{
    private const PER_HALAMAN = 25;

    private const MAKS_PESAN = 100;

    /** Loop alat bisa memanggil model beberapa kali. */
    private const DETIK_KIRIM = 540;

    public function __construct(private readonly BukuBiaya $buku, private readonly PenyediaAi $ai) {}

    public function daftar(Request $request): JsonResponse
    {
        $halaman = (int) ($request->validate(
            ['halaman' => ['sometimes', 'integer', 'min:1', 'max:1000000']],
            ['halaman.*' => 'Halaman tidak valid.'],
        )['halaman'] ?? 1);

        $total = Percakapan::count();
        $items = Percakapan::orderByDesc('diperbarui_pada')->orderByDesc('id')
            ->forPage($halaman, self::PER_HALAMAN)->get()
            ->map(fn (Percakapan $p) => $p->ringkas());

        return $this->sukses([
            'items' => $items,
            'halaman' => $halaman,
            'total_halaman' => (int) ceil($total / self::PER_HALAMAN),
            'total' => $total,
        ], kecukupan: $total === 0 ? 'kosong' : 'cukup');
    }

    public function buat(): JsonResponse
    {
        // Kanal dikunci: tidak bisa diputus di antara baca dan simpan.
        $percakapan = DB::transaction(function (): Percakapan {
            $kanal = Kanal::orderBy('id')->sharedLock()->first() ?? $this->galat(422, 'tanpa_kanal', 'Sambungkan kanal YouTube dulu.');

            return Percakapan::create(['kanal_id' => $kanal->id, 'dibuat_pada' => now(), 'diperbarui_pada' => now()]);
        });

        return $this->sukses($percakapan->ringkas(), 201);
    }

    public function hapus(string $id, LayananHapus $hapus): Response
    {
        $percakapan = Percakapan::where('uuid', $id)->firstOrFail();
        Gate::authorize('delete', $percakapan);
        $hapus->percakapan($percakapan->id);

        return response()->noContent();
    }

    public function pesan(string $id): JsonResponse
    {
        $percakapan = $this->percakapan($id);
        $items = Pesan::where('percakapan_id', $percakapan->id)
            ->orderByDesc('id')->limit(self::MAKS_PESAN)->get()->reverse()->values()
            ->map(fn (Pesan $p) => $p->ringkas());

        return $this->sukses(['items' => $items], kecukupan: $items->isEmpty() ? 'kosong' : 'cukup');
    }

    public function kirim(string $id, Request $request, LayananChat $chat): JsonResponse
    {
        $percakapan = $this->percakapan($id);
        $isi = (string) $request->validate(
            ['isi' => ['required', 'string', 'max:1000']],
            ['isi.*' => 'Pertanyaan wajib diisi, paling panjang 1000 huruf.'],
        )['isi'];

        /** @var User $user */
        $user = $request->user();
        set_time_limit(self::DETIK_KIRIM);

        // try-catch: tiap batas punya kode sendiri di kontrak.
        try {
            $hasil = $chat->kirim($percakapan, $isi, $user->zona_waktu);
        } catch (KuotaHabis) {
            $this->galat(429, 'kuota_habis', 'Kuota pesan Anda sudah habis. Coba lagi sesudah kuota diperbarui.');
        } catch (BatasBiaya) {
            $this->galat(503, 'batas_biaya', 'Batas biaya bulan ini tercapai. Chat tersedia lagi bulan depan.');
        } catch (GalatAi $e) {
            report($e);
            $this->galat(503, 'ai_tidak_tersedia', 'Asisten sedang tidak tersedia. Pertanyaan tidak disimpan; coba lagi nanti.');
        }

        return $this->sukses([
            'pertanyaan' => $hasil['pertanyaan']->ringkas(),
            'jawaban' => $hasil['jawaban']->ringkas(),
            'kuota' => $this->sisaKuota($user->id),
        ], 201);
    }

    public function kuota(Request $request): JsonResponse
    {
        return $this->sukses($this->sisaKuota((int) $request->user()?->getAuthIdentifier()));
    }

    /** @return array<string, mixed> */
    private function sisaKuota(int $userId): array
    {
        $kuota = $this->buku->kuota($userId);

        return $kuota + ['tersedia' => $this->ai->siap() && $this->buku->adaKuota($kuota)];
    }

    private function percakapan(string $id): Percakapan
    {
        $percakapan = Percakapan::where('uuid', $id)->firstOrFail();
        Gate::authorize('view', $percakapan);

        return $percakapan;
    }

    private function galat(int $status, string $kode, string $pesan): never
    {
        throw new HttpResponseException(new JsonResponse(['kode' => $kode, 'pesan' => $pesan], $status));
    }
}
