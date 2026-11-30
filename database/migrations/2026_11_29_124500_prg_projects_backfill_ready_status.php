<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('prg_projects')) {
            return;
        }

        DB::table('prg_projects')
            ->where('status', 'draft')
            ->update(['status' => 'ready']);
    }

    public function down(): void
    {
        // tidak mengembalikan draft — alur baru tanpa draft
    }
};