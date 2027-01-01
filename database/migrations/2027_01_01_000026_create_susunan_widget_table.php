<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('susunan_widget', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->default(DB::raw('uuidv7()'))->unique();
            // Satu susunan per pengguna; indeks unik ini juga melayani semua kueri (selalu lewat user_id).
            $table->unsignedBigInteger('user_id')->unique();
            // Daftar widget berurut. Tidak ada baris berarti susunan bawaan.
            $table->jsonb('isi');
            $table->timestamps();
        });
        DB::statement("alter table susunan_widget add constraint susunan_widget_isi_check check (jsonb_typeof(isi) = 'array')");
    }

    /** Menolak bila sudah ada isian: data tidak dihapus diam-diam. */
    public function down(): void
    {
        if (DB::table('susunan_widget')->exists()) {
            throw new RuntimeException('Rollback ditolak: sudah ada susunan widget.');
        }

        Schema::dropIfExists('susunan_widget');
    }
};
