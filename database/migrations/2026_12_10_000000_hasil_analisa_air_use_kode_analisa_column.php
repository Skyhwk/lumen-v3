<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class HasilAnalisaAirUseKodeAnalisaColumn extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('hasil_analisa_air')) {
            return;
        }

        Schema::table('hasil_analisa_air', function (Blueprint $table) {
            if (!Schema::hasColumn('hasil_analisa_air', 'kode_analisa')) {
                $table->string('kode_analisa', 32)->nullable()->after('id');
            }
        });

        try {
            Schema::table('hasil_analisa_air', function (Blueprint $table) {
                $table->dropUnique('hasil_analisa_air_kode_percobaan_unique');
            });
        } catch (\Throwable $e) {
            // Index lama (id_data_kode_analisa) tidak ada atau sudah dihapus.
        }

        try {
            Schema::table('hasil_analisa_air', function (Blueprint $table) {
                $table->unique(
                    ['kode_analisa', 'percobaan_ke'],
                    'hasil_analisa_air_kode_percobaan_unique'
                );
            });
        } catch (\Throwable $e) {
            // Unique baru sudah ada.
        }
    }

    public function down(): void
    {
        // Tidak di-rollback agar data produksi tetap konsisten.
    }
}