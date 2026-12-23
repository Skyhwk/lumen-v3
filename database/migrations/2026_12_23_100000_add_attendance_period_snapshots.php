<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddAttendancePeriodSnapshots extends Migration
{
    public function up()
    {
        if (!Schema::hasColumn('pengaturan_hari_kerja_absensi', 'periode_sebelumnya')) {
            Schema::table('pengaturan_hari_kerja_absensi', function (Blueprint $table) {
                $table->json('periode_sebelumnya')->nullable();
            });
        }
        if (!Schema::hasColumn('rekap_masuk_kerja', 'workday_snapshot')) {
            Schema::table('rekap_masuk_kerja', function (Blueprint $table) {
                $table->json('workday_snapshot')->nullable();
            });
        }
    }

    public function down()
    {
        Schema::table('rekap_masuk_kerja', function (Blueprint $table) {
            $table->dropColumn('workday_snapshot');
        });
        Schema::table('pengaturan_hari_kerja_absensi', function (Blueprint $table) {
            $table->dropColumn('periode_sebelumnya');
        });
    }
}
