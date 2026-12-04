<?php

namespace App\Http\Controllers\Concerns;

use App\Jobs\PersistJadwalJob;
use App\Models\JobTask;
use App\Services\PersistJadwalOrchestrator;
use Carbon\Carbon;
use Illuminate\Http\Request;

trait EnqueuesPersistJadwal
{
    protected function enqueuePersistJadwal(string $action, object $payload, string $noDocument = null)
    {
        PersistJadwalOrchestrator::ensureJobTaskColumns();

        $meta = [
            'action' => $action,
            'no_quotation' => $payload->no_quotation ?? null,
            'id_sampling' => $payload->id_sampling ?? null,
            'queued_by' => $this->karyawan ?? null,
            'queued_at' => Carbon::now()->toDateTimeString(),
            'queue_connection' => config('queue.default'),
        ];

        $row = [
            'job' => 'PersistJadwal:' . $action,
            'status' => 'queued',
            'no_document' => $noDocument ?: ($payload->no_quotation ?? $payload->no_document ?? '-'),
            'timestamp' => Carbon::now()->format('Y-m-d H:i:s'),
        ];
        if (\Illuminate\Support\Facades\Schema::hasColumn('job_task', 'message')) {
            $row['message'] = 'Sedang menyimpan jadwal...';
        }
        if (\Illuminate\Support\Facades\Schema::hasColumn('job_task', 'meta')) {
            $row['meta'] = json_encode($meta);
        }

        $jobTaskId = JobTask::insertGetId($row);

        $this->dispatch(new PersistJadwalJob($action, $payload, (int) $jobTaskId, $this->karyawan ?? null));

        return response()->json([
            'message' => 'Sedang menyimpan jadwal...',
            'status' => 'queued',
            'job_id' => (int) $jobTaskId,
            'action' => $action,
        ], 202);
    }

    public function persistJadwalStatus(Request $request)
    {
        PersistJadwalOrchestrator::ensureJobTaskColumns();

        $jobId = (int) $request->input('job_id', 0);
        if ($jobId <= 0) {
            return response()->json(['message' => 'Gagal memproses jadwal. Silakan coba lagi.', 'status' => 'error'], 422);
        }

        $task = JobTask::find($jobId);
        if (!$task) {
            return response()->json(['message' => 'Proses jadwal tidak ditemukan. Silakan coba lagi.', 'status' => 'error'], 404);
        }

        $meta = [];
        if (!empty($task->meta)) {
            $decoded = json_decode((string) $task->meta, true);
            $meta = is_array($decoded) ? $decoded : [];
        }

        return response()->json([
            'job_id' => (int) $task->id,
            'job' => $task->job,
            'status' => $task->status,
            'message' => $task->message ?? $this->defaultPersistMessage((string) $task->status),
            'no_document' => $task->no_document,
            'timestamp' => $task->timestamp,
            'meta' => $meta,
        ]);
    }

    private function defaultPersistMessage(string $status): string
    {
        switch ($status) {
            case 'queued':
            case 'processing':
                return 'Sedang menyimpan jadwal...';
            case 'done':
                return 'Jadwal berhasil disimpan.';
            case 'skipped':
                return 'Request ini sudah dijadwalkan. Silakan cek di menu Sampling Plan.';
            case 'failed':
                return 'Gagal menyimpan jadwal. Silakan coba lagi.';
            default:
                return 'Sedang memproses jadwal...';
        }
    }
}
