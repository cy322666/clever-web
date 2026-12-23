<?php

namespace App\Services\Distribution;

use App\Models\Integrations\Distribution\Scheduler;
use App\Models\Integrations\Distribution\Setting;
use App\Models\Integrations\Distribution\Transaction;

final class LegacyScheduleHint
{
    private array $schedules = [];

    // Old events have no snapshot of queue membership. Show a schedule hint, not a recorded failure.
    public function for(Transaction $record, ?array $template): ?string
    {
        if (!$record->created_at || $record->staff_amocrm_id || !$record->queue_uuid
            || (!$record->schedule && $record->type !== Setting::STRATEGY_SCHEDULE)
            || !$template || (int) $template['setting_id'] !== (int) $record->distribution_setting_id
            || !is_array($template['staffs']) || !$template['staffs']) {
            return null;
        }

        $ids = array_unique(array_map('intval', $template['staffs']));
        $rows = $this->schedules[$record->user_id][$record->queue_uuid] ??= Scheduler::query()
            ->join('amocrm_staffs as staff', 'staff.id', '=', 'distribution_schedulers.staff_id')
            ->where('distribution_schedulers.user_id', $record->user_id)
            ->where('staff.user_id', $record->user_id)
            ->where('distribution_schedulers.queue_uuid', $record->queue_uuid)
            ->whereIn('staff.staff_id', $ids)
            ->get(['staff.staff_id as manager', 'distribution_schedulers.settings', 'distribution_schedulers.updated_at']);

        if ($rows->count() !== count($ids) || $rows->unique('manager')->count() !== count($ids)) {
            return null;
        }

        foreach ($rows as $row) {
            $schedule = app(ScheduleSettingsService::class)->decodeSettings($row->settings);
            if (!$row->updated_at || $row->updated_at->gt($record->created_at) || !$schedule
                || !in_array($schedule['mode'] ?? 'weekly', ['weekly', 'cycle', 'always'], true)
                || !is_array($schedule['cycle'] ?? []) || !is_array($schedule['weekly_rules'] ?? [])
                || ScheduleEvaluator::isWorkingNow($row->settings, $record->created_at, config('app.timezone'))) {
                return null;
            }
        }

        return 'По текущему графику смены не было';
    }
}
