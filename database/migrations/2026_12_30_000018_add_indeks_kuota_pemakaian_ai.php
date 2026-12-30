<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Untuk hitungan kuota chat.
        DB::statement("create index pemakaian_ai_kuota_index on pemakaian_ai (user_id, created_at) where tujuan = 'chat'");
    }

    public function down(): void
    {
        DB::statement('drop index if exists pemakaian_ai_kuota_index');
    }
};
