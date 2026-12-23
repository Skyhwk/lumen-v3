<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddNoteMigrasiToHasilAnalisaUdara extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('hasil_analisa_udara')) {
            return;
        }

        if (Schema::hasColumn('hasil_analisa_udara', 'note_migrasi')) {
            return;
        }

        Schema::table('hasil_analisa_udara', function (Blueprint $table) {
            $column = $table->json('note_migrasi')->nullable();

            if (Schema::hasColumn('hasil_analisa_udara', 'note')) {
                $column->after('note');
            }
        });
    }

    public function down()
    {
        if (!Schema::hasTable('hasil_analisa_udara')) {
            return;
        }

        if (Schema::hasColumn('hasil_analisa_udara', 'note_migrasi')) {
            Schema::table('hasil_analisa_udara', function (Blueprint $table) {
                $table->dropColumn('note_migrasi');
            });
        }
    }
}
