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
            if (!Schema::hasColumn('bak_investigasi', 'sanksi_gr_karyawan_ids')) {
                $after = Schema::hasColumn('bak_investigasi', 'sanksi_sp_karyawan_ids')
                    ? 'sanksi_sp_karyawan_ids'
                    : (Schema::hasColumn('bak_investigasi', 'sanksi_ganti_rugi')
                        ? 'sanksi_ganti_rugi'
                        : 'sanksi_sp');
                $table->text('sanksi_gr_karyawan_ids')->nullable()->after($after);
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('bak_investigasi') || !Schema::hasColumn('bak_investigasi', 'sanksi_gr_karyawan_ids')) {
            return;
        }

        Schema::table('bak_investigasi', function (Blueprint $table) {
            $table->dropColumn('sanksi_gr_karyawan_ids');
        });
    }
};
