<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateGdRequestLogTable extends Migration
{
    public function up()
    {
        $schema = Schema::connection(config('greatday.produksi_connection', 'mysql'));
        if (!$schema->hasTable('gd_request_log')) {
            $schema->create('gd_request_log', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('name_req')->nullable();
                $table->dateTime('date_req')->nullable();
                $table->longText('data_req')->nullable();
                $table->text('user_agent')->nullable();
                $table->longText('result')->nullable();
                $table->text('path_info')->nullable();
                $table->string('ip', 45)->nullable();
                $table->string('platform', 50)->nullable();
            });
        }
    }

    public function down()
    {
        // Pertahankan log yang mungkin sudah dipakai atau tersedia sebelumnya.
    }
}
