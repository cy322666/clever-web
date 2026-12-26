<?php

namespace App\Services\Distribution;

final class PercentageShares
{
    /** @return array<int, int>|null Shares in hundredths of a percent, in queue order. */
    public static function weights(array $staffs, mixed $percentages): ?array
    {
        if (!is_array($percentages) || !$staffs) {
            return null;
        }

        $weights = [];
        foreach ($staffs as $id) {
            if (!is_numeric($id) || (int) $id <= 0 || isset($weights[(int) $id])) {
                return null;
            }

            $value = $percentages[$id] ?? null;
            if (!is_scalar($value) || is_bool($value)
                || !preg_match('/^\d{1,3}(?:[.,]\d{1,2})?$/D', (string) $value)) {
                return null;
            }
            $weights[(int) $id] = (int) round((float) str_replace(',', '.', (string) $value) * 100);
        }

        return array_sum($weights) === 10000 ? $weights : null;
    }
}
