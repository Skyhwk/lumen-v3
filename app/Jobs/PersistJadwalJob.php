<?php

namespace App\Jobs;

use App\Models\JobTask;
use App\Services\PersistJadwalOrchestrator;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class PersistJadwalJob extends Job
{
    /** @var string */
    protected $action;

    /** @var object|array */
    protected $payload;

    /** @var int */
    protected $jobTaskId;

    /** @var string|null */
    protected $actor;

    public function __construct(string $action, $payload, int $jobTaskId, $actor = null)
    {
        $this->action = $action;
        $this->payload = is_object($payload) ? $payload : (object) $payload;
        $this->jobTaskId = $jobTaskId;
        $this->actor = $actor;
    }

    public function handle()
    {
        PersistJadwalOrchestrator::ensureJobTaskColumns();

        $task = JobTask::find($this->jobTaskId);
        if (!$task) {
            Log::channel('sampling')->error('PersistJadwalJob: JobTask not found', [
                'job_task_id' => $this->jobTaskId,
                'action' => $this->action,
            ]);
            return;
        }

        $meta = $this->decodeMeta($task->meta ?? null);
        if (in_array((string) $task->status, ['done', 'skipped'], true) && !empty($meta['side_effects_done'])) {
            Log::channel('sampling')->info('PersistJadwalJob: already finished, skip retry', [
                'job_task_id' => $this->jobTaskId,
                'status' => $task->status,
            ]);
            return;
        }

        $this->updateTask('processing', 'Sedang memproses jadwal...', $meta);

        $context = [
            'job_task_id' => $this->jobTaskId,
            'action' => $this->action,
            'no_quotation' => $this->payload->no_quotation ?? null,
            'id_sampling' => $this->payload->id_sampling ?? null,
            'actor' => $this->actor,
        ];

        Log::channel('sampling')->info('=== PersistJadwalJob START ===', $context);

        try {
            // Temporary: perlebar window race saat uji dual-browser (insert/update).
            Log::channel('sampling')->info('PersistJadwalJob: sleep(3) before persist transaction', $context);
            sleep(3);

            $orchestrator = app(PersistJadwalOrchestrator::class);
            $result = $orchestrator->run($this->action, $this->payload);

            $status = $result['status'] ?? PersistJadwalOrchestrator::RESULT_FAILED;
            $message = $result['message'] ?? '';

            if ($status === PersistJadwalOrchestrator::RESULT_DONE && !empty($result['side_effects'])) {
                if (empty($meta['side_effects_done'])) {
                    $orchestrator->runSideEffects($result['side_effects'], $this->actor);
                    $meta['side_effects_done'] = true;
                    $meta['side_effects_at'] = Carbon::now()->toDateTimeString();
                }
            }

            $meta['result'] = $status;
            $meta['finished_at'] = Carbon::now()->toDateTimeString();
            $this->updateTask($status, $message, $meta);

            Log::channel('sampling')->info('=== PersistJadwalJob FINISH ===', array_merge($context, [
                'result' => $status,
                'message' => $message,
            ]));
        } catch (\Throwable $e) {
            $meta['error'] = $e->getMessage();
            $meta['error_line'] = $e->getLine();
            $meta['finished_at'] = Carbon::now()->toDateTimeString();
            $this->updateTask(
                PersistJadwalOrchestrator::RESULT_FAILED,
                $e->getMessage(),
                $meta
            );

            Log::channel('sampling')->error('=== PersistJadwalJob FAILED ===', array_merge($context, [
                'message' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]));
        }
    }

    private function updateTask(string $status, string $message, array $meta = []): void
    {
        $update = [
            'status' => $status,
            'timestamp' => Carbon::now()->format('Y-m-d H:i:s'),
        ];
        if (Schema::hasColumn('job_task', 'message')) {
            $update['message'] = $message;
        }
        if (Schema::hasColumn('job_task', 'meta')) {
            $update['meta'] = json_encode($meta);
        }
        JobTask::where('id', $this->jobTaskId)->update($update);
    }

    private function decodeMeta($raw): array
    {
        if (empty($raw)) {
            return [];
        }
        if (is_array($raw)) {
            return $raw;
        }
        $decoded = json_decode((string) $raw, true);
        return is_array($decoded) ? $decoded : [];
    }
}
