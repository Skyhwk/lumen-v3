<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('invoice', 'meta_history')) {
            Schema::table('invoice', function (Blueprint $table) {
                $table->longText('meta_history')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('invoice', 'meta_history')) {
            Schema::table('invoice', function (Blueprint $table) {
                $table->dropColumn('meta_history');
            });
        }
    }
};
