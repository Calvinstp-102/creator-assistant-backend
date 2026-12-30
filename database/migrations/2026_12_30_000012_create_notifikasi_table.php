<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifikasi', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('kanal_id')->nullable();
            $table->string('jenis', 32);
            $table->jsonb('data');
            $table->string('kunci_dedup', 128);
            $table->timestamp('dibaca_pada')->nullable();
            $table->timestamp('dibuat_pada');

            $table->foreign(['kanal_id', 'user_id'])->references(['id', 'user_id'])->on('kanal')->cascadeOnDelete();
            $table->unique(['user_id', 'kunci_dedup']);
        });

        DB::statement("alter table notifikasi add constraint notifikasi_jenis_check check (jenis in ('laporan_siap', 'lama_tidak_upload', 'kanal_terputus'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('notifikasi');
    }
};
