<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('master_template_kode_analisa')) {
            return;
        }

        Schema::table('master_template_kode_analisa', function (Blueprint $table) {
            $table->dropUnique('master_template_kode_analisa_kode_unique');
        });

        Schema::table('master_template_kode_analisa', function (Blueprint $table) {
            $table->char('kode_analisa_aktif', 3)
                ->nullable()
                ->storedAs('IF(`deleted_at` IS NULL, `kode_analisa`, NULL)');
            $table->unique('kode_analisa_aktif', 'master_template_kode_analisa_kode_aktif_unique');
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('master_template_kode_analisa')) {
            return;
        }

        Schema::table('master_template_kode_analisa', function (Blueprint $table) {
            $table->dropUnique('master_template_kode_analisa_kode_aktif_unique');
            $table->dropColumn('kode_analisa_aktif');
            $table->unique('kode_analisa', 'master_template_kode_analisa_kode_unique');
        });
    }
};
