<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('summary_invoice', 'is_proforma_invoice')) {
            Schema::table('summary_invoice', function (Blueprint $table) {
                $table->tinyInteger('is_proforma_invoice')->default(0)->after('no_proforma_invoice');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('summary_invoice', 'is_proforma_invoice')) {
            Schema::table('summary_invoice', function (Blueprint $table) {
                $table->dropColumn('is_proforma_invoice');
            });
        }
    }
};
