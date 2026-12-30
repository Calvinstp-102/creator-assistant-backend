<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Akun yang dihapus meninggalkan catatan biaya tanpa identitas.
        Schema::create('pemakaian_ai', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->date('bulan');
            $table->string('tujuan', 16);
            $table->string('model', 64);
            $table->integer('token_masuk')->nullable();
            $table->integer('token_keluar')->nullable();
            $table->integer('token_cache_tulis')->nullable();
            $table->integer('token_cache_baca')->nullable();
            // Selama dipesan: biaya maksimum yang ditahan. Sesudahnya: biaya yang dihitung.
            $table->bigInteger('biaya_mikro_usd');
            $table->string('status', 16);
            $table->timestamp('kedaluwarsa_pada');
            $table->timestamps();

            $table->index('user_id');
        });

        DB::statement("alter table pemakaian_ai add constraint pemakaian_ai_status_check check (status in ('dipesan', 'selesai', 'gagal', 'kedaluwarsa'))");
        DB::statement('alter table pemakaian_ai add constraint pemakaian_ai_biaya_check check (biaya_mikro_usd >= 0)');
        DB::statement("create index pemakaian_ai_dipesan_index on pemakaian_ai (kedaluwarsa_pada) where status = 'dipesan'");
    }

    public function down(): void
    {
        Schema::dropIfExists('pemakaian_ai');
    }
};
