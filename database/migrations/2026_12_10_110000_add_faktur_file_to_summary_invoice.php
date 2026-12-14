<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('summary_invoice', 'file_faktur')) {
            Schema::table('summary_invoice', function (Blueprint $table) {
                $table->string('file_faktur', 255)->nullable()->after('filename_proforma');
            });
        }

        if (!Schema::hasColumn('summary_invoice', 'faktur_released_at')) {
            Schema::table('summary_invoice', function (Blueprint $table) {
                $table->dateTime('faktur_released_at')->nullable()->after('file_faktur');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('summary_invoice', 'faktur_released_at')) {
            Schema::table('summary_invoice', function (Blueprint $table) {
                $table->dropColumn('faktur_released_at');
            });
        }

        if (Schema::hasColumn('summary_invoice', 'file_faktur')) {
            Schema::table('summary_invoice', function (Blueprint $table) {
                $table->dropColumn('file_faktur');
            });
        }
    }
};
