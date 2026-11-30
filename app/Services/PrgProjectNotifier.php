<?php

namespace App\Services;

use App\Models\MasterKaryawan;
use App\Models\PrgProject;
use App\Models\PrgWorkPackage;
use App\Services\Notification;
use Illuminate\Support\Facades\Log;

class PrgProjectNotifier
{
    public function notifyProjectReady(PrgProject $project, ?int $actorId = null): void
    {
        if ($this->shouldSkip($project)) {
            return;
        }
        $ids = [];
        if ((int) ($project->spv_karyawan_id ?? 0) > 0) {
            $ids[] = (int) $project->spv_karyawan_id;
            $ids[] = (int) ($project->manager_karyawan_id ?? 0);
        } else {
            $ids = array_merge($ids, $this->programmingSpvIds());
        }

        $this->send(
            $ids,
            $actorId,
            'Project Ready',
            $this->projectLine($project) . ' siap pecah Work Packages.',
            '/programmer/project/work-packages?project_id=' . $project->id
        );
    }

    public function notifyReadyForQa(PrgProject $project, ?int $actorId = null): void
    {
        if ($this->shouldSkip($project)) {
            return;
        }
        $ids = array_filter([
            (int) ($project->spv_karyawan_id ?? 0),
            (int) ($project->manager_karyawan_id ?? 0),
        ]);
        if (!$ids) {
            $ids = $this->programmingSpvIds();
        }

        $this->send(
            $ids,
            $actorId,
            'Project siap QA Gate',
            $this->projectLine($project) . ' semua paket selesai. Lanjut tes akhir.',
            '/programmer/project/qa-gate?project_id=' . $project->id
        );
    }

    public function notifyPackageAssigned(PrgProject $project, PrgWorkPackage $pkg, ?int $actorId = null): void
    {
        if ($this->shouldSkip($project)) {
            return;
        }
        $assignee = (int) ($pkg->assignee_karyawan_id ?? 0);
        if ($assignee < 1) {
            return;
        }

        $this->send(
            [$assignee],
            $actorId,
            'Paket di-assign ke Anda',
            $pkg->code . ' — ' . $pkg->title . ' (' . $this->projectLine($project) . ')',
            '/programmer/project/my-tasks'
        );
    }

    public function notifyQaFailed(PrgProject $project, array $packageIds, ?int $actorId = null): void
    {
        if ($this->shouldSkip($project)) {
            return;
        }
        $ids = array_filter([(int) ($project->manager_karyawan_id ?? 0)]);
        if ($packageIds) {
            $assignees = PrgWorkPackage::query()
                ->whereIn('id', $packageIds)
                ->pluck('assignee_karyawan_id')
                ->all();
            foreach ($assignees as $id) {
                $ids[] = (int) $id;
            }
        }

        $this->send(
            $ids,
            $actorId,
            'QA Gate gagal — rework',
            $this->projectLine($project) . ' dikembalikan ke in progress. Cek My Tasks.',
            '/programmer/project/my-tasks'
        );
    }

    public function notifyReleased(PrgProject $project, ?int $actorId = null): void
    {
        if ($this->shouldSkip($project)) {
            return;
        }
        $this->send(
            [(int) ($project->manager_karyawan_id ?? 0)],
            $actorId,
            'Project released',
            $this->projectLine($project) . ' sudah live / released.',
            '/programmer/project/release-checklist?project_id=' . $project->id
        );
    }

    private function shouldSkip(PrgProject $project): bool
    {
        if (env('APP_ENV') === 'testing') {
            return true;
        }
        $code = (string) ($project->code ?? '');

        return strpos($code, 'SMK-') === 0;
    }

    private function send(array $userIds, ?int $actorId, string $title, string $message, string $url): void
    {
        $ids = [];
        foreach ($userIds as $id) {
            $id = (int) $id;
            if ($id > 0 && $id !== (int) $actorId) {
                $ids[$id] = $id;
            }
        }
        $ids = array_values($ids);
        if (!$ids) {
            return;
        }

        try {
            Notification::whereIn('id', $ids)
                ->title($title)
                ->message($message)
                ->url($url)
                ->send();
        } catch (\Throwable $th) {
            Log::warning('PrgProjectNotifier gagal: ' . $th->getMessage());
        }
    }

    private function projectLine(PrgProject $project): string
    {
        return trim(($project->code ?: '') . ' ' . ($project->title ?: ''));
    }

    private function programmingSpvIds(): array
    {
        $deptId = (int) env('ATS_IT_PROGRAMMING_DEPARTMENT_ID', 7);

        return MasterKaryawan::query()
            ->where('is_active', 1)
            ->where('id_department', $deptId)
            ->where(function ($q) {
                $q->whereHas('jabatan', function ($jq) {
                    $jq->where('nama_jabatan', 'like', '%IT Programming%');
                })->orWhere('jabatan', 'like', '%IT Programming%');
            })
            ->get(['id', 'grade'])
            ->filter(function ($row) {
                $grade = strtoupper(trim((string) ($row->grade ?? '')));

                return $grade === 'SUPERVISOR' || strpos($grade, 'SUPERVISOR') !== false;
            })
            ->pluck('id')
            ->map(function ($id) {
                return (int) $id;
            })
            ->values()
            ->all();
    }
}
