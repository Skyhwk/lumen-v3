<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('thr_header', function (Blueprint $table) {
            $table->date('tgl_transfer')->nullable();
            $table->dateTime('exported_at')->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->string('approved_by', 150)->nullable();
            $table->dateTime('transfer_at')->nullable();
            $table->string('transfer_by', 150)->nullable();
            $table->dateTime('returned_at')->nullable();
        });
        Schema::table('thr_detail', function (Blueprint $table) {
            $table->boolean('is_paid')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('thr_detail', function (Blueprint $table) {
            $table->dropColumn('is_paid');
        });
        Schema::table('thr_header', function (Blueprint $table) {
            $table->dropColumn(['tgl_transfer', 'exported_at', 'approved_at', 'approved_by', 'transfer_at', 'transfer_by', 'returned_at']);
        });
    }
};
