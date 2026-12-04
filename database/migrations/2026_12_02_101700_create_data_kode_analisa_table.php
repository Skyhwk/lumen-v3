<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('data_kode_analisa')) {
            Schema::create('data_kode_analisa', function (Blueprint $table) {
                $table->id();
                $table->string('no_sampel', 100);
                $table->string('jenis_botol', 100);
                $table->unsignedInteger('id_parameter');
                $table->string('nama_parameter', 255);
                $table->string('kode_analisa', 10);
                $table->string('no_urut', 10);
                $table->date('tanggal_scanned');
                $table->timestamps();

                $table->unique(
                    ['no_sampel', 'jenis_botol', 'id_parameter'],
                    'uk_dka_sampel_botol_parameter'
                );
                $table->unique(
                    ['kode_analisa', 'tanggal_scanned', 'no_urut'],
                    'uk_dka_kode_tanggal_urut'
                );
                $table->index(['no_sampel', 'id_parameter'], 'idx_dka_sampel_parameter');
                $table->index(['kode_analisa', 'tanggal_scanned'], 'idx_dka_kode_tanggal');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('data_kode_analisa');
    }
};
