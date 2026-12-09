<?php

namespace App\Jobs;

use App\Models\JobTask;
use App\Services\KodeAnalisaService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

class RecordKodeAnalisaJob extends Job
{
    protected $noSampel;
    protected $tanggalScanned;
    protected $source;
    protected $scannedBy = null;

    public function __construct(string $noSampel, $tanggalScanned = null, string $source = 'scan_or_submit', ?string $scannedBy = null)
    {
        $this->noSampel = $noSampel;
        $this->tanggalScanned = $tanggalScanned;
        $this->source = $source;
        $this->scannedBy = $scannedBy;
    }

    public function handle()
    {
        $tanggal = $this->tanggalScanned
            ?: Carbon::now('Asia/Jakarta')->toDateString();

        try {
            $rows = (new KodeAnalisaService())->recordForSample($this->noSampel, $tanggal, $this->scannedBy);

            JobTask::where('job', 'RecordKodeAnalisa')
                ->where('no_document', $this->noSampel)
                ->where('status', 'processing')
                ->orderByDesc('id')
                ->limit(1)
                ->update([
                    'status' => 'success',
                    'timestamp' => Carbon::now()->format('Y-m-d H:i:s'),
                ]);

            // Log::info('RecordKodeAnalisaJob selesai.', [
            //     'no_sampel' => $this->noSampel,
            //     'source' => $this->source,
            //     'count' => $rows->count(),
            // ]);
        } catch (Throwable $e) {
            JobTask::where('job', 'RecordKodeAnalisa')
                ->where('no_document', $this->noSampel)
                ->where('status', 'processing')
                ->orderByDesc('id')
                ->limit(1)
                ->update([
                    'status' => 'failed',
                    'timestamp' => Carbon::now()->format('Y-m-d H:i:s'),
                ]);

            Log::error('RecordKodeAnalisaJob gagal: ' . $e->getMessage(), [
                'no_sampel' => $this->noSampel,
                'source' => $this->source,
                'line' => $e->getLine(),
            ]);

            throw $e;
        }
    }
}
