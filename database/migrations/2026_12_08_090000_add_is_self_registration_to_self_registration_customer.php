<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('self_registration_customer', 'is_self_registration')) {
            Schema::table('self_registration_customer', function (Blueprint $table) {
                $table->boolean('is_self_registration')->nullable();
            });
        }

        // The portal uses the database default for new rows. Existing rows have no recorded source.
        DB::statement('ALTER TABLE self_registration_customer ALTER COLUMN is_self_registration SET DEFAULT 1');
    }

    public function down(): void
    {
        if (Schema::hasColumn('self_registration_customer', 'is_self_registration')) {
            Schema::table('self_registration_customer', function (Blueprint $table) {
                $table->dropColumn('is_self_registration');
            });
        }
    }
};
