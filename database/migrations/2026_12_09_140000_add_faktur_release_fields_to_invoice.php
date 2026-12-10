<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('invoice', 'faktur_released_at')) {
            Schema::table('invoice', function (Blueprint $table) {
                $table->dateTime('faktur_released_at')->nullable()->after('file_faktur');
            });
        }

        if (!Schema::hasColumn('invoice', 'faktur_released_by')) {
            Schema::table('invoice', function (Blueprint $table) {
                $table->string('faktur_released_by', 150)->nullable()->after('faktur_released_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('invoice', 'faktur_released_by')) {
            Schema::table('invoice', function (Blueprint $table) {
                $table->dropColumn('faktur_released_by');
            });
        }

        if (Schema::hasColumn('invoice', 'faktur_released_at')) {
            Schema::table('invoice', function (Blueprint $table) {
                $table->dropColumn('faktur_released_at');
            });
        }
    }
};
