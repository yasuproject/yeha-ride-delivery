<?php

namespace Tests\Unit;

use App\Services\FareCalculator;
use PHPUnit\Framework\TestCase;

class FareCalculatorTest extends TestCase
{
    public function test_fare_and_company_split_use_required_defaults(): void
    {
        $fare = FareCalculator::breakdown(10, 20, []);

        $this->assertSame(130.0, $fare['baseFare']);
        $this->assertSame(40.0, $fare['perKm']);
        $this->assertSame(3.0, $fare['perMinute']);
        $this->assertSame(590.0, $fare['fareAmount']);
        $this->assertSame(88.5, $fare['commissionAmount']);
        $this->assertSame(501.5, $fare['driverEarnings']);
    }
}
