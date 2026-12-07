<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('hired_log')) {
            return;
        }

        Schema::create('hired_log', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('new_recruitment_id');
            $table->unsignedInteger('karyawan_id')->nullable();
            $table->string('action', 50);
            $table->longText('payroll_payload');
            $table->string('created_by', 150)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['new_recruitment_id', 'action'], 'hired_log_recruitment_action_idx');
            $table->index(['karyawan_id'], 'hired_log_karyawan_idx');
            $table->index(['created_at'], 'hired_log_created_at_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hired_log');
    }
};
