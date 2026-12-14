<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

class AlignHasilAnalisaAirSchema extends Migration
{
    public function up(): void
    {
        $columns = collect(DB::select('SHOW COLUMNS FROM `hasil_analisa_air`'))->keyBy('Field');
        $changes = [];

        if (!$columns->has('id_data_kode_analisa')) {
            $changes[] = 'ADD COLUMN `id_data_kode_analisa` BIGINT UNSIGNED NULL AFTER `id`';
        }

        if (!$columns->has('kode_analisa')) {
            $changes[] = 'ADD COLUMN `kode_analisa` VARCHAR(100) NULL AFTER `id_data_kode_analisa`';
        } elseif ($columns->get('kode_analisa')->Type === 'varchar(32)') {
            $changes[] = 'MODIFY COLUMN `kode_analisa` VARCHAR(100) NULL';
        }

        if (!$columns->has('hasil_analisa')) {
            $changes[] = 'ADD COLUMN `hasil_analisa` TEXT NULL AFTER `input_analis`';
        } elseif ($columns->get('hasil_analisa')->Type === 'varchar(255)') {
            $changes[] = 'MODIFY COLUMN `hasil_analisa` TEXT NULL';
        }

        if (!$columns->has('is_total')) {
            $changes[] = 'ADD COLUMN `is_total` INT NULL DEFAULT 0';
        }

        // Nama index sama di kedua skema, tetapi kolom pertama berbeda.
        $index = collect(DB::select(
            "SHOW INDEX FROM `hasil_analisa_air` WHERE Key_name = 'hasil_analisa_air_kode_percobaan_unique'"
        ))->sortBy('Seq_in_index');

        $matches = $index->isNotEmpty()
            && (int) $index->first()->Non_unique === 0
            && $index->pluck('Column_name')->all() === ['id_data_kode_analisa', 'percobaan_ke'];

        if (!$matches) {
            if ($index->isNotEmpty()) {
                $changes[] = 'DROP INDEX `hasil_analisa_air_kode_percobaan_unique`';
            }
            $changes[] = 'ADD UNIQUE INDEX `hasil_analisa_air_kode_percobaan_unique` (`id_data_kode_analisa`, `percobaan_ke`)';
        }

        if ($changes) {
            DB::statement('ALTER TABLE `hasil_analisa_air` ' . implode(', ', $changes));
        }
    }

    public function down(): void
    {
        // Skema ini sudah ada di produksi. Jangan hapus kolom atau persempit hasil historis.
    }
}
