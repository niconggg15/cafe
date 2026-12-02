<?php

namespace Tests\Unit;

use App\Support\QuantityFormatter;
use PHPUnit\Framework\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     *
     * @return void
     */
    public function test_that_true_is_true()
    {
        $this->assertTrue(true);
    }

    public function test_quantity_formatter_removes_unneeded_decimal_zeroes(): void
    {
        $this->assertSame('5.000', QuantityFormatter::format(5000));
        $this->assertSame('198', QuantityFormatter::format(198));
        $this->assertSame('0', QuantityFormatter::format(0));
        $this->assertSame('1', QuantityFormatter::format(0.5));
        $this->assertSame('60', QuantityFormatter::toInput(60));
        $this->assertSame('0', QuantityFormatter::toInput(0));
        $this->assertSame('1', QuantityFormatter::toInput(0.5));
    }
}
