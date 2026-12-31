<?php

namespace Tests\Unit;

use App\Services\Greatday\LeaveBalanceService;
use Illuminate\Database\QueryException;
use PDOException;
use PHPUnit\Framework\TestCase;

class LeaveBalancePeriodDuplicateTest extends TestCase
{
    /** @dataProvider errors */
    public function testOnlyPeriodUniqueKeyIsHandled(int $code, string $key, bool $expected): void
    {
        $previous = new PDOException("Duplicate entry for key '{$key}'");
        $previous->errorInfo = ['23000', $code, $previous->getMessage()];
        $exception = new QueryException('insert into hr_leave_balance_period', [], $previous);

        $this->assertSame($expected, LeaveBalanceService::isDuplicatePeriodException($exception));
    }

    public function errors(): array
    {
        return [
            [1062, 'hr_leave_balance_karyawan_period', true],
            [1062, 'another_unique_key', false],
            [1048, 'hr_leave_balance_karyawan_period', false],
        ];
    }
}
