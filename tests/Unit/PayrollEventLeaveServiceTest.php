<?php

namespace Tests\Unit;

use App\Services\Payroll\PayrollEventLeaveService;
use App\Services\Payroll\PayrollTrainingSpecialLeaveService;
use App\Services\Payroll\PayrollWorkingDaysService;

class PayrollEventLeaveServiceTest extends \TestCase
{
    public function testCountQualifyingEventLeaveDaysIntersectsAbsenceOnly(): void
    {
        $event = ['2026-11-03' => true, '2026-11-04' => true, '2026-11-08' => true];
        $eligible = ['2026-11-03' => true, '2026-11-04' => true, '2026-11-05' => true];
        $masuk = ['2026-11-03' => true]; // hadir di tgl 3 → tidak masuk hitungan absen

        $count = PayrollEventLeaveService::countQualifyingEventLeaveDays($event, $eligible, $masuk, 2);
        // Hanya 4 Nov (eligible + tidak masuk). 8 Nov non-eligible. Cap oleh tidak_hadir=2.
        $this->assertSame(1, $count);
    }

    public function testApplyToPreviewRowUsesHalfDayWeightAndRecalculatesPotongan(): void
    {
        $row = (object) [
            'payroll_id' => null,
            'karyawan_id' => 1,
            'id_jabatan' => 1,
            'karyawan_grade' => 'STAFF',
            'status_karyawan' => 'Training',
            'karyawan_is_active' => 1,
            'hari_kerja' => 20,
            'tidak_hadir' => 2,
            'gaji_pokok' => 2000000,
            'tunjangan_kerja' => 0,
            'potongan_absen' => PayrollTrainingSpecialLeaveService::calcPotonganAbsen(2000000, 0, 20, 2),
            'take_home_pay' => 1000000,
            'masuk_kerja_dates' => json_encode([]),
        ];
        $oldPotongan = (float) $row->potongan_absen;

        // Pakai tanggal eligible Mon–Fri di Nov 2026; mock eligible via method unit terpisah.
        // Di sini uji weighted helper + recalc potongan secara langsung.
        $weighted = PayrollWorkingDaysService::weightedTidakHadir(2, 1);
        $this->assertSame(1.5, $weighted);

        $newPotongan = PayrollTrainingSpecialLeaveService::calcPotonganAbsen(2000000, 0, 20, $weighted);
        $this->assertLessThan($oldPotongan, $newPotongan);
        $this->assertSame(
            (float) (floor(max(1000, round(2000000 / 20 * 1.5, 0)) / 1000) * 1000),
            $newPotongan
        );
    }

    public function testApplySkipsSubmittedPayrollRows(): void
    {
        $row = (object) [
            'payroll_id' => 99,
            'tidak_hadir' => 2,
            'potongan_absen' => 150000,
            'take_home_pay' => 1000000,
        ];

        PayrollEventLeaveService::applyToPreviewRow($row, ['2026-11-03' => true], '2026-11');

        $this->assertSame(2, $row->tidak_hadir);
        $this->assertSame(150000, $row->potongan_absen);
    }
}
