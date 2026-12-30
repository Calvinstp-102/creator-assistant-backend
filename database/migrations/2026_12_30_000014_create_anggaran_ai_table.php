<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // user_id NULL = baris global. Hanya diakses lewat App\Ai\BukuBiaya.
        Schema::create('anggaran_ai', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('cakupan', 16);
            $table->date('bulan');
            $table->bigInteger('dipesan')->default(0);
            $table->bigInteger('terpakai')->default(0);

            $table->unique(['user_id', 'bulan', 'cakupan'])->nullsNotDistinct();
        });

        DB::statement("alter table anggaran_ai add constraint anggaran_ai_cakupan_check check (cakupan in ('global', 'pengguna') and (cakupan = 'global') = (user_id is null))");
        DB::statement('alter table anggaran_ai add constraint anggaran_ai_nilai_check check (dipesan >= 0 and terpakai >= 0)');
        DB::statement('alter table anggaran_ai add constraint anggaran_ai_bulan_check check (extract(day from bulan) = 1)');
    }

    public function down(): void
    {
        Schema::dropIfExists('anggaran_ai');
    }
};
