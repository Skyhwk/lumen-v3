<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('surat_teguran_disipliner')) {
            return;
        }

        Schema::table('surat_teguran_disipliner', function (Blueprint $table) {
            if (!Schema::hasColumn('surat_teguran_disipliner', 'file_path_manual')) {
                $table->text('file_path_manual')->nullable()->after('file_path');
            }
            if (!Schema::hasColumn('surat_teguran_disipliner', 'nama_berkas_manual')) {
                $table->string('nama_berkas_manual', 255)->nullable()->after('nama_berkas');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('surat_teguran_disipliner')) {
            return;
        }

        Schema::table('surat_teguran_disipliner', function (Blueprint $table) {
            if (Schema::hasColumn('surat_teguran_disipliner', 'file_path_manual')) {
                $table->dropColumn('file_path_manual');
            }
            if (Schema::hasColumn('surat_teguran_disipliner', 'nama_berkas_manual')) {
                $table->dropColumn('nama_berkas_manual');
            }
        });
    }
};
