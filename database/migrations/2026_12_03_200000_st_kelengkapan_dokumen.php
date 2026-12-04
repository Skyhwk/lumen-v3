<?php

use App\Support\SuratTeguranTtdBasahStorage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('surat_teguran_disipliner')) {
            return;
        }

        try {
            DB::statement("ALTER TABLE surat_teguran_disipliner MODIFY status VARCHAR(32) NOT NULL DEFAULT 'draft'");
        } catch (\Throwable $ex) {
            // abaikan jika engine tidak mendukung MODIFY
        }

        Schema::table('surat_teguran_disipliner', function (Blueprint $table) {
            if (!Schema::hasColumn('surat_teguran_disipliner', 'published_at')) {
                $table->timestamp('published_at')->nullable()->after('published_by');
            }
            if (!Schema::hasColumn('surat_teguran_disipliner', 'kelengkapan_by')) {
                $table->string('kelengkapan_by', 150)->nullable()->after('published_at');
            }
            if (!Schema::hasColumn('surat_teguran_disipliner', 'kelengkapan_at')) {
                $table->timestamp('kelengkapan_at')->nullable()->after('kelengkapan_by');
            }
        });

        DB::table('surat_teguran_disipliner')
            ->whereNotNull('published_by')
            ->where('published_by', '!=', '')
            ->whereNull('published_at')
            ->update(['published_at' => DB::raw('updated_at')]);

        $issued = DB::table('surat_teguran_disipliner')
            ->where('status', 'issued')
            ->where('is_active', true)
            ->get(['id', 'arsip_ttd_basah', 'updated_at', 'updated_by']);

        foreach ($issued as $row) {
            $names = SuratTeguranTtdBasahStorage::decodeList($row->arsip_ttd_basah ?? null);
            if ($names === []) {
                DB::table('surat_teguran_disipliner')
                    ->where('id', $row->id)
                    ->update(['status' => 'kelengkapan_dokumen']);
                continue;
            }

            DB::table('surat_teguran_disipliner')
                ->where('id', $row->id)
                ->whereNull('kelengkapan_at')
                ->update([
                    'kelengkapan_by' => $row->updated_by,
                    'kelengkapan_at' => $row->updated_at,
                ]);
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('surat_teguran_disipliner')) {
            return;
        }

        DB::table('surat_teguran_disipliner')
            ->where('status', 'kelengkapan_dokumen')
            ->update(['status' => 'issued']);

        Schema::table('surat_teguran_disipliner', function (Blueprint $table) {
            foreach (['kelengkapan_at', 'kelengkapan_by', 'published_at'] as $col) {
                if (Schema::hasColumn('surat_teguran_disipliner', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
