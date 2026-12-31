<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pengaturan', function (Blueprint $table) {
            // null berarti target mati.
            $table->unsignedSmallInteger('target_jumlah')->nullable();
            $table->string('target_periode', 8)->default('minggu');
            $table->boolean('ingatkan_momen')->default(true);
        });
        DB::statement('alter table pengaturan add constraint pengaturan_target_jumlah_check check (target_jumlah between 1 and 31)');
        DB::statement("alter table pengaturan add constraint pengaturan_target_periode_check check (target_periode in ('minggu', 'bulan'))");

        // Tonggak tertinggi yang sudah dicatat; null berarti belum pernah diperiksa.
        Schema::table('kanal', fn (Blueprint $table) => $table->unsignedInteger('tonggak_subscriber')->nullable());

        $this->jenis("'laporan_siap', 'lama_tidak_upload', 'kanal_terputus', 'jadwal_dekat', 'tahap_tenggat', 'ide_lama', 'momen_dekat', 'target_belum', 'tonggak_subscriber'");
    }

    /** Menolak bila sudah ada isian irisan ini: data tidak dihapus diam-diam. */
    public function down(): void
    {
        if (DB::table('pengaturan')->whereNotNull('target_jumlah')->orWhere('ingatkan_momen', false)->exists()) {
            throw new RuntimeException('Rollback ditolak: sudah ada target terbit atau sakelar momen dimatikan.');
        }

        // Gagal bila sudah ada notifikasi jenis baru.
        $this->jenis("'laporan_siap', 'lama_tidak_upload', 'kanal_terputus', 'jadwal_dekat', 'tahap_tenggat', 'ide_lama'");
        Schema::table('kanal', fn (Blueprint $table) => $table->dropColumn('tonggak_subscriber'));
        // Menghapus kolom ikut menghapus CHECK-nya.
        Schema::table('pengaturan', fn (Blueprint $table) => $table->dropColumn(['target_jumlah', 'target_periode', 'ingatkan_momen']));
    }

    private function jenis(string $daftar): void
    {
        DB::statement('alter table notifikasi drop constraint notifikasi_jenis_check');
        DB::statement("alter table notifikasi add constraint notifikasi_jenis_check check (jenis in ({$daftar}))");
    }
};
