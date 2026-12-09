<?php

use App\Support\SuratPeringatanTtdBasahStorage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('surat_peringatan_disipliner')) {
            return;
        }

        try {
            DB::statement("ALTER TABLE surat_peringatan_disipliner MODIFY status VARCHAR(32) NOT NULL DEFAULT 'draft'");
        } catch (\Throwable $ex) {
            // abaikan jika engine tidak mendukung MODIFY
        }

        Schema::table('surat_peringatan_disipliner', function (Blueprint $table) {
            if (!Schema::hasColumn('surat_peringatan_disipliner', 'source')) {
                $table->string('source', 20)->default('manual')->after('status');
            }
            if (!Schema::hasColumn('surat_peringatan_disipliner', 'bak_investigasi_id')) {
                $table->unsignedBigInteger('bak_investigasi_id')->nullable()->after('source');
            }
            if (!Schema::hasColumn('surat_peringatan_disipliner', 'dasar_penerbitan')) {
                $table->longText('dasar_penerbitan')->nullable()->after('jenis_pelanggaran')
                    ->comment('JSON array dasar penerbitan');
            }
            if (!Schema::hasColumn('surat_peringatan_disipliner', 'dengan_sanksi')) {
                $table->boolean('dengan_sanksi')->default(false)->after('bentuk_sanksi');
            }
            if (!Schema::hasColumn('surat_peringatan_disipliner', 'jenis_sanksi')) {
                $table->string('jenis_sanksi', 30)->nullable()->after('dengan_sanksi');
            }
            if (!Schema::hasColumn('surat_peringatan_disipliner', 'sanksi_lainnya_text')) {
                $table->text('sanksi_lainnya_text')->nullable()->after('jenis_sanksi');
            }
            if (!Schema::hasColumn('surat_peringatan_disipliner', 'harga_dasar_barang')) {
                $table->decimal('harga_dasar_barang', 18, 2)->nullable()->after('sanksi_lainnya_text');
            }
            if (!Schema::hasColumn('surat_peringatan_disipliner', 'persentase_ganti_rugi')) {
                $table->decimal('persentase_ganti_rugi', 8, 2)->nullable()->after('harga_dasar_barang');
            }
            if (!Schema::hasColumn('surat_peringatan_disipliner', 'nominal_ganti_rugi')) {
                $table->decimal('nominal_ganti_rugi', 18, 2)->nullable()->after('persentase_ganti_rugi');
            }
            if (!Schema::hasColumn('surat_peringatan_disipliner', 'surat_ganti_rugi_id')) {
                $table->unsignedBigInteger('surat_ganti_rugi_id')->nullable()->after('nominal_ganti_rugi');
            }
            if (!Schema::hasColumn('surat_peringatan_disipliner', 'submitted_by')) {
                $table->string('submitted_by', 150)->nullable()->after('published_by');
            }
            if (!Schema::hasColumn('surat_peringatan_disipliner', 'submitted_at')) {
                $table->timestamp('submitted_at')->nullable()->after('submitted_by');
            }
            if (!Schema::hasColumn('surat_peringatan_disipliner', 'verified_by')) {
                $table->string('verified_by', 150)->nullable()->after('submitted_at');
            }
            if (!Schema::hasColumn('surat_peringatan_disipliner', 'verified_at')) {
                $table->timestamp('verified_at')->nullable()->after('verified_by');
            }
            if (!Schema::hasColumn('surat_peringatan_disipliner', 'void_by')) {
                $table->string('void_by', 150)->nullable()->after('verified_at');
            }
            if (!Schema::hasColumn('surat_peringatan_disipliner', 'void_at')) {
                $table->timestamp('void_at')->nullable()->after('void_by');
            }
            if (!Schema::hasColumn('surat_peringatan_disipliner', 'void_reason')) {
                $table->string('void_reason', 500)->nullable()->after('void_at');
            }
            if (!Schema::hasColumn('surat_peringatan_disipliner', 'published_at')) {
                $table->timestamp('published_at')->nullable()->after('void_reason');
            }
            if (!Schema::hasColumn('surat_peringatan_disipliner', 'kelengkapan_by')) {
                $table->string('kelengkapan_by', 150)->nullable()->after('published_at');
            }
            if (!Schema::hasColumn('surat_peringatan_disipliner', 'kelengkapan_at')) {
                $table->timestamp('kelengkapan_at')->nullable()->after('kelengkapan_by');
            }
            if (!Schema::hasColumn('surat_peringatan_disipliner', 'arsip_ttd_basah')) {
                $table->longText('arsip_ttd_basah')->nullable()->comment('JSON daftar nama file arsip TTD basah');
            }
            if (!Schema::hasColumn('surat_peringatan_disipliner', 'file_path_manual')) {
                $table->text('file_path_manual')->nullable()->after('file_path');
            }
            if (!Schema::hasColumn('surat_peringatan_disipliner', 'nama_berkas_manual')) {
                $table->string('nama_berkas_manual', 255)->nullable()->after('nama_berkas');
            }
        });

        if (Schema::hasTable('surat_pernyataan_ganti_rugi_disipliner')
            && !Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'surat_peringatan_id')
        ) {
            Schema::table('surat_pernyataan_ganti_rugi_disipliner', function (Blueprint $table) {
                $table->unsignedBigInteger('surat_peringatan_id')->nullable()->after('surat_teguran_id');
            });
        }

        $this->backfillDasarPenerbitan();
        $this->backfillWorkflowStatus();
    }

    public function down(): void
    {
        if (Schema::hasTable('surat_pernyataan_ganti_rugi_disipliner')
            && Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'surat_peringatan_id')
        ) {
            Schema::table('surat_pernyataan_ganti_rugi_disipliner', function (Blueprint $table) {
                $table->dropColumn('surat_peringatan_id');
            });
        }

        if (!Schema::hasTable('surat_peringatan_disipliner')) {
            return;
        }

        DB::table('surat_peringatan_disipliner')
            ->where('status', 'kelengkapan_dokumen')
            ->update(['status' => 'issued']);
        DB::table('surat_peringatan_disipliner')
            ->whereIn('status', ['menunggu_verifikasi', 'menunggu_pengesahan', 'todo'])
            ->update(['status' => 'draft']);

        Schema::table('surat_peringatan_disipliner', function (Blueprint $table) {
            foreach ([
                'nama_berkas_manual',
                'file_path_manual',
                'arsip_ttd_basah',
                'kelengkapan_at',
                'kelengkapan_by',
                'published_at',
                'void_reason',
                'void_at',
                'void_by',
                'verified_at',
                'verified_by',
                'submitted_at',
                'submitted_by',
                'surat_ganti_rugi_id',
                'nominal_ganti_rugi',
                'persentase_ganti_rugi',
                'harga_dasar_barang',
                'sanksi_lainnya_text',
                'jenis_sanksi',
                'dengan_sanksi',
                'dasar_penerbitan',
                'bak_investigasi_id',
                'source',
            ] as $col) {
                if (Schema::hasColumn('surat_peringatan_disipliner', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }

    private function backfillDasarPenerbitan(): void
    {
        if (!Schema::hasColumn('surat_peringatan_disipliner', 'dasar_penerbitan')) {
            return;
        }

        $rows = DB::table('surat_peringatan_disipliner')
            ->whereNull('dasar_penerbitan')
            ->orWhere('dasar_penerbitan', '')
            ->get(['id', 'jenis_pelanggaran']);

        foreach ($rows as $row) {
            $text = trim((string) ($row->jenis_pelanggaran ?? ''));
            if ($text === '') {
                continue;
            }
            DB::table('surat_peringatan_disipliner')
                ->where('id', $row->id)
                ->update(['dasar_penerbitan' => json_encode([$text], JSON_UNESCAPED_UNICODE)]);
        }
    }

    private function backfillWorkflowStatus(): void
    {
        DB::table('surat_peringatan_disipliner')
            ->where('is_active', true)
            ->where('status', 'draft')
            ->update(['status' => 'menunggu_verifikasi']);

        DB::table('surat_peringatan_disipliner')
            ->whereNotNull('published_by')
            ->where('published_by', '!=', '')
            ->whereNull('published_at')
            ->update(['published_at' => DB::raw('updated_at')]);

        if (!Schema::hasColumn('surat_peringatan_disipliner', 'arsip_ttd_basah')) {
            return;
        }

        $issued = DB::table('surat_peringatan_disipliner')
            ->where('status', 'issued')
            ->where('is_active', true)
            ->get(['id', 'arsip_ttd_basah', 'updated_at', 'updated_by']);

        foreach ($issued as $row) {
            $names = SuratPeringatanTtdBasahStorage::decodeList($row->arsip_ttd_basah ?? null);
            if ($names === []) {
                DB::table('surat_peringatan_disipliner')
                    ->where('id', $row->id)
                    ->update(['status' => 'kelengkapan_dokumen']);
                continue;
            }

            DB::table('surat_peringatan_disipliner')
                ->where('id', $row->id)
                ->whereNull('kelengkapan_at')
                ->update([
                    'kelengkapan_by' => $row->updated_by,
                    'kelengkapan_at' => $row->updated_at,
                ]);
        }
    }
};
