<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ws_final_result_edit_logs')) {
            return;
        }

        Schema::create('ws_final_result_edit_logs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('no_sampel', 100);
            $table->string('parameter', 255);
            $table->string('kategori', 150)->nullable();
            $table->text('hasil_lama')->nullable();
            $table->text('hasil_baru');
            $table->text('catatan');
            $table->string('created_by', 100)->nullable();
            $table->dateTime('created_at')->nullable();

            $table->index(['no_sampel', 'parameter'], 'idx_ws_final_result_edit_logs_sample_param');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ws_final_result_edit_logs');
    }
};