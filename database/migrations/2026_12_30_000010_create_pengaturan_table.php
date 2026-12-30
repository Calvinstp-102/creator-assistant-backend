<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pengaturan', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->smallInteger('hari_tanpa_upload')->default(14);
            $table->boolean('email_laporan')->default(true);
            $table->boolean('email_pengingat')->default(true);
            $table->boolean('email_kanal_terputus')->default(true);
            $table->timestamps();
        });

        DB::statement('alter table pengaturan add constraint pengaturan_hari_check check (hari_tanpa_upload between 1 and 365)');
    }

    public function down(): void
    {
        Schema::dropIfExists('pengaturan');
    }
};
