<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private array $tables = [
        'lhps_pencahayaan_detail',
        'lhps_pencahayaan_custom',
        'lhps_pencahayaan_detail_history',
    ];

    public function up(): void
    {
        foreach ($this->tables as $tableName) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }

            if (!Schema::hasColumn($tableName, 'attr')) {
                Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                    if (Schema::hasColumn($tableName, 'hasil_uji')) {
                        $table->string('attr', 20)->nullable()->after('hasil_uji');
                    } else {
                        $table->string('attr', 20)->nullable();
                    }
                });
            }
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $tableName) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }

            if (Schema::hasColumn($tableName, 'attr')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropColumn('attr');
                });
            }
        }
    }
};
