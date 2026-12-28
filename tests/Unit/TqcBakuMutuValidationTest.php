<?php

namespace Tests\Unit;

use App\Services\TqcBakuMutuValidationService;
use PHPUnit\Framework\TestCase;

class TqcBakuMutuValidationTest extends TestCase
{
    /** @dataProvider comparisons */
    public function testComparisonRespectsStrictBoundaries($hasil, $bakuMutu, $melebihi): void
    {
        $this->assertSame($melebihi, (new TqcBakuMutuValidationService())->compareValues($hasil, $bakuMutu));
    }

    public static function comparisons(): array
    {
        return [
            ['>5', '5', true],
            ['>5', '<=5', true],
            ['&gt; 0,5', '≤0,5', true],
            ['<5', '>=5', true],
            ['>9', '6-9', true],
            ['<6', '6-9', true],
            ['5', '5', false],
            ['5', '<5', true],
            ['5', '>5', true],
            ['5', '>=5', false],
            ['<5', '5', false],
            ['<0.1', '0.5', false],
            ['6', '6-9', false],
            ['9', '6-9', false],
            ['9.1', '6-9', true],
            ['-', '5', null],
        ];
    }
}
