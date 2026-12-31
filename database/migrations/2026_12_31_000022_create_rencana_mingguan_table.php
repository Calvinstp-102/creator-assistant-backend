<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rencana_mingguan', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Senin, tanggal lokal pengguna.
            $table->date('minggu');
            $table->string('status', 16)->default('usul');
            $table->jsonb('usulan')->default('[]');
            // Panggilan model untuk minggu ini, termasuk yang gagal.
            $table->unsignedSmallInteger('jumlah_dibuat')->default(0);

            $table->unique(['user_id', 'minggu']);
        });
        DB::statement("alter table rencana_mingguan add constraint rencana_mingguan_status_check check (status in ('usul', 'disetujui'))");
        DB::statement("alter table rencana_mingguan add constraint rencana_mingguan_usulan_check check (jsonb_typeof(usulan) = 'array')");
    }

    /** Menolak bila sudah ada isian: data tidak dihapus diam-diam. */
    public function down(): void
    {
        if (DB::table('rencana_mingguan')->exists()) {
            throw new RuntimeException('Rollback ditolak: sudah ada rencana mingguan.');
        }

        Schema::dropIfExists('rencana_mingguan');
    }
};
