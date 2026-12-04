<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('log_label_botol_tc')) {
            return;
        }

        Schema::create('log_label_botol_tc', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('no_sampel', 100);
            $table->string('aksi', 20); // generate | download | print
            $table->string('filename', 255)->nullable();
            $table->json('meta')->nullable();
            $table->string('created_by', 100)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['no_sampel', 'aksi'], 'idx_log_label_botol_tc_sampel_aksi');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('log_label_botol_tc');
    }
};
