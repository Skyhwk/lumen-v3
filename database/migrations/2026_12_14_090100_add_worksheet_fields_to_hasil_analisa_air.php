<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddWorksheetFieldsToHasilAnalisaAir extends Migration
{
    public function up(): void
    {
        Schema::table('hasil_analisa_air', function (Blueprint $table) {
            $table->boolean('is_approved')->default(false);
            $table->text('notes_reject')->nullable();
            $table->string('rejected_by', 255)->nullable();
            $table->dateTime('rejected_at')->nullable();
            $table->boolean('is_retest')->default(false);
            $table->text('notes_reject_retest')->nullable();
            $table->string('deleted_by', 255)->nullable();
            $table->dateTime('deleted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('hasil_analisa_air', function (Blueprint $table) {
            $table->dropColumn([
                'is_approved',
                'notes_reject',
                'rejected_by',
                'rejected_at',
                'is_retest',
                'notes_reject_retest',
                'deleted_by',
                'deleted_at',
            ]);
        });
    }
}
