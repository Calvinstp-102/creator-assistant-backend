<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('draf_episode', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('kalender_item_id');
            $table->string('jenis', 16);
            // Transkrip tidak pernah disimpan, juga tidak di sini.
            $table->jsonb('bahan');
            $table->jsonb('isi');
            $table->jsonb('angka_dicek')->default('[]');
            $table->timestamp('dibuat_pada');

            $table->foreign(['kalender_item_id', 'user_id'])->references(['id', 'user_id'])->on('kalender_item')->cascadeOnDelete();
            $table->unique(['kalender_item_id', 'user_id', 'jenis']);
        });
        DB::statement("alter table draf_episode add constraint draf_episode_jenis_check check (jenis in ('kerangka', 'paket'))");
        DB::statement("alter table draf_episode add constraint draf_episode_bentuk_check check (jsonb_typeof(bahan) = 'object' and jsonb_typeof(isi) = 'object' and jsonb_typeof(angka_dicek) = 'array')");

        // Kuota bersama: chat dan draf.
        $this->indeksKuota("tujuan in ('chat', 'draf')");
    }

    /** Menolak bila sudah ada isian: data tidak dihapus diam-diam. */
    public function down(): void
    {
        if (DB::table('draf_episode')->exists()) {
            throw new RuntimeException('Rollback ditolak: sudah ada draf episode.');
        }

        $this->indeksKuota("tujuan = 'chat'");
        Schema::dropIfExists('draf_episode');
    }

    private function indeksKuota(string $syarat): void
    {
        DB::statement('drop index if exists pemakaian_ai_kuota_index');
        DB::statement("create index pemakaian_ai_kuota_index on pemakaian_ai (user_id, created_at) where {$syarat}");
    }
};
