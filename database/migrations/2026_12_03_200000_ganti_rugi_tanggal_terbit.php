<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class GantiRugiTanggalTerbit extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('surat_pernyataan_ganti_rugi_disipliner')) {
            return;
        }

        Schema::table('surat_pernyataan_ganti_rugi_disipliner', function (Blueprint $table) {
            if (!Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'tanggal_terbit')) {
                $table->date('tanggal_terbit')->nullable()->after('nomor_surat');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('surat_pernyataan_ganti_rugi_disipliner')) {
            return;
        }

        Schema::table('surat_pernyataan_ganti_rugi_disipliner', function (Blueprint $table) {
            if (Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'tanggal_terbit')) {
                $table->dropColumn('tanggal_terbit');
            }
        });
    }
}