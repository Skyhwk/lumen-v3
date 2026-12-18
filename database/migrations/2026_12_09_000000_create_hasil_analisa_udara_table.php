<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateHasilAnalisaUdaraTable extends Migration
{
    public function up(): void
    {
        Schema::create('hasil_analisa_udara', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('id_data_kode_analisa')->nullable();
            $table->string('kode_analisa', 10)->nullable();
            $table->string('no_sampel', 100);
            $table->unsignedBigInteger('id_parameter');
            $table->string('nama_parameter');
            $table->unsignedBigInteger('id_stp')->nullable();
            $table->string('jenis_analisa', 100);
            $table->boolean('is_personal')->nullable();
            $table->string('jenis_pengujian', 100)->nullable();
            $table->unsignedInteger('percobaan_ke')->default(1);
            $table->string('tipe_percobaan', 30)->nullable();
            $table->json('input_analis');
            $table->json('hasil_analisa');
            $table->json('hasil_analisa_koreksi')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('created_by')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->string('updated_by')->nullable();
            $table->dateTime('updated_at')->nullable();
            $table->string('approved_atasan_by')->nullable();
            $table->dateTime('approved_atasan_at')->nullable();
            $table->string('approved_tc_by')->nullable();
            $table->dateTime('approved_tc_at')->nullable();
            $table->unsignedBigInteger('legacy_ws_value_udara_id')->nullable();
            $table->string('legacy_header_type', 100)->nullable();
            $table->unsignedBigInteger('legacy_header_id')->nullable();

            $table->index(
                ['no_sampel', 'id_parameter', 'is_active'],
                'hasil_analisa_udara_sampel_parameter_aktif_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hasil_analisa_udara');
    }
}
