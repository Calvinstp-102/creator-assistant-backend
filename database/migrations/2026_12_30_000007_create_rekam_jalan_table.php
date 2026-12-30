<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rekam_jalan', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('kanal_id');
            $table->date('tanggal_target');
            $table->string('status', 16);
            $table->string('sebab', 32)->nullable();
            $table->timestamp('mulai_pada');
            $table->timestamp('selesai_pada')->nullable();

            $table->foreign(['kanal_id', 'user_id'])->references(['id', 'user_id'])->on('kanal')->cascadeOnDelete();
            $table->index(['kanal_id', 'user_id', 'tanggal_target']);
        });

        DB::statement("alter table rekam_jalan add constraint rekam_jalan_status_check check (status in ('berjalan', 'sukses', 'sebagian', 'gagal'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('rekam_jalan');
    }
};
