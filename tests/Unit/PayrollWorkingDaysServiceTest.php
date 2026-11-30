<?php

namespace Tests\Unit;

use App\Services\Payroll\PayrollWorkingDaysService;

class PayrollWorkingDaysServiceTest extends \TestCase
{
    public function testSaturdayShiftOffExcludedFromEligibleWorkDaysForSaturdayJabatan(): void
    {
        $this->assertShiftOffRemovesRequiredDay('2026-01-03');
    }

    public function testWeekdayShiftOffExcludedFromEligibleWorkDaysForSaturdayJabatan(): void
    {
        $this->assertShiftOffRemovesRequiredDay('2026-01-05');
    }

    private function assertShiftOffRemovesRequiredDay(string $ymd): void
    {
        $periode = substr($ymd, 0, 7);
        $jabatanMonSat = 94;

        $base = PayrollWorkingDaysService::eligibleWorkDateIndex($periode, $jabatanMonSat);
        if (!isset($base[$ymd])) {
            $this->markTestSkipped("Tanggal {$ymd} tidak ada di index hari kerja (kalender/ENV berbeda).");
        }

        $adjusted = PayrollWorkingDaysService::eligibleWorkDateIndexForKaryawan(
            999999001,
            $periode,
            $jabatanMonSat,
            [['tanggal' => $ymd, 'shift' => 'off']]
        );

        $this->assertArrayNotHasKey($ymd, $adjusted);
        $this->assertSame(count($base) - 1, count($adjusted));
    }

    public function testSubmittedPayrollUsesStoredHariKerjaAndTidakHadir(): void
    {
        $hari = PayrollWorkingDaysService::sqlPreviewOrStoredHariKerja('2026-11');
        $tidak = PayrollWorkingDaysService::sqlPreviewOrStoredTidakHadir('2026-11');

        $this->assertStringContainsString('CASE WHEN payroll.id IS NULL THEN', $hari);
        $this->assertStringContainsString('ELSE IFNULL(payroll.hari_kerja, 0) END', $hari);
        $this->assertStringContainsString('CASE WHEN payroll.id IS NULL THEN', $tidak);
        $this->assertStringContainsString('ELSE IFNULL(payroll.tidak_hadir, 0) END', $tidak);
    }

    public function testWeightedTidakHadirAppliesHalfDayPerEventLeave(): void
    {
        // Bobot potongan saja (bukan kolom tidak_hadir).
        $this->assertSame(0.5, PayrollWorkingDaysService::weightedTidakHadir(1, 1));
        $this->assertSame(1.0, PayrollWorkingDaysService::weightedTidakHadir(2, 2));
        $this->assertSame(1.5, PayrollWorkingDaysService::weightedTidakHadir(2, 1));
        $this->assertSame(2.0, PayrollWorkingDaysService::weightedTidakHadir(2, 0));
        $this->assertSame(0.0, PayrollWorkingDaysService::weightedTidakHadir(0, 1));
    }

    public function testTidakHadirKolomExcludesEventLeaveDays(): void
    {
        $this->assertSame(0.0, PayrollWorkingDaysService::tidakHadirSelainIzinKegiatan(4, 4));
        $this->assertSame(1.0, PayrollWorkingDaysService::tidakHadirSelainIzinKegiatan(2, 1));
        $this->assertSame(2.0, PayrollWorkingDaysService::tidakHadirSelainIzinKegiatan(2, 0));
    }

    public function testDecodeMasukKerjaDateIndex(): void
    {
        $index = PayrollWorkingDaysService::decodeMasukKerjaDateIndex('["2026-11-03","2026-11-04"]');
        $this->assertArrayHasKey('2026-11-03', $index);
        $this->assertArrayHasKey('2026-11-04', $index);
        $this->assertCount(2, $index);
    }
}
