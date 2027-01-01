<?php

namespace App\Http\Controllers\Rencana;

use App\Http\Controllers\Episode\Helper\LayananPersiapan;
use App\Http\Controllers\Rencana\Helper\LayananMomen;
use App\Http\Controllers\Rencana\Helper\LayananTarget;
use App\Http\Controllers\Umum\Controller;
use App\Http\Controllers\Umum\Helper\KunciInduk;
use App\Http\Controllers\Umum\Helper\LayananHapus;
use App\Http\Controllers\Umum\Helper\Modul;
use App\Isolasi\PenggunaAktif;
use App\Models\Akun\Pengaturan;
use App\Models\Akun\User;
use App\Models\Episode\TahapPersiapan;
use App\Models\Kanal\Video;
use App\Models\Laporan\Notifikasi;
use App\Models\Rencana\KalenderItem;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class KalenderController extends Controller
{
    private const PER_HALAMAN = 25;

    private const MAKS_BULAN = 200;

    private const MAKS_TERTUNGGAK = 50;

    public function __construct(
        private readonly LayananPersiapan $persiapan,
        private readonly LayananTarget $target,
    ) {}

    public function daftar(Request $request): JsonResponse
    {
        $halaman = (int) ($request->validate(
            ['halaman' => ['sometimes', 'integer', 'min:1', 'max:1000000']],
            ['halaman.*' => 'Halaman tidak valid.'],
        )['halaman'] ?? 1);

        $total = KalenderItem::count();
        $items = KalenderItem::with('video')->orderByRaw('jadwal_pada desc nulls first')->orderByDesc('id')
            ->forPage($halaman, self::PER_HALAMAN)->get()
            ->map(fn (KalenderItem $k) => $k->ringkas());

        return $this->sukses([
            'items' => $items,
            'halaman' => $halaman,
            'total_halaman' => (int) ceil($total / self::PER_HALAMAN),
            'total' => $total,
        ], kecukupan: $total === 0 ? 'kosong' : 'cukup');
    }

    public function tampil(string $id): JsonResponse
    {
        $item = KalenderItem::where('uuid', $id)->firstOrFail();
        Gate::authorize('view', $item);

        return $this->sukses($item->ringkas());
    }

    public function bulan(Request $request): JsonResponse
    {
        /** @var array{bulan: string} $isian */
        $isian = $request->validate(
            // Tahun paling awal sama dengan batas tanggal item (1900).
            ['bulan' => ['required', 'string', 'regex:/^(19|[2-9]\d)\d{2}-(0[1-9]|1[0-2])$/D']],
            ['bulan.*' => 'Bulan tidak valid.'],
        );
        $awal = CarbonImmutable::parse($isian['bulan'].'-01');

        $items = KalenderItem::with($this->relasi())->whereRaw(
            'coalesce(terbit_pada, jadwal_pada) between ? and ?',
            [$awal->toDateString(), $awal->endOfMonth()->toDateString()],
        )->orderByRaw('coalesce(terbit_pada, jadwal_pada)')->orderBy('id')->limit(self::MAKS_BULAN + 1)->get();

        return $this->sukses([
            'items' => $items->take(self::MAKS_BULAN)->map($this->denganTahap(...)),
            'terpotong' => $items->count() > self::MAKS_BULAN,
            'momen' => Pengaturan::aktif()->ingatkan_momen ? LayananMomen::bulan($isian['bulan']) : [],
            'target' => $this->target->berjalan(CarbonImmutable::parse($this->hariIni($request))),
        ], kecukupan: $items->isEmpty() ? 'kosong' : 'cukup');
    }

    /** Episode dijadwalkan yang jadwal atau tenggat tahap belum selesainya sudah lewat, bulan mana pun. */
    public function tertunggak(Request $request): JsonResponse
    {
        $hariIni = $this->hariIni($request);
        $items = KalenderItem::with($this->relasi())->where('status', KalenderItem::DIJADWALKAN)
            ->where(fn ($k) => $k->where('jadwal_pada', '<', $hariIni)
                ->when(Modul::aktif('episode'), fn ($q) => $q->orWhereHas('tahap', fn ($t) => $t->whereNull('selesai_pada')->where('tenggat', '<', $hariIni))))
            ->orderBy('jadwal_pada')->orderBy('id')->limit(self::MAKS_TERTUNGGAK + 1)->get();

        return $this->sukses([
            'items' => $items->take(self::MAKS_TERTUNGGAK)->map($this->denganTahap(...)),
            'terpotong' => $items->count() > self::MAKS_TERTUNGGAK,
        ], kecukupan: $items->isEmpty() ? 'kosong' : 'cukup');
    }

    public function buat(Request $request): JsonResponse
    {
        $hariIni = $this->hariIni($request);
        $isian = $this->isian($request, $hariIni, ['required']);
        $status = $isian['status'] ?? 'ide';
        $this->wajibJadwal($status, $isian['jadwal_pada'] ?? null);

        $item = DB::transaction(function () use ($isian, $status, $hariIni): KalenderItem {
            KunciInduk::wajibAkun(app(PenggunaAktif::class)->id());
            $item = KalenderItem::create([
                'judul' => $isian['judul'],
                'jadwal_pada' => $isian['jadwal_pada'] ?? null,
                'status' => $status,
                'terbit_pada' => $status === KalenderItem::TERBIT ? ($isian['terbit_pada'] ?? $hariIni) : null,
            ]);
            $this->persiapan->sesuaikan($item, null, null, null, $hariIni);

            return $item->refresh();
        });

        return $this->sukses($item->ringkas(), 201);
    }

    public function ubah(string $id, Request $request): JsonResponse
    {
        $hariIni = $this->hariIni($request);

        // Dikunci: status dan terbit_pada harus berubah bersama.
        $item = DB::transaction(function () use ($id, $request, $hariIni): KalenderItem {
            $item = KalenderItem::where('uuid', $id)->lockForUpdate()->firstOrFail();
            Gate::authorize('update', $item);

            $isian = $this->isian($request, $hariIni, ['sometimes', 'required']) + $this->isianVideo($request);
            [$statusLama, $jadwalLama, $terbitLama] = [$item->status, $item->jadwal_pada, $item->terbit_pada];
            $item->fill($isian);

            // Hanya bila keduanya diubah: item lama tanpa jadwal tetap bisa diganti judulnya.
            if ($item->isDirty(['status', 'jadwal_pada'])) {
                $this->wajibJadwal($item->status, $item->jadwal_pada);
            }

            $item->terbit_pada = $item->status === KalenderItem::TERBIT ? ($item->terbit_pada ?? $hariIni) : null;
            $item->video_id = $item->status === KalenderItem::TERBIT ? $item->video_id : null;
            $item->save();
            $this->persiapan->sesuaikan($item, $statusLama, $jadwalLama, $terbitLama, $hariIni);

            return $item;
            // Diulang bila berselisih kunci: di sini item lalu video, di LayananHapus video lalu item.
        }, 3);

        return $this->sukses($item->ringkas());
    }

    public function hapus(string $id, LayananHapus $hapus): Response
    {
        $item = KalenderItem::where('uuid', $id)->firstOrFail();
        Gate::authorize('delete', $item);

        // Item dulu: menunggu pengingat yang sedang menguncinya, lalu notifikasinya (memuat judul) ikut terhapus.
        DB::transaction(function () use ($item, $hapus): void {
            $hapus->item($item->id);
            Notifikasi::whereIn('jenis', [Notifikasi::JADWAL_DEKAT, Notifikasi::TAHAP_TENGGAT])
                ->where(fn ($k) => $k->where('kunci_dedup', 'like', "jadwal:{$item->id}:%")
                    ->orWhere('kunci_dedup', 'like', "tahap:{$item->id}:%"))
                ->delete();
        }, 3);

        return response()->noContent();
    }

    /**
     * Video orang lain ditolak sama seperti video yang tidak ada.
     *
     * @return array{video_id?: int|null} primary key; dari luar masuk sebagai uuid
     */
    private function isianVideo(Request $request): array
    {
        $video = null;
        $isian = $request->validate(['video_id' => ['sometimes', 'nullable', function (string $atribut, mixed $nilai, Closure $gagal) use (&$video): void {
            // Dikunci: rekaman yang bersamaan tidak menghapus video sebelum item tersimpan.
            $video = is_string($nilai) && Str::isUuid($nilai) ? Video::where('uuid', $nilai)->lockForUpdate()->first() : null;

            if ($video === null) {
                $gagal('Video tidak ditemukan.');
            }
        }]]);

        if (! array_key_exists('video_id', $isian)) {
            return [];
        }

        return ['video_id' => $video === null ? null : (int) $video->getKey()];
    }

    private function wajibJadwal(string $status, ?string $jadwal): void
    {
        if ($status === KalenderItem::DIJADWALKAN && $jadwal === null) {
            throw ValidationException::withMessages(['jadwal_pada' => 'Isi tanggal jadwal untuk episode yang dijadwalkan.']);
        }
    }

    /** @return list<string> */
    private function relasi(): array
    {
        return Modul::aktif('episode') ? ['tahap', 'video'] : ['video'];
    }

    /**
     * Tahap milik modul Episode: saat mati daftarnya kosong, bentuknya tetap.
     *
     * @return array<string, mixed>
     */
    private function denganTahap(KalenderItem $item): array
    {
        return $item->ringkas() + [
            'tahap' => ! Modul::aktif('episode') ? [] : $item->tahap
                ->sortBy(fn (TahapPersiapan $t) => array_search($t->tahap, TahapPersiapan::URUTAN, true))
                ->map(fn (TahapPersiapan $t) => $t->ringkasJadwal())
                ->values(),
        ];
    }

    private function hariIni(Request $request): string
    {
        /** @var User $user */
        $user = $request->user();

        return CarbonImmutable::now($user->zona_waktu)->toDateString();
    }

    /**
     * @param  list<string>  $wajibJudul
     * @return array<string, string|null>
     */
    private function isian(Request $request, string $hariIni, array $wajibJudul): array
    {
        $tanggal = ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01'];

        return $request->validate([
            'judul' => [...$wajibJudul, 'string', 'max:200'],
            'jadwal_pada' => $tanggal,
            'status' => ['sometimes', 'required', 'string', Rule::in(KalenderItem::STATUS)],
            'terbit_pada' => [...$tanggal, "before_or_equal:{$hariIni}"],
        ], [
            'judul.*' => 'Judul wajib diisi, paling panjang 200 huruf.',
            'jadwal_pada.*' => 'Tanggal jadwal tidak valid.',
            'status.*' => 'Status tidak dikenal.',
            'terbit_pada.*' => 'Tanggal terbit tidak valid atau di masa depan.',
        ]);
    }
}
