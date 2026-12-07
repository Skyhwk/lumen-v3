<?php

namespace App\Services;

use App\Models\SuratPeringatanDisipliner;
use App\Support\SuratPeringatanStatus;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SuratPeringatanWorkflowService
{
    /** Mulai tahun ini, nomor surat dialokasikan sistem (format ISL-10-SPRG-YY####). */
    public const NOMOR_AUTO_FROM_YEAR = 2027;

    public function usesAutoNomorSurat(?Carbon $at = null): bool
    {
        $date = $at ? $at->copy()->timezone('Asia/Jakarta') : Carbon::now('Asia/Jakarta');

        return (int) $date->format('Y') >= self::NOMOR_AUTO_FROM_YEAR;
    }

    public function buildNomorPrefix(?Carbon $issueDate = null): string
    {
        $date = $issueDate ? $issueDate->copy()->timezone('Asia/Jakarta') : Carbon::now('Asia/Jakarta');
        $yy = $date->format('y');

        return "ISL-10-SPRG-{$yy}";
    }

    /**
     * @return array{nomor_surat: string, tahun_nomor: int, urutan_nomor: int, prefix: string}
     */
    public function metaFromExistingNomor(string $nomorSurat, ?Carbon $issueDate = null): array
    {
        $nomor = trim($nomorSurat);
        $date = $issueDate ? $issueDate->copy()->timezone('Asia/Jakarta') : Carbon::now('Asia/Jakarta');
        $seq = 0;
        if (preg_match('/ISL-10-SPRG-\d{2}(\d{4})$/', $nomor, $m)) {
            $seq = (int) $m[1];
        } elseif (preg_match('/(\d{4})$/', $nomor, $m)) {
            $seq = (int) $m[1];
        }

        return [
            'nomor_surat' => $nomor,
            'tahun_nomor' => (int) $date->format('Y'),
            'urutan_nomor' => max(0, $seq),
            'prefix' => $this->buildNomorPrefix($date),
        ];
    }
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
    public function capabilityFlags(SuratPeringatanDisipliner $letter, ?string $grade): array
    {
        $status = (string) $letter->status;

        // Edit/hapus/ajukan mengikuti status (draf & to-do). Hak menu dicek di frontend; API hanya cek status.
        return [
            'can_edit' => $this->canStaffEdit($status),
            'can_delete' => $this->canStaffDelete($status),
            'can_submit' => $this->canStaffSubmit($status),
            'can_verify' => $status === SuratPeringatanStatus::MENUNGGU_VERIFIKASI && $this->canVerifyByGrade($grade),
            'can_void_spv' => in_array($status, [
                SuratPeringatanStatus::MENUNGGU_VERIFIKASI,
                SuratPeringatanStatus::MENUNGGU_PENGESAHAN,
            ], true) && $this->canVoidBeforeIssuedByGrade($grade),
            'can_approve' => $status === SuratPeringatanStatus::MENUNGGU_PENGESAHAN && $this->canApproveByGrade($grade),
            'can_void_manager' => in_array($status, [
                SuratPeringatanStatus::MENUNGGU_PENGESAHAN,
                SuratPeringatanStatus::KELENGKAPAN_DOKUMEN,
                SuratPeringatanStatus::ISSUED,
            ], true) && $this->isManager($grade),
            'can_upload_ttd_basah' => $status === SuratPeringatanStatus::KELENGKAPAN_DOKUMEN,
            'can_download_ttd_basah' => SuratPeringatanStatus::isPostPengesahan($status),
            'can_view_pdf' => in_array($status, SuratPeringatanStatus::rekapAllStatuses(), true),
        ];
    }

    public function canStaffEdit(string $status): bool
    {
        return in_array($status, SuratPeringatanStatus::staffEditable(), true);
    }

    public function canStaffDelete(string $status): bool
    {
        return in_array($status, SuratPeringatanStatus::staffDeletable(), true);
    }

    public function canStaffSubmit(string $status): bool
    {
        return in_array($status, SuratPeringatanStatus::staffEditable(), true);
    }

    /**
     * Format: ISL-10-SPRG-{YY}{urutan 4 digit}, contoh ISL-10-SPRG-270001.
     *
     * @param  bool  $lockForUpdate  Gunakan true di dalam DB::transaction saat menyimpan.
     * @return array{nomor_surat: string, tahun_nomor: int, urutan_nomor: int, prefix: string}
     */
    public function generateNextNomorSurat(string $jenisPeringatan = 'SP1', bool $lockForUpdate = false): array
    {
        unset($jenisPeringatan);

        $date = Carbon::now('Asia/Jakarta');
        $year = (int) $date->format('Y');
        $prefix = $this->buildNomorPrefix($date);

        $query = SuratPeringatanDisipliner::query()
            ->where('nomor_surat', 'like', $prefix . '%');

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $maxSeq = 0;
        foreach ($query->select(['nomor_surat', 'urutan_nomor'])->get() as $row) {
            $fromUrutan = (int) ($row->urutan_nomor ?? 0);
            if ($fromUrutan > 0) {
                $maxSeq = max($maxSeq, $fromUrutan);
            }
            $nomor = trim((string) ($row->nomor_surat ?? ''));
            if ($nomor !== '' && preg_match('/ISL-10-SPRG-\d{2}(\d{4})$/', $nomor, $m)) {
                $maxSeq = max($maxSeq, (int) $m[1]);
            }
        }

        $seq = $maxSeq + 1;
        $nomor = $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);

        return [
            'nomor_surat' => $nomor,
            'tahun_nomor' => $year,
            'urutan_nomor' => $seq,
            'prefix' => $prefix,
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
                $query->where('spd.status', SuratPeringatanStatus::TODO);
                break;
            case 'pengesahan':
                $query->whereIn('spd.status', [
                    SuratPeringatanStatus::MENUNGGU_VERIFIKASI,
                    SuratPeringatanStatus::MENUNGGU_PENGESAHAN,
                ]);
                break;
            case 'kelengkapan_dokumen':
                $query->where('spd.status', SuratPeringatanStatus::KELENGKAPAN_DOKUMEN);
                break;
            case 'dokumen_rilis':
                $query->where('spd.status', SuratPeringatanStatus::ISSUED);
                break;
            case 'rekap_all':
                $query->whereIn('spd.status', SuratPeringatanStatus::rekapAllStatuses());
                break;
            case 'pembuatan':
            default:
                $query->where('spd.status', SuratPeringatanStatus::DRAFT);
                break;
        }
    }

    /**
     * @return array<string, int>
     */
    public function tabCounts(int $periode): array
    {
        $base = SuratPeringatanDisipliner::query()->where('is_active', true);
        if ($periode >= 2000) {
            $base->whereYear('created_at', $periode);
        }

        return [
            'pembuatan' => (clone $base)->where('status', SuratPeringatanStatus::DRAFT)->count(),
            'todo' => (clone $base)->where('status', SuratPeringatanStatus::TODO)->count(),
            'pengesahan' => (clone $base)->whereIn('status', [
                SuratPeringatanStatus::MENUNGGU_VERIFIKASI,
                SuratPeringatanStatus::MENUNGGU_PENGESAHAN,
            ])->count(),
            'kelengkapan_dokumen' => (clone $base)->where('status', SuratPeringatanStatus::KELENGKAPAN_DOKUMEN)->count(),
            'dokumen_rilis' => (clone $base)->where('status', SuratPeringatanStatus::ISSUED)->count(),
            'rekap_all' => (clone $this->rekapAllCountQuery($periode))->count(),
        ];
    }

    private function rekapAllCountQuery(int $periode)
    {
        $query = SuratPeringatanDisipliner::query()->whereIn('status', SuratPeringatanStatus::rekapAllStatuses());
        if ($periode >= 2000) {
            $query->whereYear('created_at', $periode);
        }

        return $query;
    }

    public function assertCanVerify(?string $grade): void
    {
        if (!$this->canVerifyByGrade($grade)) {
            throw new \RuntimeException('Hanya Supervisor atau Manager yang dapat memverifikasi surat peringatan.');
        }
    }

    public function assertCanApproveManager(?string $grade): void
    {
        if (!$this->canApproveByGrade($grade)) {
            throw new \RuntimeException('Hanya Manager yang dapat mengesahkan surat peringatan.');
        }
    }

    public function assertCanVoidSpv(?string $grade, string $status): void
    {
        if (!$this->canVoidBeforeIssuedByGrade($grade)) {
            throw new \RuntimeException('Hanya Supervisor atau Manager yang dapat void pada tahap ini.');
        }
        if (!in_array($status, [
            SuratPeringatanStatus::MENUNGGU_VERIFIKASI,
            SuratPeringatanStatus::MENUNGGU_PENGESAHAN,
        ], true)) {
            throw new \RuntimeException('Surat peringatan tidak dapat di-void oleh SPV pada status ini.');
        }
    }

    public function assertCanVoidManager(?string $grade, string $status): void
    {
        if (!$this->isManager($grade)) {
            throw new \RuntimeException('Hanya Manager yang dapat void pada tahap ini.');
        }
        if (!in_array($status, [
            SuratPeringatanStatus::MENUNGGU_PENGESAHAN,
            SuratPeringatanStatus::KELENGKAPAN_DOKUMEN,
            SuratPeringatanStatus::ISSUED,
        ], true)) {
            throw new \RuntimeException('Surat peringatan tidak dapat di-void oleh Manager pada status ini.');
        }
    }
}