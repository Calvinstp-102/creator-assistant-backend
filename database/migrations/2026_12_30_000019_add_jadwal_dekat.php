<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->jenis("'laporan_siap', 'lama_tidak_upload', 'kanal_terputus', 'jadwal_dekat'");
        Schema::table('kalender_item', fn (Blueprint $table) => $table->index(['user_id', 'jadwal_pada']));
    }

    /** Gagal bila sudah ada notifikasi jadwal_dekat: data tidak dihapus diam-diam. */
    public function down(): void
    {
        Schema::table('kalender_item', fn (Blueprint $table) => $table->dropIndex(['user_id', 'jadwal_pada']));
        $this->jenis("'laporan_siap', 'lama_tidak_upload', 'kanal_terputus'");
    }

    private function jenis(string $daftar): void
    {
        DB::statement('alter table notifikasi drop constraint notifikasi_jenis_check');
        DB::statement("alter table notifikasi add constraint notifikasi_jenis_check check (jenis in ({$daftar}))");
    }
};
