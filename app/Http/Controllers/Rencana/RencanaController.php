<?php

namespace App\Http\Controllers\Rencana;

use App\Http\Controllers\Rencana\Helper\GalatRencana;
use App\Http\Controllers\Rencana\Helper\LayananRencana;
use App\Http\Controllers\Umum\Controller;
use App\Http\Controllers\Umum\Helper\KunciInduk;
use App\Isolasi\PenggunaAktif;
use App\Models\Akun\User;
use App\Models\Episode\Ide;
use App\Models\Rencana\KalenderItem;
use App\Models\Rencana\RencanaMingguan;
use Carbon\CarbonImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RencanaController extends Controller
{
    /** Satu panggilan model dibatasi ai.batas_waktu. */
    private const DETIK_BUAT = 120;

    public function __construct(private readonly LayananRencana $layanan) {}

    public function tampil(Request $request): JsonResponse
    {
        return $this->keadaan($this->minggu($request), 200);
    }

    public function buat(Request $request): JsonResponse
    {
        $minggu = $this->minggu($request);
        set_time_limit(self::DETIK_BUAT);

        // try-catch: tiap penolakan punya kode sendiri di kontrak.
        try {
            $this->layanan->buat($minggu);
        } catch (GalatRencana $e) {
            $this->galat($e);
        }

        return $this->keadaan($minggu, 201);
    }

    public function setujui(string $id, Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $hariIni = CarbonImmutable::now($user->zona_waktu)->toDateString();

        // Dikunci: dua persetujuan bersamaan tidak membuat episode ganda.
        $items = DB::transaction(function () use ($id, $request, $hariIni): array {
            KunciInduk::wajibAkun(app(PenggunaAktif::class)->id());
            $rencana = RencanaMingguan::where('uuid', $id)->lockForUpdate()->firstOrFail();
            Gate::authorize('update', $rencana);

            if ($rencana->status === RencanaMingguan::DISETUJUI) {
                $this->galat(new GalatRencana('sudah_disetujui'));
            }

            $usulan = $this->isian($request, $rencana->minggu, $hariIni);
            $ide = $this->kunciIde($usulan);
            $items = [];
            $disimpan = [];

            foreach ($usulan as $u) {
                $items[] = KalenderItem::create([
                    'judul' => $u['judul'],
                    'jadwal_pada' => $u['tanggal'],
                    'status' => KalenderItem::DIJADWALKAN,
                ])->refresh()->ringkas();

                // uuid dari permintaan menjadi primary key untuk disimpan.
                if ($u['ide_id'] !== null) {
                    $dipakai = $ide[$u['ide_id']];
                    $dipakai->update(['status' => Ide::DIPAKAI, 'disentuh_pada' => now()]);
                    $u['ide_id'] = (int) $dipakai->getKey();
                }

                $disimpan[] = $u + [
                    'asal' => $u['ide_id'] === null ? 'baru' : 'ide',
                    'alasan' => $this->alasanLama($rencana, $u),
                ];
            }

            // Yang disimpan adalah yang disetujui, bukan usul awalnya.
            $rencana->update(['status' => RencanaMingguan::DISETUJUI, 'usulan' => $disimpan]);

            return $items;
        });

        return $this->sukses(['items' => $items]);
    }

    private function keadaan(CarbonImmutable $minggu, int $status): JsonResponse
    {
        $data = $this->layanan->keadaan($minggu);

        return $this->sukses($data, $status, $data['rencana'] === null ? 'kosong' : 'cukup');
    }

    private function minggu(Request $request): CarbonImmutable
    {
        /** @var User $user */
        $user = $request->user();

        return LayananRencana::mingguDepan($user->zona_waktu);
    }

    /**
     * @return list<array{tanggal: string, judul: string, ide_id: string|null}>
     */
    private function isian(Request $request, string $minggu, string $hariIni): array
    {
        $awal = max($minggu, $hariIni);
        $akhir = CarbonImmutable::parse($minggu)->addDays(6)->toDateString();

        $isian = $request->validate([
            'usulan' => ['required', 'array', 'list', 'min:1', 'max:7'],
            'usulan.*' => ['array'],
            'usulan.*.tanggal' => ['required', 'date_format:Y-m-d', "after_or_equal:{$awal}", "before_or_equal:{$akhir}"],
            'usulan.*.judul' => ['required', 'string', 'max:200'],
            'usulan.*.ide_id' => ['nullable', 'string', 'uuid', 'distinct:ignore_case'],
        ], [
            'usulan.*.tanggal.*' => 'Tanggal harus di dalam minggu rencana dan tidak lampau.',
            'usulan.*.judul.*' => 'Judul wajib diisi, paling panjang 200 huruf.',
            'usulan.*.ide_id.*' => 'Ide tidak valid atau dipakai dua kali.',
            'usulan.*' => 'Usulan harus berisi 1 sampai 7 butir.',
        ]);

        return array_values(array_map(fn (array $u) => [
            'tanggal' => (string) $u['tanggal'],
            'judul' => (string) $u['judul'],
            'ide_id' => isset($u['ide_id']) ? Str::lower((string) $u['ide_id']) : null,
        ], $isian['usulan']));
    }

    /**
     * Ide orang lain ditolak sama seperti ide yang tidak ada.
     *
     * @param  list<array{tanggal: string, judul: string, ide_id: string|null}>  $usulan
     * @return array<string, Ide> menurut uuid
     */
    private function kunciIde(array $usulan): array
    {
        $id = array_values(array_filter(array_column($usulan, 'ide_id'), fn (?string $i) => $i !== null));
        // Diurutkan supaya urutan kuncinya tetap.
        $ide = Ide::whereIn('uuid', $id)->where('status', Ide::AKTIF)->orderBy('id')->lockForUpdate()->get();

        if ($ide->count() !== count($id)) {
            throw ValidationException::withMessages(['usulan' => 'Ada ide yang tidak ditemukan atau sudah tidak aktif.']);
        }

        return $ide->keyBy('uuid')->all();
    }

    /** @param  array{tanggal: string, judul: string, ide_id: int|null}  $butir */
    private function alasanLama(RencanaMingguan $rencana, array $butir): ?string
    {
        foreach ($rencana->usulan as $lama) {
            if ($lama['ide_id'] === $butir['ide_id'] && ($butir['ide_id'] !== null || $lama['judul'] === $butir['judul'])) {
                return $lama['alasan'];
            }
        }

        return null;
    }

    private function galat(GalatRencana $e): never
    {
        throw new HttpResponseException(new JsonResponse(['kode' => $e->kode, 'pesan' => $e->pesan], $e->status));
    }
}
