<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

class RemovePercobaanColumnsFromHasilAnalisaUdara extends Migration
{
    private const OLD_KEY = 'hasil_udara_sumber_percobaan_unique';
    private const NEW_KEY = 'hasil_udara_sumber_unique';
    private const IDENTITY = 'id_order_detail, id_parameter, sumber_analisa, referensi_analisa';

    public function up(): void
    {
        $this->withTableLock(function ($db, $table) {
            // Reserve #pN for legacy repeats. Keep the first reference unchanged.
            $invalid = $db->selectOne("SELECT id FROM $table
                WHERE tipe_percobaan IS NOT NULL OR percobaan_ke < 1
                   OR referensi_analisa LIKE '%#%'
                   OR (percobaan_ke > 1 AND CHAR_LENGTH(CONCAT(referensi_analisa, '#p', percobaan_ke)) > 100)
                LIMIT 1");
            if ($invalid) {
                throw new RuntimeException("Referensi atau data percobaan tidak dapat dikonversi pada ID {$invalid->id}.");
            }

            $db->update("UPDATE $table SET referensi_analisa = CONCAT(referensi_analisa, '#p', percobaan_ke)
                WHERE percobaan_ke > 1");

            // MySQL commits DML before ALTER. Undo the suffix if the atomic ALTER fails.
            try {
                $db->statement("ALTER TABLE $table
                    DROP INDEX " . self::OLD_KEY . ",
                    ADD UNIQUE INDEX " . self::NEW_KEY . " (" . self::IDENTITY . "),
                    DROP COLUMN percobaan_ke, DROP COLUMN tipe_percobaan");
            } catch (Throwable $e) {
                $db->update("UPDATE $table SET referensi_analisa = SUBSTRING_INDEX(referensi_analisa, '#p', 1)
                    WHERE percobaan_ke > 1");
                throw $e;
            }
        });
    }

    public function down(): void
    {
        $this->withTableLock(function ($db, $table) {
            $invalid = $db->selectOne("SELECT id FROM $table
                WHERE referensi_analisa LIKE '%#p%' AND (
                    NOT REGEXP_LIKE(referensi_analisa, '^[^#]*#p[1-9][0-9]*$', 'c')
                    OR CAST(SUBSTRING_INDEX(referensi_analisa, '#p', -1) AS UNSIGNED) NOT BETWEEN 2 AND 4294967295
                ) LIMIT 1");
            if ($invalid) {
                throw new RuntimeException("Referensi percobaan tidak valid pada ID {$invalid->id}.");
            }

            $db->statement("ALTER TABLE $table
                ADD COLUMN percobaan_ke INT UNSIGNED NOT NULL DEFAULT 1 AFTER jenis_pengujian,
                ADD COLUMN tipe_percobaan VARCHAR(30) NULL AFTER percobaan_ke,
                DROP INDEX " . self::NEW_KEY . ",
                ADD UNIQUE INDEX " . self::OLD_KEY . " (" . self::IDENTITY . ", percobaan_ke)");

            $db->update("UPDATE $table
                SET percobaan_ke = CAST(SUBSTRING_INDEX(referensi_analisa, '#p', -1) AS UNSIGNED),
                    referensi_analisa = SUBSTRING_INDEX(referensi_analisa, '#p', 1)
                WHERE referensi_analisa LIKE '%#p%'");
        });
    }

    private function withTableLock(callable $migrate): void
    {
        $db = DB::connection();
        $table = $db->getQueryGrammar()->wrapTable('hasil_analisa_udara');
        $timeout = (int) ($db->selectOne('SELECT @@session.lock_wait_timeout AS seconds_wait')->seconds_wait ?? 0);
        $db->statement('SET SESSION lock_wait_timeout = 10');
        try {
            $db->statement("LOCK TABLES $table WRITE");
            try {
                $migrate($db, $table);
            } finally {
                $db->statement('UNLOCK TABLES');
            }
        } finally {
            $db->statement("SET SESSION lock_wait_timeout = $timeout");
        }
    }
}
