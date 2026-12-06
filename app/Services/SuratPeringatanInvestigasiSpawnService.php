<?php

namespace App\Services;

use App\Models\SuratPeringatanDisipliner;
use App\Support\DisiplinerSanksiJenis;
use App\Support\SuratPeringatanListField;
use App\Support\SuratPeringatanStatus;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * To-do Surat Peringatan dari G.1 — satu record per pihak yang dipilih.
 */
class SuratPeringatanInvestigasiSpawnService
{
    /**
     * @param  list<int>  $karyawanIds
     * @param  list<int>  $gantiRugiKaryawanIds
     * @return list<int>
     */
    public function syncForKaryawanIds(
        int $investigasiId,
        array $karyawanIds,
        array $gantiRugiKaryawanIds,
        string $actor,
        ?float $hargaDasar = null,
        ?float $persentase = null
    ): array {
        if ($investigasiId <= 0 || !Schema::hasTable('surat_peringatan_disipliner')) {
            return [];
        }

        $inv = DB::table('bak_investigasi')->where('id', $investigasiId)->where('is_active', true)->first();
        if ($inv === null) {
            return [];
        }

        $wanted = BakInvestigasiService::normalizeSuratIds($karyawanIds);
        $grWanted = array_flip(BakInvestigasiService::normalizeSuratIds($gantiRugiKaryawanIds));
        $existing = $this->lettersForInvestigasi($investigasiId);
        $keptIds = [];
        $now = Carbon::now('Asia/Jakarta');
        $actorName = trim($actor) !== '' ? $actor : 'Sistem (Investigasi Awal)';

        foreach ($existing as $letter) {
            $kid = (int) ($letter->karyawan_id ?? 0);
            if ($kid > 0 && in_array($kid, $wanted, true)) {
                $this->applySanksiFlags($letter, isset($grWanted[$kid]), $hargaDasar, $persentase);
                $letter->updated_by = $actorName;
                $letter->updated_at = $now;
                $letter->save();
                $keptIds[] = (int) $letter->id;
                continue;
            }

            if ((string) ($letter->status ?? '') === SuratPeringatanStatus::TODO) {
                $this->applySanksiFlags($letter, false, null, null);
                $letter->status = SuratPeringatanStatus::VOID;
                $letter->is_active = false;
                $letter->updated_by = $actorName;
                $letter->updated_at = $now;
                $letter->save();
                continue;
            }

            $keptIds[] = (int) $letter->id;
        }

        $existingKaryawan = [];
        foreach ($existing as $letter) {
            if ((int) $letter->id > 0 && in_array((int) $letter->id, $keptIds, true)) {
                $existingKaryawan[(int) $letter->karyawan_id] = true;
            }
        }

        $workflow = app(SuratPeringatanWorkflowService::class);
        $documentService = app(SuratPeringatanDocumentService::class);
        $lock = DB::transactionLevel() > 0;

        foreach ($wanted as $karyawanId) {
            if ($karyawanId <= 0 || isset($existingKaryawan[$karyawanId])) {
                continue;
            }

            $suggested = $documentService->suggestJenisPeringatan($karyawanId);
            $nomorData = $workflow->generateNextNomorSurat($suggested, $lock);
            $letter = new SuratPeringatanDisipliner();
            $fill = [
                'karyawan_id' => $karyawanId,
                'jenis_peringatan' => $suggested,
                'nomor_surat' => $nomorData['nomor_surat'],
                'tahun_nomor' => $nomorData['tahun_nomor'],
                'urutan_nomor' => $nomorData['urutan_nomor'],
                'tanggal_terbit' => $now->format('Y-m-d'),
                'tanggal_kejadian' => $inv->tanggal_kejadian ?? null,
                'uraian_pelanggaran' => $this->defaultUraian($inv),
                'catatan_hrd' => null,
                'masa_berlaku_bulan' => SuratPeringatanDocumentService::DEFAULT_MASA_BERLAKU_BULAN,
                'status' => SuratPeringatanStatus::TODO,
                'id_surat_sebelumnya' => $documentService->resolveIdSuratSebelumnya($karyawanId, $suggested),
                'created_by' => $actorName,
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
            $this->applySanksiFlags($letter, isset($grWanted[$karyawanId]), $hargaDasar, $persentase);
            $letter->timestamps = false;
            $letter->save();
            $letter->timestamps = true;

            $keptIds[] = (int) $letter->id;
            $existingKaryawan[$karyawanId] = true;
        }

        return array_values(array_unique(array_filter($keptIds, static fn ($id) => $id > 0)));
    }

    /**
     * @return list<int>
     */
    public function spawnAfterInvestigasiIssued(int $investigasiId): array
    {
        if ($investigasiId <= 0 || !Schema::hasTable('bak_investigasi')) {
            return [];
        }

        $inv = DB::table('bak_investigasi')->where('id', $investigasiId)->where('is_active', true)->first();
        if ($inv === null || empty($inv->sanksi_sp)) {
            return [];
        }

        $karyawanIds = BakInvestigasiService::resolveSanksiKaryawanIds($inv, BakInvestigasiService::JENIS_SP);
        if ($karyawanIds === []) {
            $fallback = $this->resolveTerlaporKaryawanId($investigasiId);
            $karyawanIds = $fallback > 0 ? [$fallback] : [];
        }
        if ($karyawanIds === []) {
            return BakInvestigasiService::getLinkedSuratIds($investigasiId, BakInvestigasiService::JENIS_SP, $inv);
        }

        $grIds = BakInvestigasiService::normalizeSuratIds($inv->sanksi_gr_sp_karyawan_ids ?? null);
        if ($grIds === [] && !empty($inv->sanksi_ganti_rugi)) {
            $grIds = BakInvestigasiService::normalizeSuratIds($inv->sanksi_gr_karyawan_ids ?? null) ?: $karyawanIds;
        }
        $harga = BakInvestigasiService::parseMoneyValue($inv->sanksi_gr_harga_dasar_barang ?? null);
        $persen = BakInvestigasiService::parsePercentValue($inv->sanksi_gr_persentase ?? null);

        return $this->syncForKaryawanIds(
            $investigasiId,
            $karyawanIds,
            $grIds,
            'Sistem (Investigasi Awal)',
            $harga,
            $persen
        );
    }

    /**
     * @return \Illuminate\Support\Collection<int, SuratPeringatanDisipliner>
     */
    private function lettersForInvestigasi(int $investigasiId)
    {
        $query = SuratPeringatanDisipliner::query()->where('is_active', true);
        if (Schema::hasColumn('surat_peringatan_disipliner', 'bak_investigasi_id')) {
            $query->where('bak_investigasi_id', $investigasiId);
        } else {
            $linked = BakInvestigasiService::getLinkedSuratIds($investigasiId, BakInvestigasiService::JENIS_SP);
            if ($linked === []) {
                return collect();
            }
            $query->whereIn('id', $linked);
        }

        return $query->orderBy('id')->get();
    }

    private function applySanksiFlags(
        SuratPeringatanDisipliner $letter,
        bool $withGantiRugi,
        ?float $hargaDasar = null,
        ?float $persentase = null
    ): void {
        if (!Schema::hasColumn('surat_peringatan_disipliner', 'dengan_sanksi')) {
            return;
        }

        $flags = DisiplinerSanksiJenis::decode($letter->jenis_sanksi ?? null);
        if ($withGantiRugi) {
            $letter->dengan_sanksi = true;
            if (!in_array(DisiplinerSanksiJenis::GANTI_RUGI, $flags, true)) {
                $flags[] = DisiplinerSanksiJenis::GANTI_RUGI;
            }
            $letter->jenis_sanksi = DisiplinerSanksiJenis::encode($flags);
            if (Schema::hasColumn('surat_peringatan_disipliner', 'harga_dasar_barang')) {
                $letter->harga_dasar_barang = $hargaDasar;
                $letter->persentase_ganti_rugi = $persentase;
                $letter->nominal_ganti_rugi = ($hargaDasar && $persentase)
                    ? round($hargaDasar * $persentase / 100)
                    : null;
            }
            return;
        }

        $flags = array_values(array_filter(
            $flags,
            static fn ($token) => $token !== DisiplinerSanksiJenis::GANTI_RUGI
        ));
        $letter->jenis_sanksi = DisiplinerSanksiJenis::encode($flags);
        if ($flags === []) {
            $letter->dengan_sanksi = false;
        }
        if ((string) ($letter->status ?? '') === SuratPeringatanStatus::TODO
            && Schema::hasColumn('surat_peringatan_disipliner', 'harga_dasar_barang')
        ) {
            $letter->harga_dasar_barang = null;
            $letter->persentase_ganti_rugi = null;
            $letter->nominal_ganti_rugi = null;
        }
    }

    private function defaultUraian(object $inv): string
    {
        $judul = trim((string) ($inv->judul_kejadian ?? ''));
        $items = $judul !== ''
            ? ['Dari Investigasi Awal: ' . $judul]
            : ['Dari Investigasi Awal — dilengkapi saat penyusunan surat.'];
        $encoded = SuratPeringatanListField::encode($items);

        return $encoded !== '' ? $encoded : json_encode($items, JSON_UNESCAPED_UNICODE);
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
