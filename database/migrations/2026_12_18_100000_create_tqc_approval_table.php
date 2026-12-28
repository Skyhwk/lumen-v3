<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateTqcApprovalTable extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tqc_approval')) {
            return;
        }

        Schema::create('tqc_approval', function (Blueprint $table) {
            $table->id();
            $table->string('no_lhp', 255);
            $table->string('kategori_2', 255)->nullable();
            $table->string('kategori_3', 255)->nullable();
            $table->string('menu', 100);
            $table->boolean('is_melebihi_baku_mutu')->default(false);
            $table->json('detail_pelanggaran')->nullable();
            $table->text('keterangan')->nullable();
            $table->string('approved_by', 255);
            $table->dateTime('approved_at');
            $table->string('rejected_by', 255)->nullable();
            $table->dateTime('rejected_at')->nullable();
            $table->boolean('is_active')->default(true);
            // 1 saat aktif, NULL saat nonaktif — unique mengizinkan banyak NULL (riwayat)
            $table->unsignedTinyInteger('active_flag')->nullable();

            $table->index(['no_lhp', 'menu', 'is_active'], 'tqc_approval_no_lhp_menu_active_idx');
            $table->index('no_lhp', 'tqc_approval_no_lhp_idx');
            $table->index('menu', 'tqc_approval_menu_idx');
            $table->unique(['no_lhp', 'menu', 'active_flag'], 'tqc_approval_no_lhp_menu_active_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tqc_approval');
    }
}
