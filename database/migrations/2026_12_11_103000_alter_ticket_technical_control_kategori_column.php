<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AlterTicketTechnicalControlKategoriColumn extends Migration
{
    /**
     * Kolom kategori sebelumnya ENUM (hanya Minta Regulasi / Tanya regulasi),
     * sehingga insert kategori kerja (Isu Teknis, Meeting, Audit, Percepatan)
     * memicu Data truncated. Ubah ke VARCHAR agar fleksibel.
     */
    public function up()
    {
        if (!Schema::hasTable('ticket_technical_control')) {
            return;
        }

        if (!Schema::hasColumn('ticket_technical_control', 'kategori')) {
            return;
        }

        DB::statement("ALTER TABLE `ticket_technical_control` MODIFY COLUMN `kategori` VARCHAR(100) NULL");
    }

    public function down()
    {
        if (!Schema::hasTable('ticket_technical_control')) {
            return;
        }

        if (!Schema::hasColumn('ticket_technical_control', 'kategori')) {
            return;
        }

        // Kembalikan ke ENUM lama (nilai di luar ENUM akan terpotong).
        DB::statement("ALTER TABLE `ticket_technical_control` MODIFY COLUMN `kategori` ENUM('Minta Regulasi', 'Tanya regulasi') NULL");
    }
}
