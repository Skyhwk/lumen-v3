<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('data_kode_analisa', 'scanned_by')) {
            Schema::table('data_kode_analisa', function (Blueprint $table) {
                $table->string('scanned_by', 100)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('data_kode_analisa', 'scanned_by')) {
            Schema::table('data_kode_analisa', function (Blueprint $table) {
                $table->dropColumn('scanned_by');
            });
        }
    }
};
