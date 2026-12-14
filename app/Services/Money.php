<?php

namespace App\Services;

final class Money
{
    public static function cents(mixed $amount): int
    {
        return is_numeric($amount) ? (int) round((float) $amount * 100, 0, PHP_ROUND_HALF_UP) : 0;
    }

    public static function amount(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
