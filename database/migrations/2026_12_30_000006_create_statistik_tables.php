<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Angka boleh NULL: NULL berarti tidak ada data, 0 berarti nol.
        Schema::create('statistik_kanal_harian', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('kanal_id');
            $table->date('tanggal');
            $table->bigInteger('views')->nullable();
            $table->bigInteger('menit_ditonton')->nullable();
            $table->integer('sub_masuk')->nullable();
            $table->integer('sub_keluar')->nullable();
            $table->bigInteger('sub_total')->nullable();
            $table->timestamp('diambil_pada');

            $table->foreign(['kanal_id', 'user_id'])->references(['id', 'user_id'])->on('kanal')->cascadeOnDelete();
            $table->unique(['kanal_id', 'user_id', 'tanggal']);
        });

        Schema::create('statistik_video_harian', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('video_id');
            $table->date('tanggal');
            $table->bigInteger('views')->nullable();
            $table->bigInteger('menit_ditonton')->nullable();
            $table->integer('sub_masuk')->nullable();
            $table->timestamp('diambil_pada');

            $table->foreign(['video_id', 'user_id'])->references(['id', 'user_id'])->on('video')->cascadeOnDelete();
            $table->unique(['video_id', 'user_id', 'tanggal']);
        });

        Schema::create('ringkasan_periode', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('kanal_id');
            $table->smallInteger('periode');
            $table->date('sampai_tanggal');
            $table->bigInteger('views')->nullable();
            $table->bigInteger('menit_ditonton')->nullable();
            $table->integer('sub_masuk')->nullable();
            $table->integer('sub_keluar')->nullable();
            $table->timestamp('diambil_pada');

            $table->foreign(['kanal_id', 'user_id'])->references(['id', 'user_id'])->on('kanal')->cascadeOnDelete();
            $table->unique(['kanal_id', 'user_id', 'periode', 'sampai_tanggal']);
        });

        DB::statement('alter table ringkasan_periode add constraint ringkasan_periode_periode_check check (periode in (7, 28, 90))');
    }

    public function down(): void
    {
        Schema::dropIfExists('ringkasan_periode');
        Schema::dropIfExists('statistik_video_harian');
        Schema::dropIfExists('statistik_kanal_harian');
    }
};
