<?php

namespace App\Services\Distribution\Strategies;

use App\Models\Integrations\Distribution\Setting;

class RandomStrategy extends BaseStrategy
{
    public static string $strategy = Setting::STRATEGY_RANDOM;
    public ?string $type;

    public function getStaffId(): ?int
    {
        $staffs = $this->activeStaff;

        if (count($staffs) === 0) {
            return null;
        }

        return (int)$staffs[array_rand($staffs)];
    }
}

