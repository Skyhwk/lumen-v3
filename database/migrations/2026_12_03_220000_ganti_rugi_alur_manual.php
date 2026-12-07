<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('surat_pernyataan_ganti_rugi_disipliner')) {
            return;
        }

        Schema::table('surat_pernyataan_ganti_rugi_disipliner', function (Blueprint $table) {
            if (!Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'todo_dilengkapi_at')) {
                $table->timestamp('todo_dilengkapi_at')->nullable()->after('status');
            }
            if (!Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'arsip_kesanggupan_path')) {
                $table->string('arsip_kesanggupan_path', 255)->nullable()->after('file_size');
            }
            if (!Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'arsip_kesanggupan_name')) {
                $table->string('arsip_kesanggupan_name', 255)->nullable()->after('arsip_kesanggupan_path');
            }
            if (!Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'void_reason')) {
                $table->string('void_reason', 500)->nullable()->after('updated_by');
            }
            if (!Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'void_by')) {
                $table->string('void_by', 150)->nullable()->after('void_reason');
            }
            if (!Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'void_at')) {
                $table->timestamp('void_at')->nullable()->after('void_by');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('surat_pernyataan_ganti_rugi_disipliner')) {
            return;
        }

        Schema::table('surat_pernyataan_ganti_rugi_disipliner', function (Blueprint $table) {
            foreach ([
                'todo_dilengkapi_at',
                'arsip_kesanggupan_path',
                'arsip_kesanggupan_name',
                'void_reason',
                'void_by',
                'void_at',
            ] as $col) {
                if (Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
