<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ws_value_udara')) {
            return;
        }

        Schema::table('ws_value_udara', function (Blueprint $table) {
            if (! Schema::hasColumn('ws_value_udara', 'Va')) {
                $table->string('Va', 23)->nullable()->after('Vs');
            }
            if (! Schema::hasColumn('ws_value_udara', 'input_koreksi')) {
                $table->string('input_koreksi', 50)->nullable()->after('Va');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('ws_value_udara')) {
            return;
        }

        Schema::table('ws_value_udara', function (Blueprint $table) {
            if (Schema::hasColumn('ws_value_udara', 'input_koreksi')) {
                $table->dropColumn('input_koreksi');
            }
            if (Schema::hasColumn('ws_value_udara', 'Va')) {
                $table->dropColumn('Va');
            }
        });
    }
};