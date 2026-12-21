<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreatePengaturanHariKerjaAbsensiTable extends Migration
{
    public function up()
    {
        if (Schema::hasTable('pengaturan_hari_kerja_absensi')) {
            return;
        }

        Schema::create('pengaturan_hari_kerja_absensi', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('id_divisi')->nullable()->comment('Snapshot divisi jabatan saat pengaturan dibuat');
            $table->unsignedBigInteger('id_jabatan');
            $table->string('pola_hari_kerja', 20)->comment('senin_jumat | senin_sabtu | shift');
            $table->date('berlaku_mulai')->comment('Tanggal 1 pada bulan mulai berlaku');
            $table->date('berlaku_sampai')->nullable()->comment('Tanggal 1 pada bulan terakhir berlaku; NULL = berlaku seterusnya');
            $table->text('keterangan')->nullable();
            $table->unsignedBigInteger('id_pengaturan_sebelumnya')->nullable()->comment('Pengaturan yang diakhiri oleh Change Rule');
            $table->boolean('is_active')->default(1)->comment('0 = dibatalkan (Delete)');
            $table->string('created_by', 255)->nullable();
            $table->dateTime('created_at')->nullable();
            $table->string('updated_by', 255)->nullable();
            $table->dateTime('updated_at')->nullable();
            $table->string('deleted_by', 255)->nullable();
            $table->dateTime('deleted_at')->nullable();

            $table->index(['id_jabatan', 'is_active', 'berlaku_mulai'], 'phka_jabatan_aktif_mulai_idx');
            $table->index('id_divisi', 'phka_divisi_idx');
            $table->index('id_pengaturan_sebelumnya', 'phka_sebelumnya_idx');
        });
    }

    public function down()
    {
        Schema::dropIfExists('pengaturan_hari_kerja_absensi');
    }
}
