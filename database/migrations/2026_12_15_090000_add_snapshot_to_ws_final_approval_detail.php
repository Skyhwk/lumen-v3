<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

class AddSnapshotToWsFinalApprovalDetail extends Migration
{
    private const OLD_INDEX = 'ws_final_approval_detail_parameter_unique';

    // Nama indeks baru menandai susunan indeks asal yang harus dipulihkan saat rollback.
    private const PREVIOUS_KEYS = [
        'ws_final_approval_detail_upsert_unique' => ['ws_final_approval_header_id', 'no_sampel', 'parameter_lab'],
        'ws_final_approval_detail_upsert_legacy_unique' => ['ws_final_approval_header_id', 'parameter_lab', 'parameter_regulasi'],
        'ws_final_approval_detail_upsert_only_unique' => [],
    ];

    public function up(): void
    {
        $previous = $this->indexColumns(self::OLD_INDEX);
        $index = array_search($previous, self::PREVIOUS_KEYS, true);
        if ($index === false) {
            throw new RuntimeException('Susunan unique index ws_final_approval_detail tidak dikenali.');
        }

        $drop = $previous ? 'DROP INDEX `' . self::OLD_INDEX . '`,' : '';

        // Approve ulang memperbarui hasil final untuk sampel dan parameter yang sama.
        DB::statement(<<<SQL
            ALTER TABLE `ws_final_approval_detail`
                ADD COLUMN `snapshot` JSON NULL,
                ADD COLUMN `approved_by` VARCHAR(255) NULL,
                ADD COLUMN `approved_at` DATETIME NULL,
                ADD COLUMN `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                {$drop}
                ADD UNIQUE INDEX `{$index}` (
                    `ws_final_approval_header_id`, `no_sampel`, `parameter_lab`
                )
            SQL
        );
    }

    public function down(): void
    {
        foreach (self::PREVIOUS_KEYS as $index => $previous) {
            if (!$this->indexColumns($index)) {
                continue;
            }

            $restore = $previous
                ? 'ADD UNIQUE INDEX `' . self::OLD_INDEX . '` (`' . implode('`, `', $previous) . '`),'
                : '';

            // Satu ALTER agar konflik pada indeks lama membatalkan seluruh rollback.
            DB::statement(<<<SQL
                ALTER TABLE `ws_final_approval_detail`
                    DROP INDEX `{$index}`,
                    {$restore}
                    DROP COLUMN `snapshot`,
                    DROP COLUMN `approved_by`,
                    DROP COLUMN `approved_at`,
                    DROP COLUMN `is_active`
                SQL
            );
            return;
        }

        throw new RuntimeException('Unique index upsert ws_final_approval_detail tidak ditemukan.');
    }

    private function indexColumns(string $name): array
    {
        $rows = DB::select(
            "SELECT COLUMN_NAME AS column_name
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ws_final_approval_detail'
               AND INDEX_NAME = ? AND NON_UNIQUE = 0
             ORDER BY SEQ_IN_INDEX",
            [$name]
        );

        return array_column($rows, 'column_name');
    }
}
