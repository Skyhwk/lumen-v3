<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('bak_investigasi')) {
            return;
        }

        Schema::table('bak_investigasi', function (Blueprint $table) {
            if (!Schema::hasColumn('bak_investigasi', 'sanksi_st_karyawan_ids')) {
                $table->text('sanksi_st_karyawan_ids')->nullable()->after('sanksi_surat_teguran_id');
            }
            if (!Schema::hasColumn('bak_investigasi', 'sanksi_sp_karyawan_ids')) {
                $after = Schema::hasColumn('bak_investigasi', 'sanksi_surat_peringatan_id')
                    ? 'sanksi_surat_peringatan_id'
                    : 'sanksi_st_karyawan_ids';
                $table->text('sanksi_sp_karyawan_ids')->nullable()->after($after);
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('bak_investigasi')) {
            return;
        }

        Schema::table('bak_investigasi', function (Blueprint $table) {
            foreach (['sanksi_st_karyawan_ids', 'sanksi_sp_karyawan_ids'] as $col) {
                if (Schema::hasColumn('bak_investigasi', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
