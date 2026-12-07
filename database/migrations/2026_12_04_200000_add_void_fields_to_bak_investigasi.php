<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddVoidFieldsToBakInvestigasi extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('bak_investigasi')) {
            return;
        }

        Schema::table('bak_investigasi', function (Blueprint $table) {
            if (!Schema::hasColumn('bak_investigasi', 'void_reason')) {
                $table->text('void_reason')->nullable();
            }
            if (!Schema::hasColumn('bak_investigasi', 'void_by')) {
                $table->string('void_by', 150)->nullable();
            }
            if (!Schema::hasColumn('bak_investigasi', 'void_at')) {
                $table->timestamp('void_at')->nullable();
            }
        });
    }

    public function down()
    {
        if (!Schema::hasTable('bak_investigasi')) {
            return;
        }

        Schema::table('bak_investigasi', function (Blueprint $table) {
            foreach (['void_reason', 'void_by', 'void_at'] as $col) {
                if (Schema::hasColumn('bak_investigasi', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
}