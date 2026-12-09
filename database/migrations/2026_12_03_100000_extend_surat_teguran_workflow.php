<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('surat_teguran_disipliner')) {
            return;
        }

        Schema::table('surat_teguran_disipliner', function (Blueprint $table) {
            if (!Schema::hasColumn('surat_teguran_disipliner', 'source')) {
                $table->string('source', 20)->default('manual')->after('status');
            }
            if (!Schema::hasColumn('surat_teguran_disipliner', 'bak_investigasi_id')) {
                $table->unsignedBigInteger('bak_investigasi_id')->nullable()->after('source');
            }
            if (!Schema::hasColumn('surat_teguran_disipliner', 'submitted_by')) {
                $table->string('submitted_by', 150)->nullable()->after('published_by');
            }
            if (!Schema::hasColumn('surat_teguran_disipliner', 'submitted_at')) {
                $table->timestamp('submitted_at')->nullable()->after('submitted_by');
            }
            if (!Schema::hasColumn('surat_teguran_disipliner', 'verified_by')) {
                $table->string('verified_by', 150)->nullable()->after('submitted_at');
            }
            if (!Schema::hasColumn('surat_teguran_disipliner', 'verified_at')) {
                $table->timestamp('verified_at')->nullable()->after('verified_by');
            }
            if (!Schema::hasColumn('surat_teguran_disipliner', 'void_by')) {
                $table->string('void_by', 150)->nullable()->after('verified_at');
            }
            if (!Schema::hasColumn('surat_teguran_disipliner', 'void_at')) {
                $table->timestamp('void_at')->nullable()->after('void_by');
            }
            if (!Schema::hasColumn('surat_teguran_disipliner', 'void_reason')) {
                $table->string('void_reason', 500)->nullable()->after('void_at');
            }
            if (!Schema::hasColumn('surat_teguran_disipliner', 'arsip_ttd_basah')) {
                $table->longText('arsip_ttd_basah')->nullable()->comment('JSON daftar nama file arsip TTD basah');
            }
        });

        // Data lama: draft siap pengesahan → antre verifikasi SPV.
        DB::table('surat_teguran_disipliner')
            ->where('is_active', true)
            ->where('status', 'draft')
            ->update(['status' => 'menunggu_verifikasi']);
    }

    public function down(): void
    {
        if (!Schema::hasTable('surat_teguran_disipliner')) {
            return;
        }

        Schema::table('surat_teguran_disipliner', function (Blueprint $table) {
            foreach (
                [
                    'arsip_ttd_basah',
                    'void_reason',
                    'void_at',
                    'void_by',
                    'verified_at',
                    'verified_by',
                    'submitted_at',
                    'submitted_by',
                    'bak_investigasi_id',
                    'source',
                ] as $col
            ) {
                if (Schema::hasColumn('surat_teguran_disipliner', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};