<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateGdAuthSupportTables extends Migration
{
    public function up()
    {
        $schema = Schema::connection(config('greatday.produksi_connection', 'mysql'));

        foreach (['gd_temporary_register', 'gd_temporary_forgot'] as $name) {
            if (!$schema->hasTable($name)) {
                $schema->create($name, function (Blueprint $table) {
                    $table->increments('id');
                    $table->unsignedBigInteger('user_id')->index();
                    $table->string('email');
                    $table->string('token');
                    $table->dateTime('expired_at');
                    $table->dateTime('created_at');
                    $table->boolean('is_used')->default(false);
                });
            }
        }

        if (!$schema->hasTable('gd_one_time_password')) {
            $schema->create('gd_one_time_password', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('password', 50)->nullable();
                $table->boolean('is_expired')->default(false);
                $table->timestamp('created_at')->nullable();
            });
        }

    }

    public function down()
    {
        // Tabel mungkin sudah ada sebelum migration atau dipakai untuk pemulihan akun.
    }
}
