<?php

namespace App\Console\Commands;

use App\Services\PrgProjectSmokeRunner;
use Illuminate\Console\Command;

class PrgProjectSmokeCommand extends Command
{
    protected $signature = 'prg:smoke {--keep : Simpan data smoke (default rollback)}';

    protected $description = 'Smoke alur Project: charter → work package → tes → QA Gate';

    public function handle(PrgProjectSmokeRunner $runner): int
    {
        $this->info('=== Project smoke: charter → paket → tes → QA ===');
        $result = $runner->run((bool) $this->option('keep'));

        if (!empty($result['skipped'])) {
            $this->warn('SKIP: ' . ($result['message'] ?? 'dilewati'));

            return 0;
        }

        if (!empty($result['ok'])) {
            $this->info($result['message']);
            if (!empty($result['steps'])) {
                foreach ($result['steps'] as $key => $value) {
                    $this->line("  {$key}: {$value}");
                }
            }

            return 0;
        }

        $this->error('FAIL: ' . ($result['message'] ?? 'unknown'));

        return 1;
    }
}
