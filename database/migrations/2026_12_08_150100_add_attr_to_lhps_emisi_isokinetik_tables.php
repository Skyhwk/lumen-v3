<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddAttrToLhpsEmisiIsokinetikTables extends Migration
{
    /**
     * Samakan kolom attr dengan draft air / ESTB (varchar 20, nullable).
     */
    public function up()
    {
        $tables = [
            'lhps_emisi_isokinetik_detail',
            'lhps_emisi_isokinetik_custom',
            'lhps_emisi_isokinetik_detail_history',
        ];

        foreach ($tables as $table) {
            if (!Schema::hasTable($table) || Schema::hasColumn($table, 'attr')) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($table) {
                if (Schema::hasColumn($table, 'akr')) {
                    $blueprint->string('attr', 20)->nullable()->after('akr');
                } else {
                    $blueprint->string('attr', 20)->nullable();
                }
            });
        }
    }

    public function down()
    {
        $tables = [
            'lhps_emisi_isokinetik_detail',
            'lhps_emisi_isokinetik_custom',
            'lhps_emisi_isokinetik_detail_history',
        ];

        foreach ($tables as $table) {
            if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'attr')) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropColumn('attr');
            });
        }
    }
}
