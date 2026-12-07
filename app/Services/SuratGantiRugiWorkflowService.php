<?php

namespace App\Services;

use App\Models\SuratPernyataanGantiRugiDisipliner;
use App\Support\DisiplinerSanksiJenis;
use App\Support\SuratGantiRugiStatus;
use App\Support\SuratTeguranStatus;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SuratGantiRugiWorkflowService
{
    public function applyWorkflowTabFilter($query, string $workflowTab): void
    {
        $tab = strtolower(trim($workflowTab));

        switch ($tab) {
            case 'todo':
                $query->where('gr.status', SuratGantiRugiStatus::TODO);
                break;
            case 'menunggu_kesanggupan':
                $query->where('gr.status', SuratGantiRugiStatus::MENUNGGU_KESANGGUPAN);
                break;
            case 'rilis':
            case 'terbit':
            case 'denda_terbit':
                $query->whereIn('gr.status', [
                    SuratGantiRugiStatus::TERBIT,
                    SuratGantiRugiStatus::KESANGGUPAN_DIISI,
                    SuratGantiRugiStatus::DENDA_TERBIT,
                ]);
                break;
            case 'semua':
                break;
            case 'pembuatan':
            default:
                $query->where('gr.status', SuratGantiRugiStatus::DRAFT);
                break;
        }
    }

    /**
     * @return array<string, int>
     */
    public function tabCounts(int $periode): array
    {
        $base = function () use ($periode) {
            $q = SuratPernyataanGantiRugiDisipliner::query()
                ->from('surat_pernyataan_ganti_rugi_disipliner as gr')
                ->where('gr.is_active', true);
            if ($periode >= 2000) {
                $q->whereYear('gr.created_at', $periode);
            }

            return $q;
        };

        return [
            'pembuatan' => (clone $base())->where('gr.status', SuratGantiRugiStatus::DRAFT)->count(),
            'todo' => (clone $base())->where('gr.status', SuratGantiRugiStatus::TODO)->count()
                + $this->countExternalTodoCandidates($periode),
            'menunggu_kesanggupan' => (clone $base())
                ->where('gr.status', SuratGantiRugiStatus::MENUNGGU_KESANGGUPAN)
                ->count(),
            'rilis' => (clone $base())->whereIn('gr.status', [
                SuratGantiRugiStatus::TERBIT,
                SuratGantiRugiStatus::KESANGGUPAN_DIISI,
                SuratGantiRugiStatus::DENDA_TERBIT,
            ])->count(),
            'semua' => (clone $base())->count(),
        ];
    }

    /**
     * Baris to-do dari ST/SP/investigasi yang belum punya dokumen ganti rugi aktif.
     *
     * @return Collection<int, object>
     */
    public function externalTodoCandidateRows(int $periode): Collection
    {
        $rows = collect();

        if (Schema::hasTable('surat_teguran_disipliner')) {
            $st = DB::table('surat_teguran_disipliner as std')
                ->leftJoin('master_karyawan as mk', 'std.karyawan_id', '=', 'mk.id')
                ->where('std.is_active', true)
                ->where('std.dengan_sanksi', true)
                ->whereRaw(DisiplinerSanksiJenis::sqlColumnContains('std.jenis_sanksi', DisiplinerSanksiJenis::GANTI_RUGI))
                ->whereNotIn('std.status', [SuratTeguranStatus::VOID, SuratTeguranStatus::CANCELLED])
                ->where(function ($q) {
                    $q->whereNull('std.surat_ganti_rugi_id')
                        ->orWhere('std.surat_ganti_rugi_id', 0);
                });
            if ($periode >= 2000) {
                $st->whereYear('std.created_at', $periode);
            }
            foreach ($st->select(
                'std.id as source_id',
                'std.nomor_surat',
                'std.karyawan_id',
                'std.bak_investigasi_id',
                'std.nominal_ganti_rugi',
                'std.created_at',
                'mk.nama_lengkap'
            )->get() as $item) {
                $rows->push($this->wrapExternalTodoRow('st', $item));
            }
        }

        if (Schema::hasTable('surat_peringatan_disipliner')
            && Schema::hasColumn('surat_peringatan_disipliner', 'dengan_sanksi')) {
            $sp = DB::table('surat_peringatan_disipliner as sp')
                ->leftJoin('master_karyawan as mk', 'sp.karyawan_id', '=', 'mk.id')
                ->where('sp.is_active', true)
                ->where('sp.dengan_sanksi', true)
                ->whereRaw(DisiplinerSanksiJenis::sqlColumnContains('sp.jenis_sanksi', DisiplinerSanksiJenis::GANTI_RUGI))
                ->where(function ($q) {
                    if (Schema::hasColumn('surat_peringatan_disipliner', 'surat_ganti_rugi_id')) {
                        $q->whereNull('sp.surat_ganti_rugi_id')
                            ->orWhere('sp.surat_ganti_rugi_id', 0);
                    }
                });
            if ($periode >= 2000) {
                $sp->whereYear('sp.created_at', $periode);
            }
            foreach ($sp->select(
                'sp.id as source_id',
                'sp.nomor_surat',
                'sp.karyawan_id',
                'sp.bak_investigasi_id',
                'sp.created_at',
                'mk.nama_lengkap'
            )->get() as $item) {
                $rows->push($this->wrapExternalTodoRow('sp', $item));
            }
        }

        if (Schema::hasTable('bak_investigasi')) {
            $inv = DB::table('bak_investigasi as bi')
                ->leftJoin('bak_investigasi_pihak as bip', function ($join) {
                    $join->on('bip.bak_investigasi_id', '=', 'bi.id')
                        ->where('bip.peran', '=', 'terlapor');
                })
                ->where('bi.sanksi_ganti_rugi', true)
                ->where('bi.is_active', true)
                ->whereNotIn('bi.status', ['void', 'batal', 'cancelled']);
            if ($periode >= 2000) {
                $inv->whereYear('bi.created_at', $periode);
            }
            $inv->whereNotExists(function ($sub) {
                $sub->select(DB::raw(1))
                    ->from('surat_pernyataan_ganti_rugi_disipliner as gr')
                    ->whereColumn('gr.bak_investigasi_id', 'bi.id')
                    ->where('gr.is_active', true)
                    ->where('gr.status', '!=', SuratGantiRugiStatus::VOID);
            });
            if (Schema::hasTable('surat_teguran_disipliner')) {
                $inv->whereNotExists(function ($sub) {
                    $sub->select(DB::raw(1))
                        ->from('surat_teguran_disipliner as std')
                        ->whereColumn('std.bak_investigasi_id', 'bi.id')
                        ->where('std.is_active', true)
                        ->where('std.dengan_sanksi', true)
                        ->whereRaw(DisiplinerSanksiJenis::sqlColumnContains('std.jenis_sanksi', DisiplinerSanksiJenis::GANTI_RUGI));
                });
            }
            foreach ($inv->select(
                'bi.id as source_id',
                'bi.no_document',
                'bi.created_at',
                'bip.nama as nama_lengkap'
            )->get() as $item) {
                $rows->push($this->wrapExternalTodoRow('investigasi', $item));
            }
        }

        return $rows;
    }

    private function countExternalTodoCandidates(int $periode): int
    {
        return $this->externalTodoCandidateRows($periode)->count();
    }

    private function wrapExternalTodoRow(string $type, object $item): object
    {
        $sourceLabels = [
            'st' => 'Surat Teguran',
            'sp' => 'Surat Peringatan',
            'investigasi' => 'Investigasi Awal',
        ];

        return (object) [
            'id' => null,
            'row_kind' => 'todo_external',
            'todo_source_type' => $type,
            'todo_source_id' => (int) ($item->source_id ?? 0),
            'todo_source_label' => $sourceLabels[$type] ?? strtoupper($type),
            'nomor_surat' => '-',
            'nomor_surat_teguran' => $type === 'st' ? ($item->nomor_surat ?? '-') : '-',
            'nomor_surat_sumber' => $item->nomor_surat ?? ($item->no_document ?? '-'),
            'case_code_label' => $type === 'investigasi' ? ($item->no_document ?? '-') : '-',
            'nama_karyawan' => $item->nama_lengkap ?? '-',
            'nominal_ganti_rugi' => $item->nominal_ganti_rugi ?? null,
            'nominal_label' => null,
            'status' => SuratGantiRugiStatus::TODO,
            'status_label' => 'To-do',
            'created_at' => $item->created_at ?? null,
            'can_input_kesanggupan' => false,
            'can_create_denda' => false,
            'can_view_pdf' => false,
            'can_edit' => false,
            'can_delete' => false,
            'can_print' => false,
            'can_void' => false,
            'todo_dilengkapi' => false,
            'investigasi_id' => $type === 'investigasi' ? (int) ($item->source_id ?? 0) : (int) ($item->bak_investigasi_id ?? 0),
            'bak_investigasi_id' => $type === 'investigasi' ? (int) ($item->source_id ?? 0) : (int) ($item->bak_investigasi_id ?? 0),
        ];
    }
}