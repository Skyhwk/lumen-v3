<?php

namespace App\Console\Commands;

use App\Services\Hr\AbsensiPeriodeService;
use App\Services\Payroll\PayrollHeaderGeneratorService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class GeneratePayrollHeaders extends Command
{
    protected $signature = 'payroll:generate-headers
        {--period= : Bulan awal periode YYYY-MM, default bulan sebelumnya}
        {--grade= : Batasi STAFF atau SUPERVISOR (SPV)}
        {--dry-run : Tampilkan rencana tanpa menyimpan header}';

    protected $description = 'Buat header payroll untuk kelompok yang memiliki kandidat';

    public function handle(): int
    {
        $period = $this->option('period') ?? AbsensiPeriodeService::resolveTargetBulanYmStaff();
        $dryRun = (bool) $this->option('dry-run');
        $service = new PayrollHeaderGeneratorService(DB::connection());
        $grade = $this->option('grade');
        $result = $service->generate($period, $dryRun, $grade);
        if (!$dryRun) {
            Log::info("payroll:generate-headers $period", ['grade' => $grade] + $result);
        }
        $this->info(($dryRun ? 'Simulasi' : 'Generate') . " payroll $period");
        foreach ($result['groups'] as $group) {
            $this->line("{$group['action']} | {$group['label']} | {$group['count']} kandidat");
        }
        foreach ($result['warnings'] as $reason => $count) {
            $this->warn("Perlu diperiksa ($count): $reason");
        }
        $this->info(sprintf('%s %d, dilewati %d, jenis peringatan %d',
            $dryRun ? 'Akan dibuat' : 'Dibuat', $result['created'], $result['skipped'], count($result['warnings'])
        ));

        return 0;
    }
}
