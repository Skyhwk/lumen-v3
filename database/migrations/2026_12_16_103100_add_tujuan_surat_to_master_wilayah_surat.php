<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddTujuanSuratToMasterWilayahSurat extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('master_wilayah_surat')) {
            return;
        }

        if (Schema::hasColumn('master_wilayah_surat', 'tujuan_surat')) {
            return;
        }

        Schema::table('master_wilayah_surat', function (Blueprint $table) {
            $column = $table->text('tujuan_surat')->nullable();

            if (Schema::hasColumn('master_wilayah_surat', 'wilayah_pelanggan')) {
                $column->after('wilayah_pelanggan');
            }
        });
    }

    public function down()
    {
        if (!Schema::hasTable('master_wilayah_surat')) {
            return;
        }

        if (Schema::hasColumn('master_wilayah_surat', 'tujuan_surat')) {
            Schema::table('master_wilayah_surat', function (Blueprint $table) {
                $table->dropColumn('tujuan_surat');
            });
        }
    }
}
