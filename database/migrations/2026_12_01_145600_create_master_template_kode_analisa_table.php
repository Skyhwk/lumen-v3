<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('master_template_kode_analisa', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->char('kode_analisa', 3);
            $table->string('nama_kategori', 255);
            $table->json('nama_parameter')->nullable();
            $table->text('keterangan')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('created_by', 255)->nullable();
            $table->dateTime('created_at')->nullable();
            $table->string('updated_by', 255)->nullable();
            $table->dateTime('updated_at')->nullable();

            $table->char('kode_analisa_aktif', 3)
                ->nullable()
                ->storedAs('IF(`is_active` = 1, `kode_analisa`, NULL)');
            $table->unique('kode_analisa_aktif', 'master_template_kode_analisa_kode_aktif_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('master_template_kode_analisa');
    }
};
