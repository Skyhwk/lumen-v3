<?php

namespace Tests\Unit;

use App\Services\CustomerIdGenerator;
use PHPUnit\Framework\TestCase;

class CustomerIdGeneratorTest extends TestCase
{
    public function test_new_codes_use_both_six_character_formats(): void
    {
        $formats = [];
        for ($i = 0; $i < 256; $i++) {
            $code = CustomerIdGenerator::randomCode('AAAA', $i % 50 + 1);
            self::assertMatchesRegularExpression('/^[A-Z0-9]{6}$/D', $code);
            $formats[preg_match_all('/[0-9]/', $code)] = true;
        }

        self::assertEqualsCanonicalizing([2, 3], array_keys($formats));
    }
}
