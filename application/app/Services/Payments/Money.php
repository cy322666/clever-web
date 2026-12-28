<?php

namespace App\Services\Payments;

use InvalidArgumentException;

final class Money
{
    public static function minor(mixed $value): int
    {
        if (! is_scalar($value) || is_bool($value) || ! preg_match('/^(\d{1,12})(?:\.(\d{1,2})0*)?$/D', (string) $value, $m)) {
            throw new InvalidArgumentException('Некорректная сумма.');
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    }

    public static function format(int $minor): string
    {
        return intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }
}
