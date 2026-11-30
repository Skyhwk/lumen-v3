<?php

namespace App\Http\Controllers\api\Concerns;

use App\Models\MasterKaryawan;

trait PrgProjectAccess
{
    protected function gradeKey(): string
    {
        return strtoupper(trim((string) ($this->grade ?? '')));
    }

    protected function isProgrammingManager(): bool
    {
        $grade = $this->gradeKey();

        return in_array($grade, ['MANAGER', 'SENIOR MANAGER', 'DIRECTOR', 'DIREKTUR', 'DIREKSI'], true);
    }

    protected function isProgrammingSpv(): bool
    {
        $grade = $this->gradeKey();

        return $this->isProgrammingManager() || $grade === 'SUPERVISOR';
    }

    protected function ensureItProgramming(): void
    {
        if (!$this->isItProgrammingDivisionMember()) {
            abort(403, 'Hanya divisi IT Programming yang dapat mengakses modul Project.');
        }
    }

    /** Backlog, Board, Work Packages, Metrics — Manager & SPV. */
    protected function ensureProjectLeadAccess(): void
    {
        $this->ensureItProgramming();
        if (!$this->isProgrammingSpv()) {
            abort(403, 'Hanya Manager atau SPV yang dapat mengakses menu ini.');
        }
    }

    protected function frozenProjectMessage($project): ?string
    {
        $status = is_object($project) ? (string) ($project->status ?? '') : (string) $project;
        if ($status === 'on_hold') {
            return 'Project sedang ditahan (on hold). Resume dulu di Backlog.';
        }
        if ($status === 'cancelled') {
            return 'Project sudah dibatalkan.';
        }
        if ($status === 'closed') {
            return 'Project sudah ditutup.';
        }

        return null;
    }

    /** Manager atau SPV — boleh membuat charter di Backlog */
    protected function canCharterProject(): bool
    {
        return $this->isProgrammingSpv();
    }

    protected function isSpvOnlyCharter(): bool
    {
        return $this->isProgrammingSpv() && !$this->isProgrammingManager();
    }

    /** Staff / SPV / Manager Programming — bukan IT Support atau IT Manager. */
    protected function programmingTeamQuery()
    {
        $deptId = (int) env('ATS_IT_PROGRAMMING_DEPARTMENT_ID', 7);

        return MasterKaryawan::query()
            ->where('is_active', 1)
            ->where('id_department', $deptId)
            ->where(function ($q) {
                $q->whereHas('jabatan', function ($jq) {
                    $jq->where('nama_jabatan', 'like', '%IT Programming%');
                })->orWhere('jabatan', 'like', '%IT Programming%');
            });
    }

    protected function resolveProgrammingManagerKaryawanId(): int
    {
        $managerRow = $this->programmingTeamQuery()
            ->orderBy('id')
            ->get(['id', 'grade'])
            ->first(function ($row) {
                $grade = strtoupper(trim((string) ($row->grade ?? '')));

                return in_array($grade, ['MANAGER', 'SENIOR MANAGER', 'DIRECTOR', 'DIREKTUR', 'DIREKSI'], true);
            });

        if ($managerRow) {
            return (int) $managerRow->id;
        }

        return (int) ($this->user_id ?? 0);
    }

    protected function canEditProjectCharter($project): bool
    {
        if (!$project) {
            return false;
        }

        if ($this->isProgrammingManager()) {
            return true;
        }

        if ($this->isProgrammingSpv()) {
            return (int) ($project->spv_karyawan_id ?? 0) === (int) $this->user_id
                || (int) ($project->created_by ?? 0) === (int) $this->user_id
                || (int) ($project->manager_karyawan_id ?? 0) === (int) $this->user_id;
        }

        return (int) ($project->manager_karyawan_id ?? 0) === (int) $this->user_id;
    }
}