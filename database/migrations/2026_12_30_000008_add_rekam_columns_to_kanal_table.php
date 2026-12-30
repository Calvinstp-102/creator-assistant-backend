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
            $table->timestamp('izin_dicek_pada')->nullable();
            $table->timestamp('direkam_pada')->nullable();
        });

        DB::statement("alter table kanal add constraint kanal_status_check check (status in ('aktif', 'terputus'))");
    }

    public function down(): void
    {
        DB::statement('alter table kanal drop constraint kanal_status_check');

        Schema::table('kanal', function (Blueprint $table) {
            $table->dropColumn(['izin_dicek_pada', 'direkam_pada']);
        });
    }
};
