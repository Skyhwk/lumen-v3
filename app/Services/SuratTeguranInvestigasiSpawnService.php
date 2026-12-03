<?php

namespace App\Services;

use App\Models\SuratTeguranDisipliner;
use App\Support\SuratTeguranStatus;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Saat F1 diterbitkan dengan sanksi ST tanpa ST terpilih, buat record to-do (nomor + karyawan).
 */
class SuratTeguranInvestigasiSpawnService
{
    public function spawnAfterInvestigasiIssued(int $investigasiId): array
    {
        if ($investigasiId <= 0 || !Schema::hasTable('bak_investigasi')) {
            return [];
        }

        $inv = DB::table('bak_investigasi')->where('id', $investigasiId)->where('is_active', true)->first();
        if ($inv === null || empty($inv->sanksi_st)) {
            return [];
        }

        $existingIds = $this->resolveLinkedStIds($investigasiId);
        if ($existingIds !== []) {
            return $existingIds;
        }

        $karyawanId = $this->resolveTerlaporKaryawanId($investigasiId);
        if ($karyawanId <= 0) {
            return [];
        }

        $workflow = app(SuratTeguranWorkflowService::class);
        $nomorData = $workflow->generateNextNomorSurat();
        $now = Carbon::now('Asia/Jakarta');

        $letter = new SuratTeguranDisipliner();
        $letter->fill([
            'karyawan_id' => $karyawanId,
            'nomor_surat' => $nomorData['nomor_surat'],
            'tahun_nomor' => $nomorData['tahun_nomor'],
            'urutan_nomor' => $nomorData['urutan_nomor'],
            'perihal' => 'Surat Teguran — dari Investigasi Awal',
            'tanggal_terbit' => $now->format('Y-m-d'),
            'tanggal_kejadian' => $inv->tanggal_kejadian ?? null,
            'uraian_pelanggaran' => null,
            'status' => SuratTeguranStatus::TODO,
            'source' => 'investigasi',
            'bak_investigasi_id' => $investigasiId,
            'created_by' => 'Sistem (Investigasi Awal)',
            'is_active' => true,
            'created_at' => $now,
        ]);
        $letter->timestamps = false;
        $letter->save();
        $letter->timestamps = true;

        $stId = (int) $letter->id;
        BakInvestigasiService::syncSuratSanksiLinks($investigasiId, [$stId], $this->resolveLinkedSpIds($investigasiId));

        DB::table('bak_investigasi')
            ->where('id', $investigasiId)
            ->update([
                'sanksi_surat_teguran_id' => $stId,
                'sanksi_st_detail' => $nomorData['nomor_surat'],
                'updated_at' => $now,
            ]);

        return [$stId];
    }

    /**
     * @return list<int>
     */
    private function resolveLinkedStIds(int $investigasiId): array
    {
        if (Schema::hasTable('bak_investigasi_surat_sanksi')) {
            $ids = DB::table('bak_investigasi_surat_sanksi')
                ->where('bak_investigasi_id', $investigasiId)
                ->where('jenis', BakInvestigasiService::JENIS_ST)
                ->pluck('surat_id')
                ->map(static fn ($id) => (int) $id)
                ->filter(static fn ($id) => $id > 0)
                ->values()
                ->all();
            if ($ids !== []) {
                return $ids;
            }
        }

        $legacy = (int) (DB::table('bak_investigasi')->where('id', $investigasiId)->value('sanksi_surat_teguran_id') ?? 0);

        return $legacy > 0 ? [$legacy] : [];
    }

    /**
     * @return list<int>
     */
    private function resolveLinkedSpIds(int $investigasiId): array
    {
        if (!Schema::hasTable('bak_investigasi_surat_sanksi')) {
            $legacy = (int) (DB::table('bak_investigasi')->where('id', $investigasiId)->value('sanksi_surat_peringatan_id') ?? 0);

            return $legacy > 0 ? [$legacy] : [];
        }

        return DB::table('bak_investigasi_surat_sanksi')
            ->where('bak_investigasi_id', $investigasiId)
            ->where('jenis', BakInvestigasiService::JENIS_SP)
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