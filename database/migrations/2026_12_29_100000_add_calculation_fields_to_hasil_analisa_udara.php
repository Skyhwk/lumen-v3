<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AddCalculationFieldsToHasilAnalisaUdara extends Migration
{
    public function up(): void
    {
        // Fail instead of copying the production table if instant ADD is unavailable.
        DB::statement('ALTER TABLE hasil_analisa_udara
            ADD COLUMN data_perhitungan JSON NULL,
            ADD COLUMN tipe_koreksi INT NULL,
            ALGORITHM=INSTANT');
    }

    public function down(): void
    {
        Schema::table('hasil_analisa_udara', function ($table) {
            $table->dropColumn(['data_perhitungan', 'tipe_koreksi']);
        });
    }
}
