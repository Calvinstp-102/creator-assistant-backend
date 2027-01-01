<?php

namespace App\Http\Controllers\Episode;

use App\Http\Controllers\Umum\Controller;
use App\Http\Controllers\Umum\Helper\KunciInduk;
use App\Isolasi\PenggunaAktif;
use App\Models\Episode\Ide;
use App\Models\Laporan\Notifikasi;
use App\Models\Rencana\KalenderItem;
use App\Models\Rencana\RencanaMingguan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class IdeController extends Controller
{
    private const PER_HALAMAN = 25;

    public function daftar(Request $request): JsonResponse
    {
        $isian = $request->validate(
            [
                'halaman' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
                'status' => ['sometimes', 'required', 'string', Rule::in(['aktif', 'arsip'])],
            ],
            ['halaman.*' => 'Halaman tidak valid.', 'status.*' => 'Status tidak dikenal.'],
        );
        $halaman = (int) ($isian['halaman'] ?? 1);
        $saring = $isian['status'] ?? null;

        // Saringan arsip mencakup semua yang tidak aktif, termasuk yang sudah dipakai.
        $semua = Ide::count();
        $aktif = Ide::where('status', Ide::AKTIF)->count();
        $jumlah = ['aktif' => $aktif, 'arsip' => $semua - $aktif];
        $total = $saring === null ? $semua : $jumlah[$saring];

        $items = Ide::when($saring !== null, fn ($k) => $k->where('status', $saring === 'aktif' ? '=' : '!=', Ide::AKTIF))
            ->orderByRaw('case when status = ? then 0 else 1 end', [Ide::AKTIF])
            ->orderByDesc('disentuh_pada')->orderByDesc('id')
            ->forPage($halaman, self::PER_HALAMAN)->get()
            ->map(fn (Ide $i) => $i->ringkas());

        return $this->sukses([
            'items' => $items,
            'halaman' => $halaman,
            'total_halaman' => (int) ceil($total / self::PER_HALAMAN),
            'total' => $total,
            'jumlah' => $jumlah,
        ], kecukupan: $semua === 0 ? 'kosong' : 'cukup');
    }

    public function buat(Request $request): JsonResponse
    {
        $isian = $this->isian($request, ['required']);

        $ide = DB::transaction(function () use ($isian): Ide {
            KunciInduk::wajibAkun(app(PenggunaAktif::class)->id());

            return Ide::create([
                'judul' => $isian['judul'],
                'catatan' => $isian['catatan'] ?? null,
                'status' => Ide::AKTIF,
                'disentuh_pada' => now(),
            ]);
        });

        return $this->sukses($ide->ringkas(), 201);
    }

    public function ubah(string $id, Request $request): JsonResponse
    {
        $ide = DB::transaction(function () use ($id, $request): Ide {
            $ide = Ide::where('uuid', $id)->lockForUpdate()->firstOrFail();
            Gate::authorize('update', $ide);

            $ide->fill($this->isian($request, ['sometimes', 'required']));
            $ide->disentuh_pada = now();
            $ide->save();

            return $ide;
        });

        return $this->sukses($ide->ringkas());
    }

    public function hapus(string $id): Response
    {
        $ide = Ide::where('uuid', $id)->firstOrFail();
        Gate::authorize('delete', $ide);

        // Ide dulu: menunggu pengingat yang sedang menguncinya, lalu notifikasinya (memuat judul) ikut terhapus.
        // Rencana dikunci sebelum ide: urutan yang sama dengan persetujuan rencana.
        DB::transaction(function () use ($ide): void {
            $this->buangDariUsul($ide->id);
            $ide->delete();
            Notifikasi::where('jenis', Notifikasi::IDE_LAMA)->where('kunci_dedup', 'like', "ide:{$ide->id}:%")->delete();
        });

        return response()->noContent();
    }

    /** Usul yang belum disetujui tidak menyimpan judul ide yang sudah dihapus. */
    private function buangDariUsul(int $ideId): void
    {
        foreach (RencanaMingguan::where('status', RencanaMingguan::USUL)->orderBy('id')->lockForUpdate()->get() as $rencana) {
            $sisa = array_values(array_filter($rencana->usulan, fn (array $u) => $u['ide_id'] !== $ideId));

            if (count($sisa) !== count($rencana->usulan)) {
                $rencana->update(['usulan' => $sisa]);
            }
        }
    }

    public function jadikanEpisode(string $id, Request $request): JsonResponse
    {
        // Dikunci: dua permintaan bersamaan tidak membuat dua episode.
        $item = DB::transaction(function () use ($id, $request): KalenderItem {
            KunciInduk::wajibAkun(app(PenggunaAktif::class)->id());
            $ide = Ide::where('uuid', $id)->lockForUpdate()->firstOrFail();
            Gate::authorize('update', $ide);

            $jadwal = $request->validate(
                ['jadwal_pada' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01']],
                ['jadwal_pada.*' => 'Tanggal jadwal tidak valid.'],
            )['jadwal_pada'] ?? null;

            if ($ide->status === Ide::DIPAKAI) {
                throw ValidationException::withMessages(['ide' => 'Ide ini sudah dijadikan episode.']);
            }

            $item = KalenderItem::create([
                'judul' => $ide->judul,
                'jadwal_pada' => $jadwal,
                'status' => $jadwal === null ? 'ide' : KalenderItem::DIJADWALKAN,
            ]);
            $ide->update(['status' => Ide::DIPAKAI, 'disentuh_pada' => now()]);

            return $item->refresh();
        });

        return $this->sukses($item->ringkas(), 201);
    }

    /**
     * @param  list<string>  $wajibJudul
     * @return array<string, string|null>
     */
    private function isian(Request $request, array $wajibJudul): array
    {
        $aturan = [
            'judul' => [...$wajibJudul, 'string', 'max:200'],
            'catatan' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];

        // Status hanya boleh diubah, bukan ditentukan saat membuat.
        if ($request->isMethod('patch')) {
            $aturan['status'] = ['sometimes', 'required', 'string', Rule::in([Ide::AKTIF, Ide::ARSIP])];
        }

        return $request->validate($aturan, [
            'judul.*' => 'Judul wajib diisi, paling panjang 200 huruf.',
            'catatan.*' => 'Catatan paling panjang 2000 huruf.',
            'status.*' => 'Status tidak dikenal.',
        ]);
    }
}
