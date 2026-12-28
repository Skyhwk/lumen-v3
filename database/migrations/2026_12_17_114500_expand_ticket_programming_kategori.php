<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ExpandTicketProgrammingKategori extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('ticket_programming') || !Schema::hasColumn('ticket_programming', 'kategori')) {
            return;
        }

        DB::statement("ALTER TABLE `ticket_programming` MODIFY COLUMN `kategori` ENUM(
            'KENDALA_SISTEM',
            'PERUBAHAN_DATA',
            'PENGHAPUSAN_DATA',
            'PENYESUAIAN_SISTEM',
            'PENAMBAHAN_FITUR_SISTEM'
        ) NULL");
    }

    public function down()
    {
        if (!Schema::hasTable('ticket_programming') || !Schema::hasColumn('ticket_programming', 'kategori')) {
            return;
        }

        DB::statement("ALTER TABLE `ticket_programming` MODIFY COLUMN `kategori` ENUM(
            'KENDALA_SISTEM',
            'PERUBAHAN_DATA'
        ) NULL");
    }
}
