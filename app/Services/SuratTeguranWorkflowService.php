<?php

namespace App\Services;

use App\Models\SuratTeguranDisipliner;
use App\Support\SuratTeguranStatus;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SuratTeguranWorkflowService
{
    public function normalizeGrade(?string $grade): string
    {
        return strtoupper(trim(str_replace('_', ' ', (string) $grade)));
    }

    public function isSupervisor(?string $grade): bool
    {
        return $this->normalizeGrade($grade) === 'SUPERVISOR';
    }

    public function isManager(?string $grade): bool
    {
        return in_array($this->normalizeGrade($grade), ['MANAGER', 'SENIOR MANAGER', 'DIRECTOR'], true);
    }

    public function isStaff(?string $grade): bool
    {
        return $this->normalizeGrade($grade) === 'STAFF';
    }

    /** Verifikasi SPV: grade Supervisor atau Manager (dan setara). */
    public function canVerifyByGrade(?string $grade): bool
    {
        return $this->isSupervisor($grade) || $this->isManager($grade);
    }

    /** Pengesahan: grade Manager (dan setara). */
    public function canApproveByGrade(?string $grade): bool
    {
        return $this->isManager($grade);
    }

    /** Void tahap verifikasi / antre pengesahan sebelum terbit: SPV atau Manager. */
    public function canVoidBeforeIssuedByGrade(?string $grade): bool
    {
        return $this->canVerifyByGrade($grade);
    }

    /**
     * @return array<string, bool>
     */
    public function capabilityFlags(SuratTeguranDisipliner $letter, ?string $grade): array
    {
        $status = (string) $letter->status;

        // Edit/hapus/ajukan mengikuti status (draf & to-do). Hak menu dicek di frontend; API hanya cek status.
        return [
            'can_edit' => $this->canStaffEdit($status),
            'can_delete' => $this->canStaffDelete($status),
            'can_submit' => $this->canStaffSubmit($status),
            'can_verify' => $status === SuratTeguranStatus::MENUNGGU_VERIFIKASI && $this->canVerifyByGrade($grade),
            'can_void_spv' => in_array($status, [
                SuratTeguranStatus::MENUNGGU_VERIFIKASI,
                SuratTeguranStatus::MENUNGGU_PENGESAHAN,
            ], true) && $this->canVoidBeforeIssuedByGrade($grade),
            'can_approve' => $status === SuratTeguranStatus::MENUNGGU_PENGESAHAN && $this->canApproveByGrade($grade),
            'can_void_manager' => in_array($status, [
                SuratTeguranStatus::MENUNGGU_PENGESAHAN,
                SuratTeguranStatus::KELENGKAPAN_DOKUMEN,
                SuratTeguranStatus::ISSUED,
            ], true) && $this->isManager($grade),
            'can_upload_ttd_basah' => $status === SuratTeguranStatus::KELENGKAPAN_DOKUMEN,
            'can_download_ttd_basah' => SuratTeguranStatus::isPostPengesahan($status),
            'can_view_pdf' => in_array($status, SuratTeguranStatus::rekapAllStatuses(), true),
        ];
    }

    public function canStaffEdit(string $status): bool
    {
        return in_array($status, SuratTeguranStatus::staffEditable(), true);
    }

    public function canStaffDelete(string $status): bool
    {
        return in_array($status, SuratTeguranStatus::staffDeletable(), true);
    }

    public function canStaffSubmit(string $status): bool
    {
        return in_array($status, SuratTeguranStatus::staffEditable(), true);
    }

    public function generateNextNomorSurat(): array
    {
        $now = Carbon::now('Asia/Jakarta');
        $yy = $now->format('y');
        $prefix = "ISL.10.STGR.{$yy}";

        $latest = SuratTeguranDisipliner::query()
            ->where('nomor_surat', 'like', $prefix . '%')
            ->orderByDesc('id')
            ->value('nomor_surat');

        $seq = 1;
        if ($latest && preg_match('/(\d+)$/', (string) $latest, $m)) {
            $seq = max(1, (int) $m[1] + 1);
        }

        $nomor = $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);

        return [
            'nomor_surat' => $nomor,
            'tahun_nomor' => (int) $now->format('Y'),
            'urutan_nomor' => $seq,
        ];
    }

    /**
     * Filter query berdasarkan tab workflow.
     */
    public function applyWorkflowTabFilter($query, string $workflowTab): void
    {
        $tab = strtolower(trim($workflowTab));

        switch ($tab) {
            case 'todo':
                $query->where('std.status', SuratTeguranStatus::TODO);
                break;
            case 'pengesahan':
                $query->whereIn('std.status', [
                    SuratTeguranStatus::MENUNGGU_VERIFIKASI,
                    SuratTeguranStatus::MENUNGGU_PENGESAHAN,
                ]);
                break;
            case 'kelengkapan_dokumen':
                $query->where('std.status', SuratTeguranStatus::KELENGKAPAN_DOKUMEN);
                break;
            case 'dokumen_rilis':
                $query->where('std.status', SuratTeguranStatus::ISSUED);
                break;
            case 'rekap_all':
                $query->whereIn('std.status', SuratTeguranStatus::rekapAllStatuses());
                break;
            case 'pembuatan':
            default:
                $query->where('std.status', SuratTeguranStatus::DRAFT);
                break;
        }
    }

    /**
     * @return array<string, int>
     */
    public function tabCounts(int $periode): array
    {
        $base = SuratTeguranDisipliner::query()->where('is_active', true);
        if ($periode >= 2000) {
            $base->whereYear('created_at', $periode);
        }

        return [
            'pembuatan' => (clone $base)->where('status', SuratTeguranStatus::DRAFT)->count(),
            'todo' => (clone $base)->where('status', SuratTeguranStatus::TODO)->count(),
            'pengesahan' => (clone $base)->whereIn('status', [
                SuratTeguranStatus::MENUNGGU_VERIFIKASI,
                SuratTeguranStatus::MENUNGGU_PENGESAHAN,
            ])->count(),
            'kelengkapan_dokumen' => (clone $base)->where('status', SuratTeguranStatus::KELENGKAPAN_DOKUMEN)->count(),
            'dokumen_rilis' => (clone $base)->where('status', SuratTeguranStatus::ISSUED)->count(),
            'rekap_all' => (clone $this->rekapAllCountQuery($periode))->count(),
        ];
    }

    private function rekapAllCountQuery(int $periode)
    {
        $query = SuratTeguranDisipliner::query()->whereIn('status', SuratTeguranStatus::rekapAllStatuses());
        if ($periode >= 2000) {
            $query->whereYear('created_at', $periode);
        }

        return $query;
    }

    public function assertCanVerify(?string $grade): void
    {
        if (!$this->canVerifyByGrade($grade)) {
            throw new \RuntimeException('Hanya Supervisor atau Manager yang dapat memverifikasi surat teguran.');
        }
    }

    public function assertCanApproveManager(?string $grade): void
    {
        if (!$this->canApproveByGrade($grade)) {
            throw new \RuntimeException('Hanya Manager yang dapat mengesahkan surat teguran.');
        }
    }

    public function assertCanVoidSpv(?string $grade, string $status): void
    {
        if (!$this->canVoidBeforeIssuedByGrade($grade)) {
            throw new \RuntimeException('Hanya Supervisor atau Manager yang dapat void pada tahap ini.');
        }
        if (!in_array($status, [
            SuratTeguranStatus::MENUNGGU_VERIFIKASI,
            SuratTeguranStatus::MENUNGGU_PENGESAHAN,
        ], true)) {
            throw new \RuntimeException('Surat teguran tidak dapat di-void oleh SPV pada status ini.');
        }
    }

    public function assertCanVoidManager(?string $grade, string $status): void
    {
        if (!$this->isManager($grade)) {
            throw new \RuntimeException('Hanya Manager yang dapat void pada tahap ini.');
        }
        if (!in_array($status, [
            SuratTeguranStatus::MENUNGGU_PENGESAHAN,
            SuratTeguranStatus::KELENGKAPAN_DOKUMEN,
            SuratTeguranStatus::ISSUED,
        ], true)) {
            throw new \RuntimeException('Surat teguran tidak dapat di-void oleh Manager pada status ini.');
        }
    }
}