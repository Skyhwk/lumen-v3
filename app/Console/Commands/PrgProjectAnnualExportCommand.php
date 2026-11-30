<?php

namespace App\Console\Commands;

use App\Services\PrgProjectAnnualSnapshot;
use Illuminate\Console\Command;

class PrgProjectAnnualExportCommand extends Command
{
    protected $signature = 'prg:annual-export
                            {--from= : Tanggal awal Y-m-d}
                            {--to= : Tanggal akhir Y-m-d}
                            {--out= : Path file JSON}';

    protected $description = 'Export snapshot modul Project untuk lampiran laporan tahunan';

    public function handle(PrgProjectAnnualSnapshot $snapshot): int
    {
        $data = $snapshot->build($this->option('from'), $this->option('to'));
        $out = $this->option('out')
            ?: 'E:\\LAPORAN\\2026\\prg_project_annual.json';

        $dir = dirname($out);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            $this->error("Tidak bisa membuat folder {$dir}");

            return 1;
        }

        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        if (file_put_contents($out, $json) === false) {
            $this->error("Gagal menulis {$out}");

            return 1;
        }

        $panduanSrc = base_path('scripts/PANDUAN_PROJECT_SPV_STAFF.md');
        $panduanDest = $dir . DIRECTORY_SEPARATOR . 'PANDUAN_PROJECT_SPV_STAFF.md';
        if (is_file($panduanSrc)) {
            copy($panduanSrc, $panduanDest);
            $this->line("panduan → {$panduanDest}");
        }

        $this->info("json → {$out}");
        $kpis = $data['kpis'] ?? [];
        foreach ($kpis as $key => $value) {
            $this->line("  {$key}: {$value}");
        }

        return 0;
    }
}
