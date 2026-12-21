<?php

namespace App\Services\Distribution\Strategies;

use App\Models\Integrations\Distribution\Setting;

class ScheduleStrategy extends RotationStrategy
{
    public static string $strategy = Setting::STRATEGY_SCHEDULE;
}
