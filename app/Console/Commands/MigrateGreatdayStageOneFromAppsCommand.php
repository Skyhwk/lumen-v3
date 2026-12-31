<?php

namespace App\Console\Commands;

class MigrateGreatdayStageOneFromAppsCommand extends PrepareGreatdayStageOneCommand
{
    protected $signature = 'greatday:migrate-stage-one-from-apps {--apply : Tulis sinkronisasi satu kali ke produksi}';
    protected $description = 'Migrasi akun dan akses Greatday dari apps ketika sumber aktif masih legacy';

    protected function syncLegacyData(): bool
    {
        return true;
    }

}
