<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class GantiRugiCaseCode extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('surat_pernyataan_ganti_rugi_disipliner')) {
            return;
        }

        Schema::table('surat_pernyataan_ganti_rugi_disipliner', function (Blueprint $table) {
            if (!Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'case_code')) {
                $table->string('case_code', 100)->nullable()->after('nomor_bak');
            }
        });

        if (!Schema::hasTable('bak_investigasi')) {
            return;
        }

        $rows = DB::table('surat_pernyataan_ganti_rugi_disipliner')
            ->whereNotNull('bak_investigasi_id')
            ->where('bak_investigasi_id', '>', 0)
            ->select('id', 'bak_investigasi_id', 'surat_teguran_id')
            ->cursor();

        foreach ($rows as $row) {
            $inv = DB::table('bak_investigasi')->where('id', (int) $row->bak_investigasi_id)->first();
            if ($inv === null) {
                continue;
            }
            $caseCode = trim((string) ($inv->no_document ?? ''));
            $update = [];
            if ($caseCode !== '') {
                $update['case_code'] = $caseCode;
            }
            if ((int) ($row->surat_teguran_id ?? 0) > 0) {
                $update['nomor_bak'] = null;
            }
            if ($update !== []) {
                DB::table('surat_pernyataan_ganti_rugi_disipliner')
                    ->where('id', (int) $row->id)
                    ->update($update);
            }
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('surat_pernyataan_ganti_rugi_disipliner')) {
            return;
        }

        Schema::table('surat_pernyataan_ganti_rugi_disipliner', function (Blueprint $table) {
            if (Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'case_code')) {
                $table->dropColumn('case_code');
            }
        });
    }
}