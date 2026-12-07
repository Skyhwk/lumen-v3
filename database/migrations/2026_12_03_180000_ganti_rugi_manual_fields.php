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
            if (!Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'punya_case_code')) {
                $table->boolean('punya_case_code')->default(false)->after('case_code');
            }
            if (!Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'jenis_objek_ganti_rugi')) {
                $table->string('jenis_objek_ganti_rugi', 20)->nullable()->after('nominal_ganti_rugi');
            }
            if (!Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'jenis_aset')) {
                $table->string('jenis_aset', 255)->nullable()->after('jenis_objek_ganti_rugi');
            }
            if (!Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'nomor_aset')) {
                $table->string('nomor_aset', 100)->nullable()->after('jenis_aset');
            }
            if (!Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'uraian_objek_lainnya')) {
                $table->text('uraian_objek_lainnya')->nullable()->after('nomor_aset');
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
                'uraian_objek_lainnya',
                'nomor_aset',
                'jenis_aset',
                'jenis_objek_ganti_rugi',
                'punya_case_code',
            ] as $col) {
                if (Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};