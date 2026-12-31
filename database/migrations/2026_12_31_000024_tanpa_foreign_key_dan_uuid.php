<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tanpa foreign key (penghapusan anak dikerjakan kode), uuid di semua tabel aplikasi, dan indeks menurut kueri.
 */
return new class extends Migration
{
    private const TABEL = [
        'users', 'undangan', 'kanal', 'video', 'statistik_kanal_harian', 'statistik_video_harian',
        'ringkasan_periode', 'rekam_jalan', 'ringkasan_video', 'pengaturan', 'kalender_item', 'notifikasi',
        'laporan_mingguan', 'anggaran_ai', 'pemakaian_ai', 'percakapan', 'pesan', 'ide', 'tahap_persiapan',
        'rencana_mingguan', 'draf_episode',
    ];

    /** Unik (id, user_id) hanya ada sebagai sasaran foreign key. */
    private const SASARAN = ['kanal', 'video', 'kalender_item', 'percakapan'];

    /** [tabel, kolom, induk, aksi saat induk dihapus]; kolom pertama selalu penunjuk ke induk. */
    private const KUNCI_ASING = [
        ['kanal', ['user_id'], 'users', 'cascade'],
        ['pengaturan', ['user_id'], 'users', 'cascade'],
        ['kalender_item', ['user_id'], 'users', 'cascade'],
        ['notifikasi', ['user_id'], 'users', 'cascade'],
        ['anggaran_ai', ['user_id'], 'users', 'cascade'],
        ['pemakaian_ai', ['user_id'], 'users', 'set null'],
        ['ide', ['user_id'], 'users', 'cascade'],
        ['tahap_persiapan', ['user_id'], 'users', 'cascade'],
        ['rencana_mingguan', ['user_id'], 'users', 'cascade'],
        ['draf_episode', ['user_id'], 'users', 'cascade'],
        ['video', ['kanal_id', 'user_id'], 'kanal', 'cascade'],
        ['statistik_kanal_harian', ['kanal_id', 'user_id'], 'kanal', 'cascade'],
        ['ringkasan_periode', ['kanal_id', 'user_id'], 'kanal', 'cascade'],
        ['rekam_jalan', ['kanal_id', 'user_id'], 'kanal', 'cascade'],
        ['notifikasi', ['kanal_id', 'user_id'], 'kanal', 'cascade'],
        ['laporan_mingguan', ['kanal_id', 'user_id'], 'kanal', 'cascade'],
        ['percakapan', ['kanal_id', 'user_id'], 'kanal', 'cascade'],
        ['statistik_video_harian', ['video_id', 'user_id'], 'video', 'cascade'],
        ['ringkasan_video', ['video_id', 'user_id'], 'video', 'cascade'],
        // Daftar kolom pada SET NULL: user_id tidak ikut dikosongkan.
        ['kalender_item', ['video_id', 'user_id'], 'video', 'set null (video_id)'],
        ['pesan', ['percakapan_id', 'user_id'], 'percakapan', 'cascade'],
        ['tahap_persiapan', ['kalender_item_id', 'user_id'], 'kalender_item', 'cascade'],
        ['draf_episode', ['kalender_item_id', 'user_id'], 'kalender_item', 'cascade'],
    ];

    public function up(): void
    {
        foreach (self::KUNCI_ASING as [$tabel, $kolom]) {
            Schema::table($tabel, fn (Blueprint $t) => $t->dropForeign($kolom));
        }

        foreach (self::SASARAN as $tabel) {
            Schema::table($tabel, fn (Blueprint $t) => $t->dropUnique(['id', 'user_id']));
        }

        // Bawaan di basis data: baris lama terisi, begitu juga upsert dan insert yang melewati model.
        foreach (self::TABEL as $tabel) {
            DB::statement("alter table {$tabel} add column uuid uuid not null default uuidv7()");
            Schema::table($tabel, fn (Blueprint $t) => $t->unique('uuid'));
        }

        // Daftar notifikasi, terbaru dulu.
        Schema::table('notifikasi', fn (Blueprint $t) => $t->index(['user_id', 'dibuat_pada', 'id']));
        // Daftar kalender: jadwal_pada desc nulls first, id desc (indeks dibaca mundur).
        Schema::table('kalender_item', function (Blueprint $t) {
            $t->index(['user_id', 'jadwal_pada', 'id']);
            $t->dropIndex(['user_id', 'jadwal_pada']);
        });
        // Daftar video menurut tanggal terbit, dan video terbit dalam satu minggu laporan.
        DB::statement('create index video_terbit_index on video (kanal_id, user_id, terbit_pada desc nulls last, id desc)');
        // Retensi harian per pengguna di dua tabel terbesar.
        Schema::table('statistik_video_harian', fn (Blueprint $t) => $t->index(['user_id', 'tanggal']));
        DB::statement('create index pesan_retensi_index on pesan (user_id, (coalesce(judul_pada, dibuat_pada)))');
    }

    /** Menolak bila ada baris yatim: foreign key tidak bisa dipasang lagi tanpa membuang data. uuid ikut hilang. */
    public function down(): void
    {
        foreach (self::KUNCI_ASING as [$tabel, $kolom, $induk]) {
            $yatim = DB::table($tabel)->whereNotNull($kolom[0])->whereNotExists(function ($k) use ($tabel, $kolom, $induk) {
                $k->from("{$induk} as induk")->whereColumn('induk.id', "{$tabel}.{$kolom[0]}");

                if (isset($kolom[1])) {
                    $k->whereColumn('induk.user_id', "{$tabel}.user_id");
                }
            })->exists();

            if ($yatim) {
                throw new RuntimeException("Rollback ditolak: ada baris yatim di {$tabel}.{$kolom[0]}.");
            }
        }

        DB::statement('drop index pesan_retensi_index');
        Schema::table('statistik_video_harian', fn (Blueprint $t) => $t->dropIndex(['user_id', 'tanggal']));
        DB::statement('drop index video_terbit_index');
        Schema::table('kalender_item', function (Blueprint $t) {
            $t->index(['user_id', 'jadwal_pada']);
            $t->dropIndex(['user_id', 'jadwal_pada', 'id']);
        });
        Schema::table('notifikasi', fn (Blueprint $t) => $t->dropIndex(['user_id', 'dibuat_pada', 'id']));

        // Menghapus kolom ikut menghapus indeks uniknya.
        foreach (self::TABEL as $tabel) {
            Schema::table($tabel, fn (Blueprint $t) => $t->dropColumn('uuid'));
        }

        foreach (self::SASARAN as $tabel) {
            Schema::table($tabel, fn (Blueprint $t) => $t->unique(['id', 'user_id']));
        }

        foreach (self::KUNCI_ASING as [$tabel, $kolom, $induk, $aksi]) {
            Schema::table($tabel, function (Blueprint $t) use ($kolom, $induk, $aksi) {
                $t->foreign($kolom)->references(isset($kolom[1]) ? ['id', 'user_id'] : ['id'])->on($induk)->onDelete($aksi);
            });
        }
    }
};
