<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddSourceColumnsToHasilAnalisaAirTable extends Migration
{
    private const SOURCE_INDEX = 'hasil_analisa_air_source_unique';

    public function up(): void
    {
        Schema::table('hasil_analisa_air', function (Blueprint $table) {
            $table->string('source_table', 100)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->unique(['source_table', 'source_id'], self::SOURCE_INDEX);
        });
    }

    public function down(): void
    {
        Schema::table('hasil_analisa_air', function (Blueprint $table) {
            $table->dropUnique(self::SOURCE_INDEX);
            $table->dropColumn(['source_table', 'source_id']);
        });
    }
}
