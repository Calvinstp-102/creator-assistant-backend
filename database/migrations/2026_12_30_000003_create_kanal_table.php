<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kanal', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('youtube_channel_id', 64);
            $table->text('judul')->nullable();
            $table->text('refresh_token')->nullable();
            $table->string('status', 16)->default('aktif');
            $table->string('status_sebab', 32)->nullable();
            $table->timestamp('terputus_pada')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'youtube_channel_id']);
            // Untuk kunci asing (kanal_id, user_id) di tabel anak.
            $table->unique(['id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kanal');
    }
};
