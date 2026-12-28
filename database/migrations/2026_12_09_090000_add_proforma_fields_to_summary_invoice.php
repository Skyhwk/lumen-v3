<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('summary_invoice', 'no_proforma_invoice')) {
            Schema::table('summary_invoice', function (Blueprint $table) {
                $table->string('no_proforma_invoice', 50)->nullable()->after('no_invoice');
            });
        }

        if (!Schema::hasColumn('summary_invoice', 'filename_proforma')) {
            Schema::table('summary_invoice', function (Blueprint $table) {
                $table->string('filename_proforma', 255)->nullable()->after('filename');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('summary_invoice', 'filename_proforma')) {
            Schema::table('summary_invoice', function (Blueprint $table) {
                $table->dropColumn('filename_proforma');
            });
        }

        if (Schema::hasColumn('summary_invoice', 'no_proforma_invoice')) {
            Schema::table('summary_invoice', function (Blueprint $table) {
                $table->dropColumn('no_proforma_invoice');
            });
        }
    }
};
