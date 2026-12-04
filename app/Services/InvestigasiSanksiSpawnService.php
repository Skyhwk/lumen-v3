<?php

namespace App\Services;

use App\Support\InvestigasiStatusCase;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Generate to-do ST / SP / ganti rugi saat G.1 disimpan.
 */
class InvestigasiSanksiSpawnService
{
    /**
     * @param  array<string, mixed>  $g1
     */
    public function syncFromG1(int $investigasiId, array $g1, string $actor): void
    {
        if ($investigasiId <= 0 || !Schema::hasTable('bak_investigasi')) {
            return;
        }

        $statusCase = InvestigasiStatusCase::resolveFromG1($g1);
        $withSanksi = InvestigasiStatusCase::requiresSanksiDetail($statusCase);
        $sanksiSt = $withSanksi && BakInvestigasiService::g1Flag($g1, 'sanksi_st');
        $sanksiSp = $withSanksi && BakInvestigasiService::g1Flag($g1, 'sanksi_sp');
        $sanksiGr = $withSanksi && BakInvestigasiService::g1Flag($g1, 'sanksi_ganti_rugi');

        $stKaryawanIds = $sanksiSt
            ? BakInvestigasiService::normalizeSuratIds($g1['sanksi_st_karyawan_ids'] ?? null)
            : [];
        $spKaryawanIds = $sanksiSp
            ? BakInvestigasiService::normalizeSuratIds($g1['sanksi_sp_karyawan_ids'] ?? null)
            : [];
        $grStKaryawanIds = $sanksiGr
            ? array_values(array_intersect(
                BakInvestigasiService::normalizeSuratIds($g1['sanksi_gr_st_karyawan_ids'] ?? null),
                $stKaryawanIds
            ))
            : [];
        $grSpKaryawanIds = $sanksiGr
            ? array_values(array_intersect(
                BakInvestigasiService::normalizeSuratIds($g1['sanksi_gr_sp_karyawan_ids'] ?? null),
                $spKaryawanIds
            ))
            : [];
        $grKaryawanIds = array_values(array_unique(array_merge($grStKaryawanIds, $grSpKaryawanIds)));
        $harga = $sanksiGr ? BakInvestigasiService::parseMoneyValue($g1['sanksi_gr_harga_dasar_barang'] ?? null) : null;
        $persen = $sanksiGr ? BakInvestigasiService::parsePercentValue($g1['sanksi_gr_persentase'] ?? null) : null;

        $stIds = $sanksiSt
            ? app(SuratTeguranInvestigasiSpawnService::class)->syncForKaryawanIds(
                $investigasiId,
                $stKaryawanIds,
                $grStKaryawanIds,
                $actor,
                $harga,
                $persen
            )
            : $this->voidTodoLetters($investigasiId, BakInvestigasiService::JENIS_ST, $actor);

        $spIds = $sanksiSp
            ? app(SuratPeringatanInvestigasiSpawnService::class)->syncForKaryawanIds(
                $investigasiId,
                $spKaryawanIds,
                $grSpKaryawanIds,
                $actor,
                $harga,
                $persen
            )
            : $this->voidTodoLetters($investigasiId, BakInvestigasiService::JENIS_SP, $actor);

        BakInvestigasiService::syncSuratSanksiLinks($investigasiId, $stIds, $spIds);

        $gr = null;
        if ($sanksiGr) {
            $linkedStIds = $this->filterLetterIdsByKaryawan(
                BakInvestigasiService::JENIS_ST,
                $stIds,
                $grStKaryawanIds
            );
            $linkedSpIds = $this->filterLetterIdsByKaryawan(
                BakInvestigasiService::JENIS_SP,
                $spIds,
                $grSpKaryawanIds
            );
            $gr = app(SuratGantiRugiSpawnService::class)->syncFromInvestigasi(
                $investigasiId,
                $linkedStIds,
                $linkedSpIds,
                $actor,
                $grKaryawanIds,
                $harga,
                $persen
            );
        } else {
            app(SuratGantiRugiSpawnService::class)->voidFromInvestigasiIfTodo($investigasiId, $actor);
        }

        $this->persistInvSanksiMeta($investigasiId, $stIds, $spIds, $gr, $g1, $sanksiGr, $grKaryawanIds);
    }

    /**
     * @param  list<int>  $stIds
     * @param  list<int>  $spIds
     * @param  array<string, mixed>  $g1
     * @param  list<int>  $grKaryawanIds
     */
    private function persistInvSanksiMeta(
        int $investigasiId,
        array $stIds,
        array $spIds,
        $gr,
        array $g1,
        bool $sanksiGr,
        array $grKaryawanIds = []
    ): void {
        $stDetail = $this->labelSt($stIds);
        $spDetail = $this->labelSp($spIds);
        $grNomor = $gr && trim((string) ($gr->nomor_surat ?? '')) !== ''
            ? trim((string) $gr->nomor_surat)
            : null;
        $grDetail = $sanksiGr ? $this->labelGr($grKaryawanIds, $grNomor) : null;

        $update = [
            'sanksi_surat_teguran_id' => $stIds[0] ?? null,
            'sanksi_surat_peringatan_id' => $spIds[0] ?? null,
            'sanksi_st_detail' => $stDetail,
            'sanksi_sp_detail' => $spDetail,
            'sanksi_ganti_rugi_detail' => $grDetail,
            'updated_at' => Carbon::now(),
        ];

        DB::table('bak_investigasi')->where('id', $investigasiId)->update($update);
    }

    /**
     * @param  list<int>  $ids
     */
    private function labelSt(array $ids): ?string
    {
        if ($ids === [] || !Schema::hasTable('surat_teguran_disipliner')) {
            return null;
        }

        $rows = DB::table('surat_teguran_disipliner as st')
            ->leftJoin('master_karyawan as mk', 'mk.id', '=', 'st.karyawan_id')
            ->whereIn('st.id', $ids)
            ->get(['st.id', 'st.nomor_surat', 'mk.nama_lengkap']);
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row->id] = $row;
        }

        $labels = [];
        foreach ($ids as $id) {
            $row = $byId[$id] ?? null;
            if ($row === null) {
                continue;
            }
            $nama = trim((string) ($row->nama_lengkap ?? ''));
            $nomor = trim((string) ($row->nomor_surat ?? ''));
            if ($nama !== '' && $nomor !== '') {
                $labels[] = $nama . ' — ' . $nomor;
            } elseif ($nomor !== '') {
                $labels[] = $nomor;
            } elseif ($nama !== '') {
                $labels[] = $nama;
            }
        }

        return $labels !== [] ? implode(', ', $labels) : null;
    }

    /**
     * @param  list<int>  $ids
     */
    private function labelSp(array $ids): ?string
    {
        if ($ids === [] || !Schema::hasTable('surat_peringatan_disipliner')) {
            return null;
        }

        $rows = DB::table('surat_peringatan_disipliner as sp')
            ->leftJoin('master_karyawan as mk', 'mk.id', '=', 'sp.karyawan_id')
            ->whereIn('sp.id', $ids)
            ->get(['sp.id', 'sp.nomor_surat', 'sp.jenis_peringatan', 'mk.nama_lengkap']);
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row->id] = $row;
        }

        $labels = [];
        foreach ($ids as $id) {
            $row = $byId[$id] ?? null;
            if ($row === null) {
                continue;
            }
            $nama = trim((string) ($row->nama_lengkap ?? ''));
            $jenis = trim((string) ($row->jenis_peringatan ?? ''));
            $nomor = trim((string) ($row->nomor_surat ?? ''));
            $surat = trim(($jenis !== '' ? $jenis . ' ' : '') . $nomor);
            if ($nama !== '' && $surat !== '') {
                $labels[] = $nama . ' — ' . $surat;
            } elseif ($surat !== '') {
                $labels[] = $surat;
            } elseif ($nama !== '') {
                $labels[] = $nama;
            }
        }

        return $labels !== [] ? implode(', ', $labels) : null;
    }

    /**
     * @param  list<int>  $karyawanIds
     */
    private function labelGr(array $karyawanIds, ?string $nomor): ?string
    {
        $names = [];
        if ($karyawanIds !== [] && Schema::hasTable('master_karyawan')) {
            $byId = DB::table('master_karyawan')
                ->whereIn('id', $karyawanIds)
                ->pluck('nama_lengkap', 'id');
            foreach ($karyawanIds as $id) {
                $nama = trim((string) ($byId[$id] ?? ''));
                if ($nama !== '') {
                    $names[] = $nama;
                }
            }
        }
        $namaList = $names !== [] ? implode(', ', $names) : null;
        $nomor = trim((string) ($nomor ?? ''));
        $nomor = $nomor !== '' ? $nomor : null;
        if ($namaList && $nomor) {
            return $namaList . ' — ' . $nomor;
        }

        return $namaList ?: $nomor;
    }

    /**
     * @param  list<int>  $letterIds
     * @param  list<int>  $karyawanIds
     * @return list<int>
     */
    private function filterLetterIdsByKaryawan(string $jenis, array $letterIds, array $karyawanIds): array
    {
        if ($letterIds === [] || $karyawanIds === []) {
            return [];
        }
        $wanted = array_flip($karyawanIds);
        $table = $jenis === BakInvestigasiService::JENIS_SP
            ? 'surat_peringatan_disipliner'
            : 'surat_teguran_disipliner';
        if (!Schema::hasTable($table)) {
            return [];
        }

        $rows = DB::table($table)->whereIn('id', $letterIds)->get(['id', 'karyawan_id']);
        $out = [];
        foreach ($rows as $row) {
            $kid = (int) ($row->karyawan_id ?? 0);
            if ($kid > 0 && isset($wanted[$kid])) {
                $out[] = (int) $row->id;
            }
        }

        return $out;
    }

    /**
     * @return list<int>
     */
    private function voidTodoLetters(int $investigasiId, string $jenis, string $actor): array
    {
        $kept = [];
        $now = Carbon::now('Asia/Jakarta');
        $actorName = trim($actor) !== '' ? $actor : 'Sistem (Investigasi Awal)';

        if ($jenis === BakInvestigasiService::JENIS_ST && Schema::hasTable('surat_teguran_disipliner')
            && Schema::hasColumn('surat_teguran_disipliner', 'bak_investigasi_id')
        ) {
            $rows = DB::table('surat_teguran_disipliner')
                ->where('bak_investigasi_id', $investigasiId)
                ->where('is_active', true)
                ->get(['id', 'status']);
            foreach ($rows as $row) {
                if ((string) ($row->status ?? '') === 'todo') {
                    DB::table('surat_teguran_disipliner')->where('id', $row->id)->update([
                        'status' => 'void',
                        'is_active' => false,
                        'updated_by' => $actorName,
                        'updated_at' => $now,
                    ]);
                    continue;
                }
                $kept[] = (int) $row->id;
            }
        }

        if ($jenis === BakInvestigasiService::JENIS_SP && Schema::hasTable('surat_peringatan_disipliner')
            && Schema::hasColumn('surat_peringatan_disipliner', 'bak_investigasi_id')
        ) {
            $rows = DB::table('surat_peringatan_disipliner')
                ->where('bak_investigasi_id', $investigasiId)
                ->where('is_active', true)
                ->get(['id', 'status']);
            foreach ($rows as $row) {
                if ((string) ($row->status ?? '') === 'todo') {
                    DB::table('surat_peringatan_disipliner')->where('id', $row->id)->update([
                        'status' => 'void',
                        'is_active' => false,
                        'updated_by' => $actorName,
                        'updated_at' => $now,
                    ]);
                    continue;
                }
                $kept[] = (int) $row->id;
            }
        }

        return array_values(array_unique(array_filter($kept, static fn ($id) => $id > 0)));
    }
}
