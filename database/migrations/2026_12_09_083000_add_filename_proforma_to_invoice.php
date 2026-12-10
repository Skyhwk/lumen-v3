<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('invoice', 'filename_proforma')) {
            Schema::table('invoice', function (Blueprint $table) {
                $table->string('filename_proforma', 255)->nullable()->after('filename');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('invoice', 'filename_proforma')) {
            Schema::table('invoice', function (Blueprint $table) {
                $table->dropColumn('filename_proforma');
            });
        }
    }
};
