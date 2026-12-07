<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('thr_header')) {
            Schema::create('thr_header', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('no_document', 50)->unique();
                $table->unsignedSmallInteger('tahun');
                $table->string('jenis_thr', 30);
                $table->string('pilihan', 100);
                $table->string('status', 20)->default('DRAFT');
                $table->text('keterangan')->nullable();
                $table->boolean('is_active')->default(true);
                $table->boolean('is_finalize')->default(false);
                $table->string('created_by', 150)->nullable();
                $table->dateTime('created_at')->nullable();
                $table->string('updated_by', 150)->nullable();
                $table->dateTime('updated_at')->nullable();
                $table->string('finalized_by', 150)->nullable();
                $table->dateTime('finalized_at')->nullable();
                $table->string('deleted_by', 150)->nullable();
                $table->dateTime('deleted_at')->nullable();

                $table->index(['tahun', 'jenis_thr', 'is_active']);
                $table->index(['status', 'is_active']);
            });
        }

        if (!Schema::hasTable('thr_detail')) {
            Schema::create('thr_detail', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('thr_header_id');
                $table->unsignedBigInteger('id_karyawan');
                $table->string('nik_karyawan', 50)->nullable();
                $table->string('nama_karyawan', 150)->nullable();
                $table->string('status_kerja', 50)->nullable();
                $table->string('masa_kerja', 100)->nullable();
                $table->unsignedInteger('masa_kerja_bulan')->default(0);
                $table->decimal('gaji_pokok', 15, 2)->default(0);
                $table->decimal('thr_sebelum_potongan', 15, 2)->default(0);
                $table->decimal('potongan', 15, 2)->default(0);
                $table->decimal('jumlah_thr', 15, 2)->default(0);
                $table->string('nama_bank', 100)->nullable();
                $table->string('no_rekening', 50)->nullable();
                $table->boolean('is_active')->default(true);
                $table->string('created_by', 150)->nullable();
                $table->dateTime('created_at')->nullable();
                $table->string('updated_by', 150)->nullable();
                $table->dateTime('updated_at')->nullable();

                $table->unique(['thr_header_id', 'id_karyawan'], 'thr_detail_header_karyawan_unique');
                $table->index(['thr_header_id', 'is_active']);
                $table->index('id_karyawan');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('thr_detail');
        Schema::dropIfExists('thr_header');
    }
};
