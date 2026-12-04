<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SuratTeguranPerihalText extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('surat_teguran_disipliner') || !Schema::hasColumn('surat_teguran_disipliner', 'perihal')) {
            return;
        }

        DB::statement('ALTER TABLE surat_teguran_disipliner MODIFY perihal TEXT NOT NULL');

        $rows = DB::table('surat_teguran_disipliner')->select('id', 'perihal')->cursor();
        foreach ($rows as $row) {
            $perihal = trim((string) ($row->perihal ?? ''));
            if ($perihal === '' || $perihal[0] === '[') {
                continue;
            }

            DB::table('surat_teguran_disipliner')
                ->where('id', $row->id)
                ->update([
                    'perihal' => json_encode([$perihal], JSON_UNESCAPED_UNICODE),
                ]);
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('surat_teguran_disipliner') || !Schema::hasColumn('surat_teguran_disipliner', 'perihal')) {
            return;
        }

        $rows = DB::table('surat_teguran_disipliner')->select('id', 'perihal')->cursor();
        foreach ($rows as $row) {
            $perihal = trim((string) ($row->perihal ?? ''));
            if ($perihal === '' || $perihal[0] !== '[') {
                continue;
            }

            $decoded = json_decode($perihal, true);
            $plain = is_array($decoded) && isset($decoded[0])
                ? mb_substr(trim((string) $decoded[0]), 0, 255)
                : mb_substr($perihal, 0, 255);

            DB::table('surat_teguran_disipliner')
                ->where('id', $row->id)
                ->update(['perihal' => $plain]);
        }

        DB::statement('ALTER TABLE surat_teguran_disipliner MODIFY perihal VARCHAR(255) NOT NULL');
    }
}