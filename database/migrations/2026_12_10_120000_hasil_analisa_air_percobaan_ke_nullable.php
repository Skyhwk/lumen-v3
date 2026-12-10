<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class HasilAnalisaAirPercobaanKeNullable extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('hasil_analisa_air') || !Schema::hasColumn('hasil_analisa_air', 'percobaan_ke')) {
            return;
        }

        DB::statement('ALTER TABLE hasil_analisa_air MODIFY percobaan_ke INT UNSIGNED NULL DEFAULT NULL');

        if (Schema::hasColumn('hasil_analisa_air', 'jenis_pengujian')) {
            DB::table('hasil_analisa_air')
                ->where('jenis_pengujian', 'sample')
                ->where('percobaan_ke', 1)
                ->update(['percobaan_ke' => null]);
        }
    }

    public function down(): void
    {
        // Data produksi: tidak di-rollback.
    }
}