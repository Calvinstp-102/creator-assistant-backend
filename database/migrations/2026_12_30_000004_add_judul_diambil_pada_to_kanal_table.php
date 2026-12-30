<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kanal', function (Blueprint $table) {
            $table->timestamp('judul_diambil_pada')->nullable();
        });

        // created_at paling lama, jadi judul lama tidak mungkin tersimpan melebihi batas.
        DB::table('kanal')->whereNotNull('judul')->update(['judul_diambil_pada' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('kanal', function (Blueprint $table) {
            $table->dropColumn('judul_diambil_pada');
        });
    }
};
