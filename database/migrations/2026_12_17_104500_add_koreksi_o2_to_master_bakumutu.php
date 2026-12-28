<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddKoreksiO2ToMasterBakumutu extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('master_bakumutu')) {
            return;
        }

        if (Schema::hasColumn('master_bakumutu', 'koreksi_o2')) {
            return;
        }

        Schema::table('master_bakumutu', function (Blueprint $table) {
            $column = $table->decimal('koreksi_o2', 12, 4)->nullable();

            if (Schema::hasColumn('master_bakumutu', 'akreditasi')) {
                $column->after('akreditasi');
            }
        });
    }

    public function down()
    {
        if (!Schema::hasTable('master_bakumutu')) {
            return;
        }

        if (Schema::hasColumn('master_bakumutu', 'koreksi_o2')) {
            Schema::table('master_bakumutu', function (Blueprint $table) {
                $table->dropColumn('koreksi_o2');
            });
        }
    }
}
