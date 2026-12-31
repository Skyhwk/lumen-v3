<?php
namespace App\Services;

use App\Helpers\HelperAutomatic;
use App\Models\AutomaticApprove;
use App\Models\Colorimetri;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class AutomaticApproveService
{
    private const APPROVED_BY = 'SYSTEM';

    public function run(): void
    {
        Log::channel('analyst_approve')->info('[AutomaticApprove] Mulai proses auto-approve');

        $rules = Cache::remember('automatic_approve_rules', Carbon::now()->addMinutes(5), function () {
            return AutomaticApprove::all();
        });
        if ($rules->isEmpty()) {
            Log::channel('analyst_approve')->info('[AutomaticApprove] Tidak ada template aktif');
        } else {
            foreach ($rules as $rule) {
                $this->processRule($rule);
            }
        }

        Log::channel('analyst_approve')->info('[AutomaticApprove] Selesai proses auto-approve');
    }

    private function processRule(AutomaticApprove $rule): void
    {
        $models = HelperAutomatic::getModelsByKategori($rule->id_kategori);

        if (empty($models)) {
            Log::channel('analyst_approve')->warning("[AutomaticApprove] Kategori {$rule->id_kategori} tidak ditemukan");
            return;
        }

        $threshold = $rule->interval === 0
            ? Carbon::now()
            : Carbon::now()->subHours($rule->interval);

        foreach ($models as $type => $config) {
            $this->approveRecords($type, $config, $rule, $threshold);
        }
    }

    private function approveRecords(string $type, array $config, AutomaticApprove $rule, Carbon $threshold): void
    {
        $modelClass    = $config['model'];
        $approvedField = $config['approved_field'];
        $extraWhere    = $config['extra_where'] ?? [];
        $table         = (new $modelClass())->getTable();

        try {
            $query = $modelClass::query()
                ->where('created_at', '<=', $threshold)
                ->where('is_active', true);

            if ($config['require_rejected_null'] ?? true) {
                if (Schema::hasColumn($table, 'rejected_at')) {
                    $query->whereNull('rejected_at');
                }
            }

            if (!empty($config['pending_null_column'])) {
                $pendingColumn = $config['pending_null_column'];
                if (Schema::hasColumn($table, $pendingColumn)) {
                    $query->where(function ($q) use ($pendingColumn) {
                        $q->whereNull($pendingColumn)->orWhere($pendingColumn, '');
                    });
                }
            } else {
                $query->where($approvedField, false);
            }

            foreach ($extraWhere as $column => $value) {
                if (Schema::hasColumn($table, $column)) {
                    $query->where($column, $value);
                }
            }

            if (! is_null($rule->id_template)) {
                $templateColumn = $config['template_column'] ?? 'template_stp';
                if (Schema::hasColumn($table, $templateColumn)) {
                    $query->where($templateColumn, $rule->id_template);
                }
            }

            $ids = $query->pluck('id')->toArray();

            if (empty($ids)) {
                Log::channel('analyst_approve')->info("[AutomaticApprove] Template#{$rule->nama_template} | {$type}: tidak ada record");
                return;
            }

            $update = $this->buildApproveUpdatePayload($config, $table, $approvedField);

            $modelClass::whereIn('id', $ids)->update($update);

            Log::channel('analyst_approve')->info(
                "[AutomaticApprove] Template#{$rule->nama_template} | {$type}: approved IDs [" . implode(',', $ids) . "]"
            );

        } catch (\Throwable $th) {
            Log::channel('analyst_approve')->error(
                "[AutomaticApprove] Rule#{$rule->id} | {$type} Error: {$th->getMessage()} " .
                "Line:{$th->getLine()} File:{$th->getFile()}"
            );
            // Jangan stop rule/jalur lain (mis. hasil_analisa_air tetap jalan jika legacy error).
        }
    }

    private function buildApproveUpdatePayload(array $config, string $table, string $approvedField): array
    {
        if (!empty($config['pending_null_column'])
            && Schema::hasColumn($table, $config['pending_null_column'])) {
            $now = Carbon::now()->format('Y-m-d H:i:s');
            $update = [
                'approved_atasan_at' => $now,
                'approved_atasan_by' => self::APPROVED_BY,
            ];
            if (Schema::hasColumn($table, 'is_approved')) {
                $update['is_approved'] = true;
            }
            if (Schema::hasColumn($table, 'updated_by')) {
                $update['updated_by'] = self::APPROVED_BY;
            }
            if (Schema::hasColumn($table, 'updated_at')) {
                $update['updated_at'] = $now;
            }

            return $update;
        }

        return [
            $approvedField => true,
            'approved_at'  => Carbon::now(),
            'approved_by'  => self::APPROVED_BY,
        ];
    }

    // ─────────────────────────────────────────────
    // DIRECT APPROVE: berdasarkan nama parameter
    // ─────────────────────────────────────────────

    private function processDirectLain(): void
    {
        $parameters = HelperAutomatic::getParameterDirect();

        foreach ($parameters as $idKategori => $paramList) {
            $this->approveDirectLain($idKategori, $paramList);
        }
    }

    private function approveDirectLain(int $idKategori, array $paramList): void
    {
        try {
            $ids = Colorimetri::query()
                ->where('is_active', true)
                ->where('is_approved', false)
                ->where('is_total', false)
                ->whereIn('parameter', $paramList)
                ->pluck('id')
                ->toArray();

            if (empty($ids)) {
                Log::channel('analyst_approve')->info("[AutomaticApprove][Direct] Kategori#{$idKategori}: tidak ada record");
                return;
            }

            Colorimetri::whereIn('id', $ids)->update([
                'is_approved' => true,
                'approved_at' => Carbon::now(),
                'approved_by' => self::APPROVED_BY,
            ]);

            Log::channel('analyst_approve')->info(
                "[AutomaticApprove][Direct] Kategori#{$idKategori}: approved IDs [" . implode(',', $ids) . "]"
            );

        } catch (\Throwable $th) {
            Log::channel('analyst_approve')->error(
                "[AutomaticApprove][Direct] Kategori#{$idKategori} Error: {$th->getMessage()} " .
                "Line:{$th->getLine()} File:{$th->getFile()}"
            );
        }
    }
}
