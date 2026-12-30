<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CreateHasilDirectUdaraTable extends Migration
{
    private const TABLE = 'hasil_direct_udara';

    public function up(): void
    {
        $table = DB::connection()->getQueryGrammar()->wrapTable(self::TABLE);

        DB::statement(<<<SQL
CREATE TABLE {$table} (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    id_order_detail BIGINT UNSIGNED NOT NULL,
    no_sampel VARCHAR(100) NOT NULL,
    id_parameter BIGINT UNSIGNED NOT NULL,
    nama_parameter VARCHAR(255) NOT NULL,
    kode_menu VARCHAR(50) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    kelompok_hasil VARCHAR(50) CHARACTER SET ascii COLLATE ascii_bin
        GENERATED ALWAYS AS (
            CASE kode_menu
                WHEN 'LINGKUNGAN_HIDUP' THEN 'LINGKUNGAN'
                WHEN 'LINGKUNGAN_KERJA' THEN 'LINGKUNGAN'
                WHEN 'DIRECT_LAIN' THEN 'DIRECT_LAIN'
                WHEN 'PARTIKULAT_METER' THEN 'PARTIKULAT'
                WHEN 'KEBISINGAN' THEN 'KEBISINGAN'
                WHEN 'KEBISINGAN_PERSONAL' THEN 'KEBISINGAN'
                WHEN 'KEBISINGAN_SOUND_METER' THEN 'KEBISINGAN'
                WHEN 'PENCAHAYAAN' THEN 'PENCAHAYAAN'
                WHEN 'GETARAN' THEN 'GETARAN'
                WHEN 'GETARAN_PERSONAL' THEN 'GETARAN'
                WHEN 'IKLIM_PANAS' THEN 'IKLIM'
                WHEN 'IKLIM_DINGIN' THEN 'IKLIM'
                WHEN 'SINAR_UV' THEN 'SINAR_UV'
                WHEN 'MEDAN_LM' THEN 'MEDAN_LM'
                ELSE NULL
            END
        ) STORED,
    id_stp BIGINT UNSIGNED NULL,
    input_fdl JSON NOT NULL,
    hasil_analisa JSON NOT NULL,
    tipe_koreksi TINYINT UNSIGNED NULL,
    input_koreksi JSON NULL,
    hasil_analisa_koreksi JSON NULL,
    evaluasi_tc JSON NULL,
    is_active TINYINT UNSIGNED NOT NULL DEFAULT 1,
    is_approved TINYINT UNSIGNED NOT NULL DEFAULT 0,
    lhps TINYINT UNSIGNED NOT NULL DEFAULT 0,
    approved_atasan_by VARCHAR(255) NULL,
    approved_atasan_at DATETIME NULL,
    approved_tc_by VARCHAR(255) NULL,
    approved_tc_at DATETIME NULL,
    rejected_by VARCHAR(255) NULL,
    rejected_at DATETIME NULL,
    notes_reject TEXT NULL,
    note TEXT NULL,
    created_by VARCHAR(255) NOT NULL,
    created_at DATETIME NOT NULL,
    updated_by VARCHAR(255) NULL,
    updated_at DATETIME NULL,
    legacy_header_type VARCHAR(100) NULL,
    legacy_header_id BIGINT UNSIGNED NULL,
    legacy_ws_value_udara_id BIGINT UNSIGNED NULL,
    legacy_ws_value_lingkungan_id BIGINT UNSIGNED NULL,
    parameter_kunci BIGINT UNSIGNED GENERATED ALWAYS AS (
        CASE
            WHEN is_active = 0 THEN NULL
            WHEN kelompok_hasil IN ('PENCAHAYAAN', 'GETARAN', 'SINAR_UV') THEN 0
            ELSE id_parameter
        END
    ) STORED,
    PRIMARY KEY (id),
    CONSTRAINT chk_direct_menu CHECK (
        kelompok_hasil IS NOT NULL AND kode_menu = TRIM(kode_menu)
        AND LENGTH(kode_menu) = LENGTH(TRIM(kode_menu))
    ),
    CONSTRAINT chk_direct_ids CHECK (id_order_detail > 0 AND id_parameter > 0),
    CONSTRAINT chk_direct_flags CHECK (
        is_active IN (0,1) AND is_approved IN (0,1) AND lhps IN (0,1)
    ),
    UNIQUE KEY hasil_direct_udara_unique
        (id_order_detail, kelompok_hasil, parameter_kunci),
    KEY direct_order_param (id_order_detail, id_parameter, is_active),
    KEY direct_sample_param (no_sampel, id_parameter, is_active),
    KEY direct_lhps (id_order_detail, is_active, is_approved, lhps),
    KEY direct_header (legacy_header_type, legacy_header_id),
    KEY direct_ws_udara (legacy_ws_value_udara_id),
    KEY direct_ws_lingkungan (legacy_ws_value_lingkungan_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL
        );
    }

    public function down(): void
    {
        if (Schema::hasTable(self::TABLE) && DB::table(self::TABLE)->exists()) {
            throw new RuntimeException('Rollback dibatalkan karena hasil_direct_udara sudah berisi data.');
        }

        Schema::dropIfExists(self::TABLE);
    }
}
