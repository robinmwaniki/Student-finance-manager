<?php

namespace Tests\Feature;

use App\Services\DecimalMathService;
use InvalidArgumentException;
use Tests\TestCase;

class DecimalMathServiceTest extends TestCase
{
    public function test_multiplication_uses_decimal_strings_and_half_up_rounding(): void
    {
        $math = app(DecimalMathService::class);

        $this->assertSame('1300.00', $math->multiply('10.00', '130.0000000000', 2));
        $this->assertSame('0.01', $math->multiply('0.01', '0.50', 2));
        $this->assertSame('0.00', $math->multiply('0.01', '0.49', 2));
        $this->assertSame('0.01', $math->multiply('0.05', '0.1', 2));
    }

    public function test_large_monetary_values_do_not_overflow_native_integer_arithmetic(): void
    {
        $math = app(DecimalMathService::class);

        $this->assertSame('129999999999998.70', $math->multiply('999999999999.99', '130.0000000000', 2));
        $this->assertSame(1, $math->compare('129999999999998.70', '999999999999.99'));
        $this->assertSame(-1, $math->compare('0.99', '1.00'));
        $this->assertSame(0, $math->compare('100.0', '100.00'));
        $this->assertSame(0, $math->compare('0.00', '0'));
    }

    public function test_fixed_precision_and_thousands_formatting_preserve_decimal_digits(): void
    {
        $math = app(DecimalMathService::class);

        $this->assertSame('0.9200000000', $math->toFixed('0.92', 10));
        $this->assertSame('1,234,567.80', $math->formatThousands('1234567.8', 2));
        $this->assertSame('999,999,999,999.99', $math->formatThousands('999999999999.99', 2));
    }

    public function test_exponent_and_signed_notation_are_rejected_instead_of_coerced_to_float(): void
    {
        $math = app(DecimalMathService::class);

        $this->expectException(InvalidArgumentException::class);
        $math->multiply('1e3', '2.00', 2);
    }
}
