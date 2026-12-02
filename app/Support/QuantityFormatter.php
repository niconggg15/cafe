<?php

namespace App\Support;

class QuantityFormatter
{
    public static function format(float $value): string
    {
        return number_format(round($value), 0, ',', '.');
    }

    public static function toInput(float $value): string
    {
        return (string) round($value);
    }
}
