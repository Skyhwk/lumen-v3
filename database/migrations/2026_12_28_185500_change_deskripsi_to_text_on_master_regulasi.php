<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('master_regulasi', 'deskripsi')) {
            return;
        }

        DB::statement('ALTER TABLE master_regulasi MODIFY deskripsi TEXT NULL');
    }

    /** Gagal (tanpa memotong data) bila sudah ada deskripsi lebih dari 150 karakter. */
    public function down(): void
    {
        if (!Schema::hasColumn('master_regulasi', 'deskripsi')) {
            return;
        }

        DB::statement('ALTER TABLE master_regulasi MODIFY deskripsi VARCHAR(150) NULL');
    }
};
