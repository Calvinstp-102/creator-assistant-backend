<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('video', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('kanal_id');
            $table->string('youtube_video_id', 32);
            $table->text('judul')->nullable();
            $table->timestamp('terbit_pada')->nullable();
            $table->integer('durasi')->nullable();
            $table->timestamp('metadata_diambil_pada')->nullable();

            $table->foreign(['kanal_id', 'user_id'])->references(['id', 'user_id'])->on('kanal')->cascadeOnDelete();
            $table->unique(['kanal_id', 'user_id', 'youtube_video_id']);
            // Untuk kunci asing (video_id, user_id) di tabel anak.
            $table->unique(['id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('video');
    }
};
