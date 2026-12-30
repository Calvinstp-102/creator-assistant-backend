<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kalender_item', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('judul', 200);
            $table->date('jadwal_pada')->nullable();
            $table->string('status', 16)->default('ide');
            $table->date('terbit_pada')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status', 'terbit_pada']);
        });

        DB::statement("alter table kalender_item add constraint kalender_item_status_check check (status in ('ide', 'dijadwalkan', 'terbit', 'batal'))");
        DB::statement("alter table kalender_item add constraint kalender_item_terbit_check check ((status = 'terbit') = (terbit_pada is not null))");
    }

    public function down(): void
    {
        Schema::dropIfExists('kalender_item');
    }
};
