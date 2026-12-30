<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ide', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('judul', 200);
            $table->string('catatan', 2000)->nullable();
            $table->string('status', 16)->default('aktif');
            $table->timestamp('disentuh_pada');
            $table->timestamps();

            $table->index(['user_id', 'status', 'disentuh_pada']);
        });
        DB::statement("alter table ide add constraint ide_status_check check (status in ('aktif', 'dipakai', 'arsip'))");

        Schema::table('kalender_item', function (Blueprint $table) {
            // Sasaran kunci asing (kalender_item_id, user_id).
            $table->unique(['id', 'user_id']);
            $table->unsignedBigInteger('video_id')->nullable();
            $table->index(['video_id', 'user_id']);
        });
        // Daftar kolom pada SET NULL (PostgreSQL 15+): user_id tidak ikut dikosongkan.
        DB::statement('alter table kalender_item add constraint kalender_item_video_id_user_id_foreign
            foreign key (video_id, user_id) references video (id, user_id) on delete set null (video_id)');
        DB::statement("alter table kalender_item add constraint kalender_item_video_check check (video_id is null or status = 'terbit')");

        Schema::create('tahap_persiapan', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('kalender_item_id');
            $table->string('tahap', 16);
            $table->date('tenggat');
            $table->timestamp('selesai_pada')->nullable();
            $table->jsonb('daftar_periksa')->default('[]');

            $table->foreign(['kalender_item_id', 'user_id'])->references(['id', 'user_id'])->on('kalender_item')->cascadeOnDelete();
            $table->unique(['kalender_item_id', 'user_id', 'tahap']);
            $table->index(['user_id', 'tenggat']);
        });
        DB::statement("alter table tahap_persiapan add constraint tahap_persiapan_tahap_check check (tahap in ('riset', 'rekam', 'edit', 'unggah', 'klip', 'bagikan'))");
        DB::statement("alter table tahap_persiapan add constraint tahap_persiapan_daftar_check check (jsonb_typeof(daftar_periksa) = 'array')");

        // Tanggal lokal email pengingat terakhir: paling banyak satu per hari. Sengaja tidak diisi.
        Schema::table('users', fn (Blueprint $table) => $table->date('email_pengingat_tanggal')->nullable());

        Schema::table('notifikasi', fn (Blueprint $table) => $table->timestamp('diemail_pada')->nullable());
        $this->jenis("'laporan_siap', 'lama_tidak_upload', 'kanal_terputus', 'jadwal_dekat', 'tahap_tenggat', 'ide_lama'");
        // Pengingat lama sudah dikirim dengan cara lama: jangan ikut email gabungan.
        DB::statement("update notifikasi set diemail_pada = dibuat_pada where jenis in ('lama_tidak_upload', 'jadwal_dekat')");
    }

    /** Menolak bila sudah ada isian irisan ini: data tidak dihapus diam-diam. */
    public function down(): void
    {
        if (DB::table('ide')->exists() || DB::table('tahap_persiapan')->exists()
            || DB::table('kalender_item')->whereNotNull('video_id')->exists()) {
            throw new RuntimeException('Rollback ditolak: sudah ada ide, tahap persiapan, atau video episode.');
        }

        // Gagal bila sudah ada notifikasi jenis baru.
        $this->jenis("'laporan_siap', 'lama_tidak_upload', 'kanal_terputus', 'jadwal_dekat'");
        Schema::table('notifikasi', fn (Blueprint $table) => $table->dropColumn('diemail_pada'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('email_pengingat_tanggal'));
        Schema::dropIfExists('tahap_persiapan');
        DB::statement('alter table kalender_item drop constraint kalender_item_video_check');
        Schema::table('kalender_item', function (Blueprint $table) {
            $table->dropForeign(['video_id', 'user_id']);
            $table->dropIndex(['video_id', 'user_id']);
            $table->dropUnique(['id', 'user_id']);
            $table->dropColumn('video_id');
        });
        Schema::dropIfExists('ide');
    }

    private function jenis(string $daftar): void
    {
        DB::statement('alter table notifikasi drop constraint notifikasi_jenis_check');
        DB::statement("alter table notifikasi add constraint notifikasi_jenis_check check (jenis in ({$daftar}))");
    }
};
