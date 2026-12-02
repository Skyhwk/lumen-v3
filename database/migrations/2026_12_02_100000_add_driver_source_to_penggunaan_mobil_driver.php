<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('penggunaan_mobil_driver')) {
            return;
        }

        if (Schema::hasColumn('penggunaan_mobil_driver', 'driver_source')) {
            return;
        }

        Schema::table('penggunaan_mobil_driver', function (Blueprint $table) {
            $table->string('driver_source', 20)->nullable()->after('driver_id');
            $table->index('driver_source');
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('penggunaan_mobil_driver')) {
            return;
        }

        if (!Schema::hasColumn('penggunaan_mobil_driver', 'driver_source')) {
            return;
        }

        Schema::table('penggunaan_mobil_driver', function (Blueprint $table) {
            $table->dropIndex(['driver_source']);
            $table->dropColumn('driver_source');
        });
    }
};
