<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateHasilAnalisaAirTable extends Migration
{
    public function up(): void
    {
        Schema::create('hasil_analisa_air', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('id_data_kode_analisa')->nullable();
            $table->string('no_sampel', 100);
            $table->unsignedBigInteger('id_parameter')->nullable();
            $table->string('nama_parameter');
            $table->unsignedBigInteger('id_stp')->nullable();
            $table->string('jenis_pengujian', 100)->nullable();
            $table->unsignedInteger('percobaan_ke')->default(1);
            $table->json('input_analis');
            $table->string('hasil_analisa')->nullable();
            $table->string('approved_atasan_by')->nullable();
            $table->dateTime('approved_atasan_at')->nullable();
            $table->string('approved_tc_by')->nullable();
            $table->dateTime('approved_tc_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('created_by')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->string('updated_by')->nullable();
            $table->dateTime('updated_at')->nullable();

            $table->unique(
                ['id_data_kode_analisa', 'percobaan_ke'],
                'hasil_analisa_air_kode_percobaan_unique'
            );
            $table->index(
                ['no_sampel', 'id_parameter', 'is_active'],
                'hasil_analisa_air_sampel_parameter_aktif_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hasil_analisa_air');
    }
}
