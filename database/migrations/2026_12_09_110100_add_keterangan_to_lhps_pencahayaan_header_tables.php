<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private array $tables = [
        'lhps_pencahayaan_header',
        'lhps_pencahayaan_header_history',
    ];

    public function up(): void
    {
        foreach ($this->tables as $tableName) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }

            if (!Schema::hasColumn($tableName, 'keterangan')) {
                Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                    if (Schema::hasColumn($tableName, 'regulasi_custom')) {
                        $table->text('keterangan')->nullable()->after('regulasi_custom');
                    } else {
                        $table->text('keterangan')->nullable();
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

            if (Schema::hasColumn($tableName, 'keterangan')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropColumn('keterangan');
                });
            }
        }
    }
};
