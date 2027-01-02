<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Alamat https gambar YouTube, bagian metadata video (maks 30 hari). Tanpa indeks: tidak disaring atau diurut.
        Schema::table('video', function (Blueprint $table) {
            $table->string('thumbnail_url', 255)->nullable();
        });
    }

    // Isinya boleh hilang: diisi ulang oleh rekam berikutnya.
    public function down(): void
    {
        Schema::table('video', function (Blueprint $table) {
            $table->dropColumn('thumbnail_url');
        });
    }
};
