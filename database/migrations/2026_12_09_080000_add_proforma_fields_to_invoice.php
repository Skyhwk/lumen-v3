<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('invoice', 'no_proforma_invoice')) {
            Schema::table('invoice', function (Blueprint $table) {
                $table->string('no_proforma_invoice', 50)->nullable()->after('no_invoice');
            });
        }

        if (!Schema::hasColumn('invoice', 'is_proforma_invoice')) {
            Schema::table('invoice', function (Blueprint $table) {
                $table->tinyInteger('is_proforma_invoice')->default(0)->after('no_proforma_invoice');
            });
        }

        // Pastikan default DB untuk insert tanpa kolom eksplisit.
        DB::statement('ALTER TABLE invoice MODIFY COLUMN is_proforma_invoice TINYINT NOT NULL DEFAULT 0');
    }

    public function down(): void
    {
        if (Schema::hasColumn('invoice', 'is_proforma_invoice')) {
            Schema::table('invoice', function (Blueprint $table) {
                $table->dropColumn('is_proforma_invoice');
            });
        }

        if (Schema::hasColumn('invoice', 'no_proforma_invoice')) {
            Schema::table('invoice', function (Blueprint $table) {
                $table->dropColumn('no_proforma_invoice');
            });
        }
    }
};
