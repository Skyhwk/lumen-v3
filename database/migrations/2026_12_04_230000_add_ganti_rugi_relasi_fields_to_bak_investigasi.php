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
            $after = Schema::hasColumn('bak_investigasi', 'sanksi_gr_karyawan_ids')
                ? 'sanksi_gr_karyawan_ids'
                : (Schema::hasColumn('bak_investigasi', 'sanksi_ganti_rugi_detail')
                    ? 'sanksi_ganti_rugi_detail'
                    : 'sanksi_ganti_rugi');

            if (!Schema::hasColumn('bak_investigasi', 'sanksi_gr_st_karyawan_ids')) {
                $table->text('sanksi_gr_st_karyawan_ids')->nullable()->after($after);
                $after = 'sanksi_gr_st_karyawan_ids';
            }
            if (!Schema::hasColumn('bak_investigasi', 'sanksi_gr_sp_karyawan_ids')) {
                $table->text('sanksi_gr_sp_karyawan_ids')->nullable()->after($after);
                $after = 'sanksi_gr_sp_karyawan_ids';
            }
            if (!Schema::hasColumn('bak_investigasi', 'sanksi_gr_harga_dasar_barang')) {
                $table->decimal('sanksi_gr_harga_dasar_barang', 18, 2)->nullable()->after($after);
                $after = 'sanksi_gr_harga_dasar_barang';
            }
            if (!Schema::hasColumn('bak_investigasi', 'sanksi_gr_persentase')) {
                $table->decimal('sanksi_gr_persentase', 8, 2)->nullable()->after($after);
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('bak_investigasi')) {
            return;
        }

        Schema::table('bak_investigasi', function (Blueprint $table) {
            foreach ([
                'sanksi_gr_st_karyawan_ids',
                'sanksi_gr_sp_karyawan_ids',
                'sanksi_gr_harga_dasar_barang',
                'sanksi_gr_persentase',
            ] as $col) {
                if (Schema::hasColumn('bak_investigasi', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
