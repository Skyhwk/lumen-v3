<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

class AddWorkflowFieldsToHasilAnalisaUdara extends Migration
{
    public function up(): void
    {
        // Identitas sumber dan order tidak dapat ditentukan dari nilai default.
        if (DB::select('SELECT 1 FROM hasil_analisa_udara LIMIT 1', [], false)) {
            throw new RuntimeException('Petakan identitas order dan sumber data lama sebelum menjalankan migration hasil_analisa_udara.');
        }

        DB::statement(<<<'SQL'
            ALTER TABLE `hasil_analisa_udara`
                ADD COLUMN `id_order_detail` BIGINT UNSIGNED NOT NULL,
                ADD COLUMN `no_sampel_lama` TEXT NULL,
                ADD COLUMN `tanggal_terima` DATE NULL,
                ADD COLUMN `sumber_analisa` VARCHAR(30) NOT NULL,
                ADD COLUMN `referensi_analisa` VARCHAR(100) NOT NULL,
                ADD COLUMN `is_approved` TINYINT(1) NOT NULL DEFAULT 0,
                ADD COLUMN `lhps` TINYINT(1) NOT NULL DEFAULT 0,
                ADD COLUMN `note` TEXT NULL,
                ADD COLUMN `input_koreksi` JSON NULL,
                ADD COLUMN `notes_reject` TEXT NULL,
                ADD COLUMN `rejected_by` VARCHAR(255) NULL,
                ADD COLUMN `rejected_at` DATETIME NULL,
                ADD COLUMN `is_retest` TINYINT(1) NOT NULL DEFAULT 0,
                ADD COLUMN `notes_reject_retest` TEXT NULL,
                ADD COLUMN `deleted_by` VARCHAR(255) NULL,
                ADD COLUMN `deleted_at` DATETIME NULL,
                ADD COLUMN `legacy_ws_value_lingkungan_id` BIGINT UNSIGNED NULL,
                ADD UNIQUE INDEX `hasil_udara_sumber_percobaan_unique` (
                    `id_order_detail`, `id_parameter`, `sumber_analisa`, `referensi_analisa`, `percobaan_ke`
                )
            SQL
        );
    }

    public function down(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE `hasil_analisa_udara`
                DROP INDEX `hasil_udara_sumber_percobaan_unique`,
                DROP COLUMN `id_order_detail`,
                DROP COLUMN `no_sampel_lama`,
                DROP COLUMN `tanggal_terima`,
                DROP COLUMN `sumber_analisa`,
                DROP COLUMN `referensi_analisa`,
                DROP COLUMN `is_approved`,
                DROP COLUMN `lhps`,
                DROP COLUMN `note`,
                DROP COLUMN `input_koreksi`,
                DROP COLUMN `notes_reject`,
                DROP COLUMN `rejected_by`,
                DROP COLUMN `rejected_at`,
                DROP COLUMN `is_retest`,
                DROP COLUMN `notes_reject_retest`,
                DROP COLUMN `deleted_by`,
                DROP COLUMN `deleted_at`,
                DROP COLUMN `legacy_ws_value_lingkungan_id`
            SQL
        );
    }
}
