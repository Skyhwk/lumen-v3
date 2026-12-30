<?php

namespace App\Services\Payroll;

use App\Services\Hr\AbsensiPeriodeService;
use Carbon\Carbon;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use RuntimeException;

class PayrollHeaderGeneratorService
{
    private const STAFF = ['Permanent', 'Special', 'Training', 'Contract'];
    private const MONTHS = ['', 'I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'];

    private Connection $db;

    public function __construct(Connection $db)
    {
        $this->db = $db;
    }

    public function generate(string $period, bool $dryRun = false, ?string $gradeFilter = null): array
    {
        if (!preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $period)) {
            throw new InvalidArgumentException('Periode payroll harus YYYY-MM.');
        }

        if ($gradeFilter !== null) {
            $gradeFilter = AbsensiPeriodeService::normalizeGrade($gradeFilter);
            if (!in_array($gradeFilter, ['STAFF', 'SUPERVISOR'], true)) {
                throw new InvalidArgumentException('Grade payroll harus STAFF atau SUPERVISOR.');
            }
        }

        $schema = $this->db->getSchemaBuilder();
        $migrated = $schema->hasColumns('payroll_header', ['jadwal_penggajian', 'is_exit']);
        if (!$dryRun && !$migrated) {
            throw new RuntimeException('Jalankan migration kelompok payroll_header terlebih dahulu.');
        }

        $warnings = [];
        if (!$migrated) {
            $warnings['Migration belum dijalankan, semua header existing dianggap manual'] = 1;
        }
        $groups = $this->candidateGroups($period, $warnings, $gradeFilter);
        $run = function () use ($period, $groups, $dryRun, $warnings, $migrated) {
            $headers = $this->db->table('payroll_header')->where('periode_payroll', $period)
                ->where('is_active', 1)->get($migrated
                    ? ['status_karyawan', 'jadwal_penggajian', 'is_exit']
                    : ['status_karyawan']);
            $existing = $manual = [];
            foreach ($headers as $header) {
                $status = $header->status_karyawan;
                $offset = $header->jadwal_penggajian ?? null;
                $exit = (int) ($header->is_exit ?? 0);
                if ($offset === null && !$exit && $status !== 'Supervisor') {
                    // Legacy Staff headers may include both regular and departed employees.
                    $manual[$status] = true;
                }
                $existing[$this->key($status, $offset, $exit)] = true;
            }

            $rows = $report = [];
            foreach ($groups as $key => $group) {
                $status = $group['status_karyawan'];
                $count = $group['count'];
                $label = $group['keterangan'];
                unset($group['count']);
                if (isset($manual[$status])) {
                    $action = 'SKIP MANUAL';
                    $reason = "Header $status tanpa jadwal untuk $period, cek potensi tumpang tindih";
                    $warnings[$reason] = ($warnings[$reason] ?? 0) + 1;
                } elseif (isset($existing[$key])) {
                    $action = 'SKIP';
                } else {
                    $action = $dryRun ? 'PREVIEW' : 'CREATE';
                    $rows[] = $group + ['periode_payroll' => $period, 'created_by' => 'SYSTEM'];
                }
                $report[] = compact('action', 'label', 'count');
            }
            if (!$dryRun && $rows) {
                $this->insertHeaders($rows);
            }

            return [
                'groups' => $report, 'warnings' => $warnings,
                'created' => count($rows), 'skipped' => count($groups) - count($rows),
            ];
        };

        return $dryRun ? $run() : $this->withDocumentLock($run);
    }

    private function candidateGroups(string $period, array &$warnings, ?string $gradeFilter): array
    {
        $staff = AbsensiPeriodeService::resolveRange($period, 'STAFF');
        $spv = AbsensiPeriodeService::resolveRange($period, 'SUPERVISOR');
        $employees = $this->db->table('master_karyawan')
            ->where(function ($query) use ($staff) {
                $query->where('is_active', 1)->orWhere('effective_date', '>=', $staff['start_ymd']);
            })
            ->get(['id', 'grade', 'status_karyawan', 'is_active', 'tgl_mulai_kerja', 'effective_date']);

        $salaries = $gradeFilter === 'SUPERVISOR' ? [] : $this->effectiveSalaries($period);

        $groups = [];
        foreach ($employees as $employee) {
            $grade = AbsensiPeriodeService::normalizeGrade($employee->grade);
            if ($gradeFilter !== null && $grade !== $gradeFilter) {
                continue;
            }
            $supervisor = $grade === 'SUPERVISOR';
            $range = $supervisor ? $spv : $staff;
            $left = !$employee->is_active ? $employee->effective_date : null;
            if ($employee->tgl_mulai_kerja > $range['end_ymd'] || ($left && $left < $range['start_ymd'])) {
                continue;
            }

            $exit = (int) ($left && $left <= $range['end_ymd']);
            $status = $supervisor ? 'Supervisor' : trim((string) $employee->status_karyawan);
            $offset = null;
            $reason = null;
            if (!$supervisor && ($grade !== 'STAFF' || !in_array($status, self::STAFF, true))) {
                $reason = 'Grade atau status di luar kelompok payroll';
            } elseif ($exit && $status === 'Contract') {
                $reason = 'Aturan Contract Exit belum ditetapkan';
            } elseif (!$supervisor && !$exit) {
                $value = $salaries[$employee->id]->jadwal_penggajian ?? null;
                if (!isset($salaries[$employee->id])) {
                    $reason = "$status tanpa Master Sallary efektif yang valid";
                } elseif (!preg_match('/^\d{1,2}$/D', (string) $value)) {
                    $reason = "$status tanpa jadwal H+ yang valid";
                } else {
                    $offset = (int) $value;
                }
            }
            if ($reason !== null) {
                $warnings[$reason] = ($warnings[$reason] ?? 0) + 1;
                continue;
            }

            $key = $this->key($status, $offset, $exit);
            if (!isset($groups[$key])) {
                $label = $supervisor ? 'SPV - ' . ($exit ? 'Exit' : 'Regular')
                    : "STAFF - $status " . ($exit ? 'Exit' : "H+$offset");
                $groups[$key] = [
                    'status_karyawan' => $status, 'jadwal_penggajian' => $offset,
                    'is_exit' => $exit, 'keterangan' => $label, 'count' => 0,
                ];
            }
            $groups[$key]['count']++;
        }
        ksort($groups);

        return $groups;
    }

    private function effectiveSalaries(string $period): array
    {
        // Follow only the active revision chain. An unrelated disabled row is not a fallback.
        $versions = $this->db->table('master_sallary')->whereNull('deleted_at')
            ->whereNotNull('id_karyawan')->orderBy('id')
            ->get(['id', 'previous_id', 'id_karyawan', 'is_active', 'bulan_efektif', 'jadwal_penggajian'])
            ->keyBy('id');
        $result = [];
        foreach ($versions as $salary) {
            if (!$salary->is_active) {
                continue;
            }
            $id = $salary->id_karyawan;
            while ($salary && $salary->id_karyawan == $id
                && preg_match('/^\d{4}-(0[1-9]|1[0-2])(-\d{2})?$/D', $salary->bulan_efektif ?? '')) {
                if (substr($salary->bulan_efektif, 0, 7) <= $period) {
                    $result[$id] = $salary;
                    break;
                }
                if (!$salary->previous_id || $salary->previous_id >= $salary->id) {
                    break;
                }
                $salary = $versions->get($salary->previous_id);
            }
        }

        return $result;
    }

    private function key(string $status, ?int $offset, int $exit): string
    {
        return $status . '|' . ($offset ?? '-') . '|' . $exit;
    }

    public function createManual(string $period, string $status, ?string $description, string $creator): void
    {
        $this->withDocumentLock(function () use ($period, $status, $description, $creator) {
            $this->insertHeaders([[
                'periode_payroll' => $period, 'status_karyawan' => $status,
                'keterangan' => $description, 'created_by' => $creator,
            ]]);
        });
    }

    private function insertHeaders(array $rows): void
    {
        $now = Carbon::now('Asia/Jakarta');
        $prefix = 'ISL/PRL/' . $now->format('y') . '-';
        $numbers = $this->db->table('payroll_header')->where('no_document', 'like', $prefix . '%')
            ->pluck('no_document')->map(static function ($document) {
                return (int) substr($document, strrpos($document, '/') + 1);
            });
        $sequence = (int) $numbers->max();
        foreach ($rows as $index => $row) {
            $rows[$index]['no_document'] = sprintf('%s%s/%03d', $prefix, self::MONTHS[$now->month], ++$sequence);
            $rows[$index]['created_at'] = $now->toDateTimeString();
        }
        $this->db->table('payroll_header')->insert($rows);
    }

    private function withDocumentLock(callable $callback)
    {
        // The annual document sequence is shared by all periods and the manual form.
        if ($this->db->getDriverName() !== 'mysql') {
            return $this->db->transaction($callback);
        }
        $name = 'payroll_header:' . sha1($this->db->getDatabaseName());
        $lock = $this->db->selectOne('SELECT GET_LOCK(?, 15) AS acquired', [$name], false);
        if ((int) $lock->acquired !== 1) {
            throw new RuntimeException('Pembuatan header payroll sedang berjalan. Coba lagi.');
        }
        try {
            return $this->db->transaction($callback);
        } finally {
            $this->db->selectOne('SELECT RELEASE_LOCK(?)', [$name], false);
        }
    }
}
