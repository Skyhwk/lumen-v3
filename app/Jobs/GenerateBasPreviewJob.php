<?php

namespace App\Jobs;

use App\Models\JobTask;
use App\Services\AppsBasService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class GenerateBasPreviewJob extends Job
{
    public $timeout = 900;
    public $tries = 1;

    protected $jobId;
    protected $payload;
    protected $karyawan;
    protected $userId;

    public function __construct(string $jobId, array $payload, $karyawan = null, $userId = null)
    {
        $this->jobId = $jobId;
        $this->payload = $payload;
        $this->karyawan = $karyawan;
        $this->userId = $userId;
    }

    public function handle()
    {
        @ini_set('memory_limit', '1024M');
        @set_time_limit(900);

        $this->updateCache([
            'status' => 'processing',
            'progress' => 10,
            'message' => 'Menyiapkan data sampel…',
        ]);

        try {
            $service = new AppsBasService($this->karyawan, $this->userId);
            $request = new Request($this->payload);
            $filename = $service->executePreviewGeneration($request, function ($progress, $message) {
                $this->updateCache([
                    'status' => 'processing',
                    'progress' => $progress,
                    'message' => $message,
                ]);
            });

            $this->updateCache([
                'status' => 'success',
                'progress' => 100,
                'filename' => $filename,
                'message' => 'Preview siap',
                'data' => [$filename],
            ]);
            $this->updateJobTask('success', $filename);
        } catch (\Throwable $e) {
            Log::error('GenerateBasPreviewJob failed: ' . $e->getMessage(), [
                'job_id' => $this->jobId,
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);
            $this->updateCache([
                'status' => 'failed',
                'progress' => 100,
                'message' => $e->getMessage(),
                'filename' => null,
            ]);
            $this->updateJobTask('failed', $e->getMessage());
            throw $e;
        }
    }

    protected function cacheKey(): string
    {
        return 'bas_preview:' . $this->jobId;
    }

    protected function updateCache(array $patch): void
    {
        $current = Cache::get($this->cacheKey(), []);
        if (!is_array($current)) {
            $current = [];
        }
        Cache::put($this->cacheKey(), array_merge($current, $patch, [
            'job_id' => $this->jobId,
            'updated_at' => Carbon::now()->toDateTimeString(),
        ]), Carbon::now()->addHours(2));
    }

    protected function updateJobTask(string $status, ?string $message = null): void
    {
        if (!Schema::hasTable('job_task')) {
            return;
        }

        $noDocument = (string) ($this->payload['no_document'] ?? '');
        $msg = 'GenerateBasPreviewJob|' . $this->jobId . '|' . ($message ?: $status);

        $update = [
            'status' => $status,
            'timestamp' => Carbon::now()->format('Y-m-d H:i:s'),
        ];
        if (Schema::hasColumn('job_task', 'message')) {
            $update['message'] = mb_substr($msg, 0, 500);
        }

        try {
            $affected = 0;
            if (Schema::hasColumn('job_task', 'message')) {
                $affected = DB::table('job_task')
                    ->where('job', 'GenerateBasPreviewJob')
                    ->where('message', 'like', '%' . $this->jobId . '%')
                    ->update($update);
            }

            if (!$affected && $noDocument !== '') {
                $affected = DB::table('job_task')
                    ->where('job', 'GenerateBasPreviewJob')
                    ->where('no_document', $noDocument)
                    ->where('status', 'processing')
                    ->orderByDesc('id')
                    ->limit(1)
                    ->update($update);
            }

            if (!$affected) {
                $insert = [
                    'job' => 'GenerateBasPreviewJob',
                    'status' => $status,
                    'no_document' => $noDocument !== '' ? $noDocument : $this->jobId,
                    'timestamp' => Carbon::now()->format('Y-m-d H:i:s'),
                ];
                if (Schema::hasColumn('job_task', 'message')) {
                    $insert['message'] = mb_substr($msg, 0, 500);
                }
                DB::table('job_task')->insert($insert);
            }
        } catch (\Throwable $e) {
            Log::warning('GenerateBasPreviewJob update job_task gagal: ' . $e->getMessage());
        }
    }
}
