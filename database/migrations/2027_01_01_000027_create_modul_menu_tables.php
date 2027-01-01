<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** kode => [nama, wajib, kode modul yang dibutuhkan]; urutan = kolom urut. */
    private const MODUL = [
        'akun' => ['Akun', true, null],
        'kanal' => ['Kanal', true, null],
        'dashboard' => ['Dashboard', false, null],
        'laporan' => ['Laporan', false, null],
        'tanya' => ['Tanya', false, null],
        'rencana' => ['Jadwal', false, null],
        'episode' => ['Episode', false, 'rencana'],
    ];

    /** [nama, modul, alamat, ikon, anak]; tanpa alamat = kepala kelompok. */
    private const MENU = [
        ['Beranda', 'dashboard', '/', 'hari', []],
        ['Kanal', null, null, 'kanal', [
            ['Angka', 'dashboard', '/angka'],
            ['Laporan mingguan', 'laporan', '/kanal?tab=laporan'],
            ['Sambungan', 'kanal', '/kanal?tab=sambungan'],
        ]],
        ['Episode', null, null, 'ide', [
            ['Daftar episode', 'episode', '/episode'],
            ['Ide tersimpan', 'episode', '/ide'],
        ]],
        ['Jadwal', null, null, 'jadwal', [
            ['Kalender', 'rencana', '/kalender'],
            ['Rencana minggu depan', 'rencana', '/rencana'],
        ]],
        ['Tanya', 'tanya', '/chat', 'tanya', []],
    ];

    public function up(): void
    {
        Schema::create('modul', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->default(DB::raw('uuidv7()'))->unique();
            // Sama dengan nama folder modul di frontend dan backend.
            $table->string('kode', 40)->unique();
            $table->string('nama', 60);
            // Sakelar untuk semua akun.
            $table->boolean('aktif')->default(true);
            $table->boolean('wajib')->default(false);
            $table->unsignedBigInteger('butuh_id')->nullable();
            // Modul bawaan tidak boleh dihapus.
            $table->boolean('bawaan')->default(false);
            $table->unsignedSmallInteger('urut')->default(0);
            $table->timestamps();
        });
        DB::statement("alter table modul add constraint modul_kode_check check (kode ~ '^[a-z][a-z0-9_]*$')");
        DB::statement('alter table modul add constraint modul_butuh_check check (butuh_id <> id)');
        DB::statement('alter table modul add constraint modul_wajib_check check (aktif or not wajib)');

        Schema::create('menu', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->default(DB::raw('uuidv7()'))->unique();
            $table->unsignedBigInteger('induk_id')->nullable();
            $table->unsignedBigInteger('modul_id')->nullable()->index();
            $table->string('nama', 60);
            $table->string('alamat', 200)->nullable();
            $table->string('ikon', 30)->nullable();
            $table->unsignedSmallInteger('urut')->default(0);
            $table->boolean('aktif')->default(true);
            $table->timestamps();

            $table->index(['induk_id', 'urut']);
        });
        DB::statement('alter table menu add constraint menu_induk_check check (induk_id <> id)');
        // Kepala kelompok tanpa modul dan alamat, dan tidak boleh menjadi sub menu.
        DB::statement('alter table menu add constraint menu_kepala_check check
            ((modul_id is null) = (alamat is null) and (induk_id is null or alamat is not null))');
        // Hanya jalur dalam aplikasi: "//host" dan "/\host" dibaca peramban sebagai alamat luar.
        DB::statement("alter table menu add constraint menu_alamat_check check (alamat ~ '^/($|[^/\\\\])')");

        Schema::create('modul_pengguna', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->default(DB::raw('uuidv7()'))->unique();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('modul_id')->index();
            // Tidak ada baris = menyala.
            $table->boolean('aktif');
            $table->timestamps();

            // Melayani kueri per pengguna.
            $table->unique(['user_id', 'modul_id']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('pengelola')->default(false);
        });

        $this->isi();
    }

    /** Menolak bila sudah ada perubahan sesudah isi bawaan: data tidak dihapus diam-diam. */
    public function down(): void
    {
        $diubah = fn (string $tabel): bool => DB::table($tabel)->whereColumn('updated_at', '<>', 'created_at')->exists();

        if (DB::table('modul_pengguna')->exists()
            || DB::table('users')->where('pengelola', true)->exists()
            || DB::table('modul')->where('bawaan', false)->exists()
            || DB::table('modul')->count() !== count(self::MODUL)
            || $this->menuSekarang() !== $this->menuBawaan()
            || $diubah('modul') || $diubah('menu')) {
            throw new RuntimeException('Rollback ditolak: modul, menu, atau pengelola sudah diubah.');
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('pengelola');
        });
        Schema::dropIfExists('modul_pengguna');
        Schema::dropIfExists('menu');
        Schema::dropIfExists('modul');
    }

    /** Aman diulang: baris yang sudah ada tidak ditimpa. */
    private function isi(): void
    {
        $waktu = ['created_at' => $sekarang = now(), 'updated_at' => $sekarang];
        $urut = 0;

        foreach (self::MODUL as $kode => [$nama, $wajib, $butuh]) {
            // Modul yang dibutuhkan ditulis lebih dulu di daftar.
            DB::table('modul')->insertOrIgnore($waktu + [
                'kode' => $kode, 'nama' => $nama, 'wajib' => $wajib, 'bawaan' => true, 'urut' => ++$urut,
                'butuh_id' => $butuh === null ? null : DB::table('modul')->where('kode', $butuh)->value('id'),
            ]);
        }

        $id = DB::table('modul')->pluck('id', 'kode');

        if (DB::table('menu')->exists()) {
            return;
        }

        foreach (self::MENU as $i => [$nama, $modul, $alamat, $ikon, $anak]) {
            $induk = DB::table('menu')->insertGetId($waktu + [
                'nama' => $nama, 'modul_id' => $modul === null ? null : $id[$modul],
                'alamat' => $alamat, 'ikon' => $ikon, 'urut' => $i + 1,
            ]);

            foreach ($anak as $j => [$namaAnak, $modulAnak, $alamatAnak]) {
                DB::table('menu')->insert($waktu + [
                    'induk_id' => $induk, 'nama' => $namaAnak, 'modul_id' => $id[$modulAnak],
                    'alamat' => $alamatAnak, 'urut' => $j + 1,
                ]);
            }
        }
    }

    /**
     * Isi menu tanpa id dan waktu, terurut, supaya bisa dibandingkan dengan bawaan.
     *
     * @return list<string>
     */
    private function menuSekarang(): array
    {
        $baris = DB::table('menu as m')
            ->leftJoin('menu as i', 'i.id', '=', 'm.induk_id')
            ->leftJoin('modul as d', 'd.id', '=', 'm.modul_id')
            ->get(['i.nama as induk', 'm.nama', 'd.kode', 'm.alamat', 'm.ikon', 'm.urut', 'm.aktif'])
            ->map(fn (object $b): string => (string) json_encode(array_values((array) $b)))
            ->all();
        sort($baris);

        return $baris;
    }

    /** @return list<string> */
    private function menuBawaan(): array
    {
        $baris = [];

        foreach (self::MENU as $i => [$nama, $modul, $alamat, $ikon, $anak]) {
            $baris[] = (string) json_encode([null, $nama, $modul, $alamat, $ikon, $i + 1, true]);

            foreach ($anak as $j => [$namaAnak, $modulAnak, $alamatAnak]) {
                $baris[] = (string) json_encode([$nama, $namaAnak, $modulAnak, $alamatAnak, null, $j + 1, true]);
            }
        }

        sort($baris);

        return $baris;
    }
};
