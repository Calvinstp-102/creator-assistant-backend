<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // angka: minggu_ini, minggu_lalu, video (id saja; judul dibaca saat ditampilkan).
        Schema::create('laporan_mingguan', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('kanal_id');
            $table->date('minggu');
            $table->date('sampai');
            $table->jsonb('angka');
            $table->text('narasi')->nullable();
            $table->boolean('narasi_dari_ai')->default(false);
            $table->timestamp('narasi_dicoba_pada')->nullable();
            $table->timestamp('narasi_dibuat_pada')->nullable();
            // Umur judul tertua yang dikirim ke model: patokan retensi narasi.
            $table->timestamp('narasi_judul_pada')->nullable();
            $table->timestamp('diklaim_pada')->nullable();
            $table->timestamp('terkirim_pada')->nullable();
            $table->smallInteger('percobaan')->default(0);
            $table->timestamp('dibuat_pada');

            $table->foreign(['kanal_id', 'user_id'])->references(['id', 'user_id'])->on('kanal')->cascadeOnDelete();
            $table->unique(['kanal_id', 'user_id', 'minggu']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('laporan_mingguan');
    }
};
