<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ikut terhapus saat kanal diputus atau kedaluwarsa, dan bersama akunnya.
        Schema::create('percakapan', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('kanal_id');
            $table->text('judul')->nullable();
            // Umur metadata tertua yang mungkin terbawa di judul: patokan retensi.
            $table->timestamp('judul_pada')->nullable();
            $table->timestamp('dibuat_pada');
            $table->timestamp('diperbarui_pada');

            $table->foreign(['kanal_id', 'user_id'])->references(['id', 'user_id'])->on('kanal')->cascadeOnDelete();
            $table->unique(['id', 'user_id']);
            $table->index(['user_id', 'diperbarui_pada', 'id']);
        });

        Schema::create('pesan', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('percakapan_id');
            $table->string('peran', 16);
            $table->text('isi');
            $table->boolean('ditolak')->default(false);
            $table->jsonb('data_mentah')->nullable();
            $table->text('teks_ditolak')->nullable();
            $table->text('alasan_ditolak')->nullable();
            // Metadata platform tertua di isi, data_mentah, atau teks_ditolak, termasuk dari riwayat.
            $table->timestamp('judul_pada')->nullable();
            $table->timestamp('dibuat_pada');

            $table->foreign(['percakapan_id', 'user_id'])->references(['id', 'user_id'])->on('percakapan')->cascadeOnDelete();
            $table->index(['percakapan_id', 'user_id', 'id']);
        });

        DB::statement("alter table pesan add constraint pesan_peran_check check (peran in ('pengguna', 'asisten'))");
        DB::statement("alter table pesan add constraint pesan_ditolak_check check (not ditolak or peran = 'asisten')");
    }

    public function down(): void
    {
        Schema::dropIfExists('pesan');
        Schema::dropIfExists('percakapan');
    }
};
