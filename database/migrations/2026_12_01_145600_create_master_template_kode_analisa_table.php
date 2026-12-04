<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('master_template_kode_analisa')) {
            return;
        }

        Schema::create('master_template_kode_analisa', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->char('kode_analisa', 3);
            $table->string('nama_kategori', 255);
            $table->json('nama_parameter')->nullable();
            $table->text('keterangan')->nullable();
            $table->string('created_by', 255)->nullable();
            $table->dateTime('created_at')->nullable();
            $table->string('updated_by', 255)->nullable();
            $table->dateTime('updated_at')->nullable();
            $table->string('deleted_by', 255)->nullable();
            $table->dateTime('deleted_at')->nullable();

            $table->unique('kode_analisa', 'master_template_kode_analisa_kode_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('master_template_kode_analisa');
    }
};
