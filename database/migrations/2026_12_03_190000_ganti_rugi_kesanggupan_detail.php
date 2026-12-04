<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class GantiRugiKesanggupanDetail extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('surat_pernyataan_ganti_rugi_disipliner')) {
            return;
        }

        Schema::table('surat_pernyataan_ganti_rugi_disipliner', function (Blueprint $table) {
            if (!Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'bulan_upah')) {
                $table->string('bulan_upah', 7)->nullable()->after('sumber_pembayaran');
            }
            if (!Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'tanggal_mulai_bertahap')) {
                $table->date('tanggal_mulai_bertahap')->nullable()->after('tanggal_bayar_penuh');
            }
            if (!Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'tanggal_akhir_bertahap')) {
                $table->date('tanggal_akhir_bertahap')->nullable()->after('tanggal_mulai_bertahap');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('surat_pernyataan_ganti_rugi_disipliner')) {
            return;
        }

        Schema::table('surat_pernyataan_ganti_rugi_disipliner', function (Blueprint $table) {
            foreach (['tanggal_akhir_bertahap', 'tanggal_mulai_bertahap', 'bulan_upah'] as $col) {
                if (Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
}