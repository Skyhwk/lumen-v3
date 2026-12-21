<?php

namespace Tests\Unit;

use App\Services\CustomerIdProfanityGuard;
use PHPUnit\Framework\TestCase;

class CustomerIdProfanityGuardTest extends TestCase
{
    public function test_safe_context_survives_inserted_digits_without_allowing_unrelated_matches(): void
    {
        foreach (['PASS12', 'P1ASS2', 'P0ASS1', 'PA1S2S'] as $code) {
            self::assertFalse(CustomerIdProfanityGuard::isUnsafe($code), $code);
        }
        foreach (['X1ASS2', 'A5SX1Q', 'FU1C2K', 'K0NT0L'] as $code) {
            self::assertTrue(CustomerIdProfanityGuard::isUnsafe($code), $code);
        }
    }

    public function test_severe_short_words_stay_blocked_when_digits_split_letters(): void
    {
        foreach (['AJGX12', 'A1JGX2', 'A2S3UX', 'S2EXQ9'] as $code) {
            self::assertTrue(CustomerIdProfanityGuard::isUnsafe($code), $code);
        }
    }
}
