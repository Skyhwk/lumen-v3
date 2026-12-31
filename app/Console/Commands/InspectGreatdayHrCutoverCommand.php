<?php

namespace App\Console\Commands;

use App\Models\Hr\HrRequest;
use App\Services\Hr\WorkflowStatus;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class InspectGreatdayHrCutoverCommand extends Command
{
    protected $signature = 'greatday:inspect-hr-cutover';
    protected $description = 'Periksa pengajuan legacy aktif dan kesiapan detail HR tanpa menulis data';

    public function handle(): int
    {
        $legacy = DB::connection(config('greatday.legacy_apps_connection', 'intilab_apps'));
        $prod = DB::connection(config('greatday.produksi_connection', 'mysql'));
        $types = [
            'leave_requests' => [HrRequest::TYPE_LEAVE, 'hr_leave_detail'],
            'permission_requests' => [HrRequest::TYPE_PERMISSION, 'hr_permission_detail'],
            'overtime_requests' => [HrRequest::TYPE_OVERTIME, 'hr_overtime_detail'],
            'attendance_corrections' => [HrRequest::TYPE_ATTENDANCE_CORRECTION, 'hr_attendance_correction_detail'],
        ];
        $issues = 0;

        foreach ($types as $table => [$type, $detail]) {
            $unmapped = 0;
            $broken = 0;
            $rows = $legacy->table($table)->where('is_active', true)
                ->whereIn('status', WorkflowStatus::submitterInProgressStatuses())->select('id', 'status');
            foreach ($rows->cursor() as $row) {
                $map = $prod->table('hr_migration_map')->where([
                    'old_connection' => 'intilab_apps', 'old_table' => $table,
                    'old_id' => $row->id, 'new_table' => 'hr_request',
                ])->first();
                if (!$map) {
                    $unmapped++;
                    $this->line("  {$table} #{$row->id}: tanpa mapping ({$row->status})");
                    continue;
                }
                $request = $prod->table('hr_request')->where('id', $map->new_id)
                    ->where('request_type', $type)->where('is_active', true)->first();
                if (!$request || !$prod->table($detail)->where('request_id', $map->new_id)->exists()
                    || ($request->status === WorkflowStatus::PENDING
                        && !$prod->table('hr_approval_step')->where('request_id', $map->new_id)
                            ->where('step', 'atasan')->where('state', 'pending')->exists())) {
                    $broken++;
                    $this->line("  {$table} #{$row->id}: request/detail/step HR tidak lengkap");
                }
            }
            $issues += $unmapped + $broken;
            $this->info("{$table}: tanpa mapping={$unmapped}, HR tidak lengkap={$broken}");
        }

        $this->warn('Status legacy dapat kedaluwarsa. Cocokkan pengajuan sebelum cutover; pemeriksaan ini memakai mapping historis.');
        return $issues === 0 ? 0 : 1;
    }
}
