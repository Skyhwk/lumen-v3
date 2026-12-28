<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddKategoriMasterToTicketSkK3 extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('ticket_sk_k3')) {
            return;
        }

        if (!Schema::hasColumn('ticket_sk_k3', 'kategori_master')) {
            Schema::table('ticket_sk_k3', function (Blueprint $table) {
                $table->json('kategori_master')->nullable()->after('kategori_terpilih');
            });
        }
    }

    public function down()
    {
        if (!Schema::hasTable('ticket_sk_k3')) {
            return;
        }

        if (Schema::hasColumn('ticket_sk_k3', 'kategori_master')) {
            Schema::table('ticket_sk_k3', function (Blueprint $table) {
                $table->dropColumn('kategori_master');
            });
        }
    }
}
