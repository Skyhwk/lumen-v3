<?php

use App\Services\TqcBakuMutuValidationService;

class TqcDirectBakuMutuCompareTest extends TestCase
{
    private TqcBakuMutuValidationService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = new TqcBakuMutuValidationService();
    }

    public function testMaxLimitFailsWhenHasilExceeds()
    {
        $this->assertTrue($this->svc->compareWithDefaultJenis('86', '85', 'max'));
        $this->assertFalse($this->svc->compareWithDefaultJenis('85', '85', 'max'));
        $this->assertFalse($this->svc->compareWithDefaultJenis('0', '85', 'max'));
    }

    public function testMinLimitFailsWhenHasilBelow()
    {
        $this->assertTrue($this->svc->compareWithDefaultJenis('150', '200', 'min'));
        $this->assertFalse($this->svc->compareWithDefaultJenis('200', '200', 'min'));
        $this->assertFalse($this->svc->compareWithDefaultJenis('250', '200', 'min'));
    }

    public function testRangeAndOperators()
    {
        $this->assertTrue($this->svc->compareWithDefaultJenis('5', '6-9', 'max'));
        $this->assertFalse($this->svc->compareWithDefaultJenis('7', '6-9', 'max'));
        $this->assertTrue($this->svc->compareWithDefaultJenis('12', '<=10', 'max'));
        $this->assertFalse($this->svc->compareWithDefaultJenis('9', '>=8', 'min'));
    }

    public function testUncomparableDoesNotCountAsPass()
    {
        $this->assertNull($this->svc->compareWithDefaultJenis('abc', '85', 'max'));
        $this->assertNull($this->svc->compareWithDefaultJenis('10', '-', 'max'));
    }

    public function testDetectJenis()
    {
        $this->assertSame('min', $this->svc->detectJenisPersyaratan('200', 'min'));
        $this->assertSame('max', $this->svc->detectJenisPersyaratan('85', 'max'));
        $this->assertSame('range', $this->svc->detectJenisPersyaratan('6-9', 'max'));
        $this->assertSame('min', $this->svc->detectJenisPersyaratan('>= 18', 'max'));
    }

    public function testDirectNumberNormalizationAndPlaceholderBaku()
    {
        $this->assertSame('1455.22', \App\Services\TqcDirectNabResolver::normalizeComparableNumber('1,455.22'));
        $this->assertSame('0', \App\Services\TqcDirectNabResolver::normalizeComparableNumber('0'));
        $this->assertTrue(\App\Services\TqcDirectNabResolver::isPlaceholderBaku('0'));
        $this->assertTrue(\App\Services\TqcDirectNabResolver::isPlaceholderBaku('-'));
        $this->assertFalse(\App\Services\TqcDirectNabResolver::isPlaceholderBaku('0.0001'));
        $this->assertFalse(\App\Services\TqcDirectNabResolver::isPlaceholderBaku('85'));
    }
}
