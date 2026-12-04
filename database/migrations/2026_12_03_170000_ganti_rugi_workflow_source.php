<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('surat_pernyataan_ganti_rugi_disipliner')) {
            return;
        }

        Schema::table('surat_pernyataan_ganti_rugi_disipliner', function (Blueprint $table) {
            if (!Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'source')) {
                $table->string('source', 30)->nullable()->after('case_code');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('surat_pernyataan_ganti_rugi_disipliner')) {
            return;
        }

        Schema::table('surat_pernyataan_ganti_rugi_disipliner', function (Blueprint $table) {
            if (Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'source')) {
                $table->dropColumn('source');
            }
        });
    }
};