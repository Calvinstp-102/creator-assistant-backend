<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Kosong berarti belum pernah setuju. Tanpa indeks: hanya dibaca lewat baris pengguna.
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedSmallInteger('setuju_versi')->nullable();
            $table->timestamp('setuju_pada')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['setuju_versi', 'setuju_pada']);
        });
    }
};
