<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('penanggung_jawab_dokumen_karyawan')) {
            return;
        }

        if (!Schema::hasColumn('penanggung_jawab_dokumen_karyawan', 'mulai_berlaku')) {
            Schema::table('penanggung_jawab_dokumen_karyawan', function (Blueprint $table) {
                $table->date('mulai_berlaku')->nullable()->after('jabatan');
            });
        }
    }

    public function down(): void
    {
        if (
            Schema::hasTable('penanggung_jawab_dokumen_karyawan')
            && Schema::hasColumn('penanggung_jawab_dokumen_karyawan', 'mulai_berlaku')
        ) {
            Schema::table('penanggung_jawab_dokumen_karyawan', function (Blueprint $table) {
                $table->dropColumn('mulai_berlaku');
            });
        }
    }
};
