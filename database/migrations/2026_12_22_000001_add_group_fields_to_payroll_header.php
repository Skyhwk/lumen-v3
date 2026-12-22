<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_header', function (Blueprint $table) {
            $table->unsignedTinyInteger('jadwal_penggajian')->nullable();
            $table->boolean('is_exit')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('payroll_header', function (Blueprint $table) {
            $table->dropColumn(['jadwal_penggajian', 'is_exit']);
        });
    }
};
