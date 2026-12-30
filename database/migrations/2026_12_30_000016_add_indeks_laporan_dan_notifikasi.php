<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('laporan_mingguan', fn (Blueprint $table) => $table->index(['user_id', 'minggu']));
        Schema::table('notifikasi', fn (Blueprint $table) => $table->index(['kanal_id', 'user_id']));
    }

    public function down(): void
    {
        Schema::table('laporan_mingguan', fn (Blueprint $table) => $table->dropIndex(['user_id', 'minggu']));
        Schema::table('notifikasi', fn (Blueprint $table) => $table->dropIndex(['kanal_id', 'user_id']));
    }
};
