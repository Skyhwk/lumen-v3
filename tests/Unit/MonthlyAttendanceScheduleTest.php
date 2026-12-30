<?php

namespace Tests\Unit;

use App\Console\Kernel;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use PHPUnit\Framework\TestCase;

class MonthlyAttendanceScheduleTest extends TestCase
{
    /** @dataProvider payrollFlags */
    public function testPayrollFollowsSuccessfulAttendanceForTheSameGradeAndPeriod(bool $enabled): void
    {
        $app = require __DIR__ . '/../../bootstrap/app.php';
        $previous = $_SERVER['PAYROLL_HEADER_AUTO_GENERATE'] ?? null;
        $now = Carbon::getTestNow();
        try {
            $_SERVER['PAYROLL_HEADER_AUTO_GENERATE'] = $enabled ? 'true' : 'false';
            Carbon::setTestNow(Carbon::parse('2027-01-01 10:00', 'Asia/Jakarta'));
            $kernel = new class($app) extends Kernel {
                public $calls = [];

                public function call($command, array $parameters = [], $outputBuffer = null)
                {
                    $this->calls[] = [$command, $parameters];
                    return 0;
                }
            };
            $events = array_values(array_filter($app->make(Schedule::class)->events(), static function ($event) {
                return strpos((string) $event->command, 'absensi:generate-monthly') !== false;
            }));
            $this->assertCount(2, $events);
            $expected = [];
            foreach ([['STAFF', '0 10 1 * *'], ['SUPERVISOR', '59 23 15 * *']] as $index => [$grade, $cron]) {
                $event = $events[$index];
                $this->assertSame($cron, $event->expression);
                $this->assertSame('Asia/Jakarta', $event->timezone);
                $this->assertStringContainsString("--grade=$grade --bulan=2026-12", $event->command);
                $event->exitCode = 1;
                $event->callAfterCallbacks($app);
                $this->assertSame($expected, $kernel->calls);
                $event->exitCode = 0;
                $event->callAfterCallbacks($app);
                if ($enabled) {
                    $expected[] = ['payroll:generate-headers', ['--period' => '2026-12', '--grade' => $grade]];
                }
                $this->assertSame($expected, $kernel->calls);
            }
        } finally {
            Carbon::setTestNow($now);
            if ($previous === null) {
                unset($_SERVER['PAYROLL_HEADER_AUTO_GENERATE']);
            } else {
                $_SERVER['PAYROLL_HEADER_AUTO_GENERATE'] = $previous;
            }
        }
    }

    public static function payrollFlags(): array
    {
        return [[true], [false]];
    }
}
