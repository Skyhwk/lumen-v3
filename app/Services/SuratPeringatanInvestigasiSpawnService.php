<?php

namespace App\Services;

use App\Models\SuratPeringatanDisipliner;
use App\Support\SuratPeringatanStatus;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Saat F1 diterbitkan dengan sanksi SP tanpa SP terpilih, buat record to-do (nomor + karyawan).
 */
class SuratPeringatanInvestigasiSpawnService
{
    public function spawnAfterInvestigasiIssued(int $investigasiId): array
    {
        if ($investigasiId <= 0 || !Schema::hasTable('bak_investigasi')) {
            return [];
        }

        $inv = DB::table('bak_investigasi')->where('id', $investigasiId)->where('is_active', true)->first();
        if ($inv === null || empty($inv->sanksi_sp)) {
            return [];
        }

        $existingSpIds = $this->resolveLinkedSpIds($investigasiId);
        if ($existingSpIds !== []) {
            return $existingSpIds;
        }

        $karyawanId = $this->resolveTerlaporKaryawanId($investigasiId);
        if ($karyawanId <= 0) {
            return [];
        }

        $workflow = app(SuratPeringatanWorkflowService::class);
        $now = Carbon::now('Asia/Jakarta');
        $documentService = app(SuratPeringatanDocumentService::class);
        $suggested = $documentService->suggestJenisPeringatan($karyawanId);
        $nomorData = $workflow->generateNextNomorSurat($suggested);

        $letter = new SuratPeringatanDisipliner();
        $fill = [
            'karyawan_id' => $karyawanId,
            'jenis_peringatan' => $suggested,
            'nomor_surat' => $nomorData['nomor_surat'],
            'tahun_nomor' => $nomorData['tahun_nomor'],
            'urutan_nomor' => $nomorData['urutan_nomor'],
            'tanggal_terbit' => $now->format('Y-m-d'),
            'tanggal_kejadian' => $inv->tanggal_kejadian ?? null,
            'uraian_pelanggaran' => null,
            'catatan_hrd' => null,
            'masa_berlaku_bulan' => SuratPeringatanDocumentService::DEFAULT_MASA_BERLAKU_BULAN,
            'status' => SuratPeringatanStatus::TODO,
            'id_surat_sebelumnya' => $documentService->resolveIdSuratSebelumnya($karyawanId, $suggested),
            'created_by' => 'Sistem (Investigasi Awal)',
            'is_active' => true,
            'created_at' => $now,
        ];
        if (Schema::hasColumn('surat_peringatan_disipliner', 'dasar_penerbitan')) {
            $fill['dasar_penerbitan'] = null;
        }
        if (Schema::hasColumn('surat_peringatan_disipliner', 'source')) {
            $fill['source'] = 'investigasi';
        }
        if (Schema::hasColumn('surat_peringatan_disipliner', 'bak_investigasi_id')) {
            $fill['bak_investigasi_id'] = $investigasiId;
        }
        $letter->fill($fill);
        $letter->timestamps = false;
        $letter->save();
        $letter->timestamps = true;

        $spId = (int) $letter->id;
        BakInvestigasiService::syncSuratSanksiLinks(
            $investigasiId,
            $this->resolveLinkedStIds($investigasiId),
            [$spId]
        );

        DB::table('bak_investigasi')
            ->where('id', $investigasiId)
            ->update([
                'sanksi_surat_peringatan_id' => $spId,
                'sanksi_sp_detail' => $nomorData['nomor_surat'],
                'updated_at' => $now,
            ]);

        return [$spId];
    }

    /**
     * @return list<int>
     */
    private function resolveLinkedSpIds(int $investigasiId): array
    {
        if (Schema::hasTable('bak_investigasi_surat_sanksi')) {
            $ids = DB::table('bak_investigasi_surat_sanksi')
                ->where('bak_investigasi_id', $investigasiId)
                ->where('jenis', BakInvestigasiService::JENIS_SP)
                ->pluck('surat_id')
                ->map(static fn ($id) => (int) $id)
                ->filter(static fn ($id) => $id > 0)
                ->values()
                ->all();
            if ($ids !== []) {
                return $ids;
            }
        }

        $legacy = (int) (DB::table('bak_investigasi')->where('id', $investigasiId)->value('sanksi_surat_peringatan_id') ?? 0);

        return $legacy > 0 ? [$legacy] : [];
    }

    /**
     * @return list<int>
     */
    private function resolveLinkedStIds(int $investigasiId): array
    {
        if (!Schema::hasTable('bak_investigasi_surat_sanksi')) {
            $legacy = (int) (DB::table('bak_investigasi')->where('id', $investigasiId)->value('sanksi_surat_teguran_id') ?? 0);

            return $legacy > 0 ? [$legacy] : [];
        }

        return DB::table('bak_investigasi_surat_sanksi')
            ->where('bak_investigasi_id', $investigasiId)
            ->where('jenis', BakInvestigasiService::JENIS_ST)
            ->pluck('surat_id')
            ->map(static fn ($id) => (int) $id)
            ->filter(static fn ($id) => $id > 0)
            ->values()
            ->all();
    }

    private function resolveTerlaporKaryawanId(int $investigasiId): int
    {
        if (!Schema::hasTable('bak_investigasi_pihak')) {
            return 0;
        }

        $id = (int) DB::table('bak_investigasi_pihak')
            ->where('bak_investigasi_id', $investigasiId)
            ->where('peran', 'terlapor')
            ->whereNotNull('id_karyawan')
            ->orderBy('id')
            ->value('id_karyawan');

        return $id > 0 ? $id : 0;
    }
}
