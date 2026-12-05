<?php

namespace Tests\Feature;

use App\Services\DecimalArithmetic;
use PHPUnit\Framework\TestCase;

class DecimalArithmeticTest extends TestCase
{
    public function test_decimal_multiplication_rounds_half_up_without_binary_floats(): void
    {
        $this->assertSame('13012.35', DecimalArithmetic::multiplyToScale('100.00', '130.123456', 2));
        $this->assertSame('1.01', DecimalArithmetic::multiplyToScale('0.50', '2.01', 2));
        $this->assertSame('0.01', DecimalArithmetic::multiplyToScale('0.01', '0.50', 2));
        $this->assertSame('999999999999.99', DecimalArithmetic::multiplyToScale('999999999999.99', '1', 2));\n        $this->assertSame('130.1234567891', DecimalArithmetic::multiplyToScale('1', '130.12345678905', 10));
    }

    public function test_decimal_comparison_handles_large_values_and_fractional_boundaries(): void
    {
        $this->assertSame(1, DecimalArithmetic::compare('1000000000000.00', '999999999999.99'));
        $this->assertSame(-1, DecimalArithmetic::compare('0.009', '0.01'));
        $this->assertSame(0, DecimalArithmetic::compare('10.1', '10.10'));
    }
}
