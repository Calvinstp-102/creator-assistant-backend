<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Agregat per video dari YouTube; satu baris per periode, diganti tiap rekam. NULL berarti tidak ada data.
        Schema::create('ringkasan_video', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('video_id');
            $table->smallInteger('periode');
            $table->date('sampai_tanggal');
            $table->bigInteger('views')->nullable();
            $table->bigInteger('menit_ditonton')->nullable();
            $table->integer('sub_masuk')->nullable();
            $table->timestamp('diambil_pada');

            $table->foreign(['video_id', 'user_id'])->references(['id', 'user_id'])->on('video')->cascadeOnDelete();
            $table->unique(['video_id', 'user_id', 'periode']);
        });

        DB::statement('alter table ringkasan_video add constraint ringkasan_video_periode_check check (periode in (7, 28, 90))');
    }

    public function down(): void
    {
        Schema::dropIfExists('ringkasan_video');
    }
};
