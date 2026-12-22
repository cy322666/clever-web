<?php

namespace App\Services\Distribution;

use App\Models\amoCRM\Staff;
use App\Models\Integrations\Distribution\Scheduler;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Validation\ValidationException;

class ScheduleSettingsService
{
    public function prepareFormData(?string $settingsJson): array
    {
        $decoded = $this->decodeSettings($settingsJson);

        $allowedModes = ['always', 'weekly', 'cycle'];
        $mode = $decoded['mode'] ?? 'weekly';
        if (!in_array($mode, $allowedModes, true)) {
            $mode = 'weekly';
        }

        $quick = $this->resolveQuickState($decoded);

        return [
            'quick_preset' => $quick['preset'],
            'quick_from' => $quick['from'],
            'quick_to' => $quick['to'],
            'quick_anchor_date' => $quick['anchor_date'],
            'timezone' => $decoded['timezone'] ?? (config('app.timezone') ?: 'Europe/Moscow'),
            'advanced_mode' => $quick['advanced_mode'],
            'mode' => $mode,
            'weekly_rules' => array_values($decoded['weekly_rules'] ?? []),
            'cycle_anchor_date' => $decoded['cycle']['anchor_date'] ?? null,
            'cycle_from' => $decoded['cycle']['from'] ?? null,
            'cycle_to' => $decoded['cycle']['to'] ?? null,
            'cycle_work_days' => $decoded['cycle']['work_days'] ?? null,
            'cycle_rest_days' => $decoded['cycle']['rest_days'] ?? null,
            'exceptions' => $this->normalizeExceptions($decoded['exceptions'] ?? []),
        ];
    }

    public function buildPayload(array $data): array
    {
        if (!(bool)($data['advanced_mode'] ?? false)) {
            return $this->buildQuickPayload($data);
        }

        $mode = in_array(($data['mode'] ?? ''), ['always', 'weekly', 'cycle'], true)
            ? $data['mode']
            : 'weekly';

        $payload = [
            'mode' => $mode,
            'timezone' => (string)($data['timezone'] ?? (config('app.timezone') ?: 'Europe/Moscow')),
            'exceptions' => $this->normalizeDateTimeRanges($data['exceptions'] ?? []),
        ];

        if ($mode === 'always') {
            return $payload;
        }

        if ($mode === 'weekly') {
            $payload['weekly_rules'] = array_values(array_filter(array_map(function (array $rule): ?array {
                $day = isset($rule['day']) ? (int)$rule['day'] : 0;
                $from = $rule['from'] ?? null;
                $to = $rule['to'] ?? null;

                if ($day < 1 || $day > 7 || !$from || !$to) {
                    return null;
                }

                return [
                    'day' => $day,
                    'from' => Carbon::parse($from)->format('H:i:s'),
                    'to' => Carbon::parse($to)->format('H:i:s'),
                ];
            }, $data['weekly_rules'] ?? [])));

            return $payload;
        }

        $anchorDate = $data['cycle_anchor_date'] ?? null;
        $from = $data['cycle_from'] ?? null;
        $to = $data['cycle_to'] ?? null;

        $payload['cycle'] = [
            'anchor_date' => $anchorDate ? Carbon::parse($anchorDate)->format('Y-m-d') : null,
            'from' => $from ? Carbon::parse($from)->format('H:i:s') : null,
            'to' => $to ? Carbon::parse($to)->format('H:i:s') : null,
            'work_days' => max(1, (int)($data['cycle_work_days'] ?? 2)),
            'rest_days' => max(1, (int)($data['cycle_rest_days'] ?? 2)),
        ];

        return $payload;
    }

    public function saveForStaff(
        Staff $staff,
        array $payload,
        ?string $queueUuid = null,
        ?int $template = null
    ): Scheduler
    {
        $this->validatePayload($payload);

        return Scheduler::query()->updateOrCreate($this->schedulerLookup($staff, $queueUuid, $template), [
            'settings' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'user_id' => $staff->user_id,
            'queue_uuid' => $queueUuid,
            'template' => $template,
        ]);
    }

    public function saveRecurringForStaff(Staff $staff, array $payload, ?string $queueUuid, ?int $template): void
    {
        $payload['exceptions'] = [];
        $this->validatePayload($payload);

        $scheduler = Scheduler::query()->firstOrNew($this->schedulerLookup($staff, $queueUuid, $template));
        $settings = $this->decodeSettings($scheduler->settings);
        $payload['exceptions'] = $settings['exceptions'] ?? [];

        $scheduler->fill([
            'settings' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'user_id' => $staff->user_id,
            'queue_uuid' => $queueUuid,
            'template' => $template,
        ])->save();
    }

    public function addException(
        Staff $staff,
        array $exception,
        ?string $queueUuid = null,
        ?int $template = null
    ): Scheduler
    {
        $scheduler = Scheduler::query()->firstOrNew($this->schedulerLookup($staff, $queueUuid, $template));

        $settings = $this->decodeSettings($scheduler->settings);
        $settings['timezone'] ??= config('app.timezone') ?: 'Europe/Moscow';
        $settings['mode'] ??= 'weekly';
        $settings['exceptions'] = $this->normalizeExceptions($settings['exceptions'] ?? []);

        $normalized = [
            'type' => in_array($exception['type'] ?? null, ['work', 'free'], true) ? $exception['type'] : 'work',
            'from' => Carbon::parse($exception['from'])->format('Y-m-d H:i:s'),
            'to' => Carbon::parse($exception['to'])->format('Y-m-d H:i:s'),
        ];

        $errors = [];
        $this->validateDateTimeRanges([$normalized], 'exception', $errors, 'Исключение');
        if (!empty($errors)) {
            throw ValidationException::withMessages($errors);
        }

        $settings['exceptions'] = $this->reconcileExceptionRanges($settings['exceptions'], $normalized);
        usort(
            $settings['exceptions'],
            fn(array $left, array $right): int => strcmp($left['from'], $right['from'])
        );

        $scheduler->fill([
            'settings' => json_encode($settings, JSON_UNESCAPED_UNICODE),
            'user_id' => $staff->user_id,
            'queue_uuid' => $queueUuid,
            'template' => $template,
        ])->save();

        return $scheduler;
    }

    /** @param list<array{from: string, to: string}>|null $periods Null restores the recurring schedule. */
    public function replaceDayHours(
        Staff $staff,
        string $date,
        ?array $periods,
        ?string $queueUuid = null,
        ?int $template = null,
    ): void {
        $scheduler = Scheduler::query()->firstOrNew($this->schedulerLookup($staff, $queueUuid, $template));
        if ($periods === null && !$scheduler->exists) {
            return;
        }

        $settings = $this->decodeSettings($scheduler->settings);
        $timezone = $this->timezone($settings['timezone'] ?? null);
        $day = CarbonImmutable::parse($date, $timezone)->startOfDay();
        if ($day->toDateString() !== $date) {
            throw ValidationException::withMessages(['periods' => 'Этого дня нет в выбранном часовом поясе.']);
        }
        $nextDay = $day->addDay()->startOfDay();
        $exceptions = [];

        foreach ($this->normalizeExceptions($settings['exceptions'] ?? []) as $exception) {
            $from = CarbonImmutable::parse($exception['from'], $timezone);
            $to = CarbonImmutable::parse($exception['to'], $timezone);

            if ($to->lt($day) || $from->gte($nextDay)) {
                $exceptions[] = $exception;
                continue;
            }

            if ($from->lte($day->subSecond())) {
                $exceptions[] = [...$exception, 'to' => $day->subSecond()->toDateTimeString()];
            }

            if ($to->gte($nextDay)) {
                $exceptions[] = [...$exception, 'from' => $nextDay->toDateTimeString()];
            }
        }

        if ($periods !== null) {
            $lastSecond = $nextDay->subSecond();
            $working = [];

            foreach ($periods as $period) {
                $from = $day->setTimeFromTimeString($period['from']);
                $to = $period['to'] === '00:00' ? $lastSecond : $day->setTimeFromTimeString($period['to'])->subSecond();

                if ($from->format('H:i') !== $period['from']
                    || ($period['to'] !== '00:00' && $to->addSecond()->format('H:i') !== $period['to'])
                    || $from->gte($to)) {
                    throw ValidationException::withMessages(['periods' => 'Конец периода должен быть позже начала. Для ночной смены задайте часы в двух днях.']);
                }

                $working[] = ['from' => $from, 'to' => $to];
            }

            usort($working, fn (array $a, array $b): int => $a['from'] <=> $b['from']);

            $cursor = $day;
            foreach ($working as $index => $period) {
                if ($index > 0 && $period['from']->lte($working[$index - 1]['to'])) {
                    throw ValidationException::withMessages(['periods' => 'Периоды работы не должны пересекаться.']);
                }

                // The evaluator includes both ends of an exception; leave work and rest disjoint.
                if ($cursor->lt($period['from'])) {
                    $exceptions[] = $this->dayException('free', $cursor, $period['from']->subSecond());
                }

                $exceptions[] = $this->dayException('work', $period['from'], $period['to']);
                $cursor = $period['to']->addSecond();
            }

            if ($cursor->lte($lastSecond)) {
                $exceptions[] = $this->dayException('free', $cursor, $lastSecond);
            }
        }

        usort($exceptions, fn (array $a, array $b): int => strcmp($a['from'], $b['from']));

        $settings['timezone'] ??= $timezone;
        $settings['mode'] ??= 'weekly';
        $settings['exceptions'] = $exceptions;

        $scheduler->fill([
            'settings' => json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'user_id' => $staff->user_id,
            'queue_uuid' => $queueUuid,
            'template' => $template,
        ])->save();
    }

    private function dayException(string $type, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return ['type' => $type, 'from' => $from->toDateTimeString(), 'to' => $to->toDateTimeString()];
    }

    public function removeException(
        Staff $staff,
        string $type,
        string $from,
        string $to,
        ?string $queueUuid = null,
        ?int $template = null
    ): bool {
        $scheduler = $this->findScheduler($staff, $queueUuid, $template);

        if (!$scheduler) {
            return false;
        }

        $settings = $this->decodeSettings($scheduler->settings);
        $exceptions = $this->normalizeExceptions($settings['exceptions'] ?? []);
        $target = [
            'type' => in_array($type, ['work', 'free'], true) ? $type : 'work',
            'from' => Carbon::parse($from)->format('Y-m-d H:i:s'),
            'to' => Carbon::parse($to)->format('Y-m-d H:i:s'),
        ];
        $removed = false;

        $settings['exceptions'] = array_values(
            array_filter(
                $exceptions,
                static function (array $exception) use (&$removed, $target): bool {
                    if ($removed) {
                        return true;
                    }

                    $matches = $exception['type'] === $target['type']
                        && Carbon::parse($exception['from'])->format('Y-m-d H:i:s') === $target['from']
                        && Carbon::parse($exception['to'])->format('Y-m-d H:i:s') === $target['to'];

                    if ($matches) {
                        $removed = true;

                        return false;
                    }

                    return true;
                }
            )
        );

        if (!$removed) {
            return false;
        }

        $scheduler->fill([
            'settings' => json_encode($settings, JSON_UNESCAPED_UNICODE),
            'user_id' => $staff->user_id,
        ])->save();

        return true;
    }

    public function replaceException(
        Staff $staff,
        string $type,
        string $oldFrom,
        string $oldTo,
        string $newFrom,
        string $newTo,
        ?string $queueUuid = null,
        ?int $template = null
    ): bool {
        $scheduler = $this->findScheduler($staff, $queueUuid, $template);

        if (!$scheduler) {
            return false;
        }

        $settings = $this->decodeSettings($scheduler->settings);
        $exceptions = $this->normalizeExceptions($settings['exceptions'] ?? []);
        $target = [
            'type' => in_array($type, ['work', 'free'], true) ? $type : 'work',
            'from' => Carbon::parse($oldFrom)->format('Y-m-d H:i:s'),
            'to' => Carbon::parse($oldTo)->format('Y-m-d H:i:s'),
        ];
        $replacement = [
            'type' => $target['type'],
            'from' => Carbon::parse($newFrom)->format('Y-m-d H:i:s'),
            'to' => Carbon::parse($newTo)->format('Y-m-d H:i:s'),
        ];
        $removed = false;
        $remaining = [];

        foreach ($exceptions as $exception) {
            $matches = !$removed
                && $exception['type'] === $target['type']
                && Carbon::parse($exception['from'])->format('Y-m-d H:i:s') === $target['from']
                && Carbon::parse($exception['to'])->format('Y-m-d H:i:s') === $target['to'];

            if ($matches) {
                $removed = true;
                continue;
            }

            $remaining[] = $exception;
        }

        if (!$removed) {
            return false;
        }

        $errors = [];
        $this->validateDateTimeRanges([$replacement], 'exception', $errors, 'Исключение');
        if (!empty($errors)) {
            throw ValidationException::withMessages($errors);
        }

        $settings['exceptions'] = $this->reconcileExceptionRanges($remaining, $replacement);
        usort(
            $settings['exceptions'],
            fn(array $left, array $right): int => strcmp($left['from'], $right['from'])
        );

        $scheduler->fill([
            'settings' => json_encode($settings, JSON_UNESCAPED_UNICODE),
            'user_id' => $staff->user_id,
        ])->save();

        return true;
    }

    public function settingsForStaff(Staff $staff, ?string $queueUuid = null, ?int $template = null): ?string
    {
        return $this->findScheduler($staff, $queueUuid, $template)?->settings;
    }

    private function findScheduler(Staff $staff, ?string $queueUuid = null, ?int $template = null): ?Scheduler
    {
        return Scheduler::query()
            ->where($this->schedulerLookup($staff, $queueUuid, $template))
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function schedulerLookup(Staff $staff, ?string $queueUuid = null, ?int $template = null): array
    {
        if ($queueUuid !== null) {
            return [
                'staff_id' => $staff->id,
                'queue_uuid' => $queueUuid,
            ];
        }

        return [
            'staff_id' => $staff->id,
            'queue_uuid' => null,
            'template' => $template,
        ];
    }

    public function decodeSettings(?string $settingsJson): array
    {
        $decoded = json_decode($settingsJson ?? '[]', true);

        return is_array($decoded) ? $decoded : [];
    }

    public function normalizeExceptions(array $exceptions): array
    {
        return array_values(array_filter(array_map(function (mixed $exception): ?array {
            if (!is_array($exception)) {
                return null;
            }

            if (!in_array($exception['type'] ?? null, ['work', 'free'], true)) {
                return null;
            }

            if (blank($exception['from'] ?? null) || blank($exception['to'] ?? null)) {
                return null;
            }

            return [
                'type' => $exception['type'],
                'from' => (string)$exception['from'],
                'to' => (string)$exception['to'],
            ];
        }, $exceptions)));
    }

    public function timezone(?string $timezone): string
    {
        return in_array($timezone, DateTimeZone::listIdentifiers(), true)
            ? $timezone
            : (config('app.timezone') ?: 'Europe/Moscow');
    }

    public function timezoneOptions(): array
    {
        static $options = null;

        if (is_array($options)) {
            return $options;
        }

        $zones = DateTimeZone::listIdentifiers();
        $options = array_combine($zones, $zones);

        return $options ?: ['Europe/Moscow' => 'Europe/Moscow'];
    }

    public function validatePayload(array $payload): void
    {
        $errors = [];

        $timezone = (string)($payload['timezone'] ?? '');
        if (!in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            $errors['timezone'] = 'Укажите корректный часовой пояс.';
        }

        $mode = (string)($payload['mode'] ?? '');
        if (!in_array($mode, ['always', 'weekly', 'cycle'], true)) {
            $errors['mode'] = 'Некорректный режим графика.';
        }

        $this->validateDateTimeRanges($payload['exceptions'] ?? [], 'exceptions', $errors, 'Исключения');

        if ($mode === 'weekly') {
            $this->validateWeeklyRules($payload['weekly_rules'] ?? [], $errors);
        }

        if ($mode === 'cycle') {
            $this->validateCycleConfig($payload['cycle'] ?? [], $errors);
        }

        if (!empty($errors)) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function buildQuickPayload(array $data): array
    {
        $preset = $data['quick_preset'] ?? 'cycle_2_2';
        $from = $data['quick_from'] ?? '09:00:00';
        $to = $data['quick_to'] ?? '18:00:00';
        $anchorDate = $data['quick_anchor_date'] ?? Carbon::now()->toDateString();

        $payload = [
            'mode' => 'cycle',
            'timezone' => (string)($data['timezone'] ?? (config('app.timezone') ?: 'Europe/Moscow')),
            'exceptions' => $this->normalizeDateTimeRanges($data['exceptions'] ?? []),
        ];

        if ($preset === 'always') {
            $payload['mode'] = 'always';

            return $payload;
        }

        if ($preset === 'weekdays_5_2') {
            $payload['mode'] = 'weekly';
            $payload['weekly_rules'] = array_map(function (int $day) use ($from, $to): array {
                return [
                    'day' => $day,
                    'from' => Carbon::parse($from)->format('H:i:s'),
                    'to' => Carbon::parse($to)->format('H:i:s'),
                ];
            }, [1, 2, 3, 4, 5]);

            return $payload;
        }

        $workDays = $preset === 'cycle_3_3' ? 3 : 2;
        $restDays = $preset === 'cycle_3_3' ? 3 : 2;

        $payload['mode'] = 'cycle';
        $payload['cycle'] = [
            'anchor_date' => Carbon::parse($anchorDate)->format('Y-m-d'),
            'from' => Carbon::parse($from)->format('H:i:s'),
            'to' => Carbon::parse($to)->format('H:i:s'),
            'work_days' => $workDays,
            'rest_days' => $restDays,
        ];

        return $payload;
    }

    private function resolveQuickState(array $decoded): array
    {
        $state = [
            'preset' => 'cycle_2_2',
            'from' => '09:00:00',
            'to' => '18:00:00',
            'anchor_date' => Carbon::now()->toDateString(),
            'advanced_mode' => false,
        ];

        $mode = $decoded['mode'] ?? null;
        if ($mode === 'always') {
            $state['preset'] = 'always';

            return $state;
        }

        if ($mode === 'cycle') {
            $workDays = (int)($decoded['cycle']['work_days'] ?? 0);
            $restDays = (int)($decoded['cycle']['rest_days'] ?? 0);
            $state['from'] = $decoded['cycle']['from'] ?? $state['from'];
            $state['to'] = $decoded['cycle']['to'] ?? $state['to'];
            $state['anchor_date'] = $decoded['cycle']['anchor_date'] ?? $state['anchor_date'];

            if ($workDays === 2 && $restDays === 2) {
                $state['preset'] = 'cycle_2_2';

                return $state;
            }

            if ($workDays === 3 && $restDays === 3) {
                $state['preset'] = 'cycle_3_3';

                return $state;
            }

            $state['advanced_mode'] = true;

            return $state;
        }

        if ($mode === 'weekly' && $this->isWeekdaysPreset($decoded['weekly_rules'] ?? [])) {
            $state['preset'] = 'weekdays_5_2';
            $firstRule = $decoded['weekly_rules'][0] ?? [];
            $state['from'] = $firstRule['from'] ?? $state['from'];
            $state['to'] = $firstRule['to'] ?? $state['to'];

            return $state;
        }

        if ($mode !== null) {
            $state['advanced_mode'] = true;
        }

        return $state;
    }

    private function isWeekdaysPreset(array $rules): bool
    {
        if (count($rules) !== 5) {
            return false;
        }

        $byDay = [];
        foreach ($rules as $rule) {
            if (!is_array($rule)) {
                return false;
            }

            $day = (int)($rule['day'] ?? 0);
            if ($day < 1 || $day > 5) {
                return false;
            }

            $byDay[$day] = $rule;
        }

        if (count($byDay) !== 5) {
            return false;
        }

        $first = reset($byDay);
        $from = $first['from'] ?? null;
        $to = $first['to'] ?? null;
        if (!$from || !$to) {
            return false;
        }

        foreach ([1, 2, 3, 4, 5] as $day) {
            if (($byDay[$day]['from'] ?? null) !== $from || ($byDay[$day]['to'] ?? null) !== $to) {
                return false;
            }
        }

        return true;
    }

    private function normalizeDateTimeRanges(array $items): array
    {
        return array_values(array_filter(array_map(function (array $item): ?array {
            $from = $item['from'] ?? null;
            $to = $item['to'] ?? null;
            $type = $item['type'] ?? null;

            if (!$from || !$to || !in_array($type, ['work', 'free'], true)) {
                return null;
            }

            return [
                'type' => $type,
                'from' => Carbon::parse($from)->format('Y-m-d H:i:s'),
                'to' => Carbon::parse($to)->format('Y-m-d H:i:s'),
            ];
        }, $items)));
    }

    private function validateDateTimeRanges(array $ranges, string $key, ?array &$errors, string $label): void
    {
        $errors ??= [];
        $intervals = [];

        foreach ($ranges as $index => $range) {
            if (!is_array($range)) {
                $errors["{$key}.{$index}.from"] = "{$label}: неверный формат периода.";
                continue;
            }

            try {
                $from = Carbon::parse($range['from'] ?? null);
                $to = Carbon::parse($range['to'] ?? null);
            } catch (\Throwable) {
                $errors["{$key}.{$index}.from"] = "{$label}: неверный формат даты/времени.";
                continue;
            }

            if ($from->gte($to)) {
                $errors["{$key}.{$index}.to"] = "{$label}: конец периода должен быть позже начала.";
                continue;
            }

            $intervals[] = [
                'index' => $index,
                'start' => $from->timestamp,
                'end' => $to->timestamp,
            ];
        }

        usort($intervals, fn(array $a, array $b): int => $a['start'] <=> $b['start']);

        for ($i = 1; $i < count($intervals); $i++) {
            $prev = $intervals[$i - 1];
            $curr = $intervals[$i];

            if ($curr['start'] < $prev['end']) {
                $errors["{$key}.{$curr['index']}.from"] = "{$label}: периоды не должны пересекаться.";
                $errors["{$key}.{$prev['index']}.from"] = "{$label}: периоды не должны пересекаться.";
            }
        }
    }

    private function validateWeeklyRules(array $rules, array &$errors): void
    {
        if (count($rules) === 0) {
            $errors['weekly_rules'] = 'Добавьте хотя бы одно правило для режима "По неделе".';
            return;
        }

        $segments = [];
        $daySeconds = 86400;

        foreach ($rules as $index => $rule) {
            if (!is_array($rule)) {
                $errors["weekly_rules.{$index}.day"] = 'Неверный формат правила дня.';
                continue;
            }

            $day = (int)($rule['day'] ?? 0);
            if ($day < 1 || $day > 7) {
                $errors["weekly_rules.{$index}.day"] = 'День недели должен быть в диапазоне 1..7.';
                continue;
            }

            $fromSeconds = $this->timeToSeconds((string)($rule['from'] ?? ''));
            $toSeconds = $this->timeToSeconds((string)($rule['to'] ?? ''));

            if ($fromSeconds === null) {
                $errors["weekly_rules.{$index}.from"] = 'Некорректное время начала.';
                continue;
            }

            if ($toSeconds === null) {
                $errors["weekly_rules.{$index}.to"] = 'Некорректное время окончания.';
                continue;
            }

            if ($fromSeconds === $toSeconds) {
                $errors["weekly_rules.{$index}.to"] = 'Начало и конец смены не должны совпадать.';
                continue;
            }

            $dayStart = ($day - 1) * $daySeconds;

            if ($fromSeconds < $toSeconds) {
                $segments[] = [
                    'index' => $index,
                    'start' => $dayStart + $fromSeconds,
                    'end' => $dayStart + $toSeconds,
                ];
                continue;
            }

            $segments[] = [
                'index' => $index,
                'start' => $dayStart + $fromSeconds,
                'end' => $dayStart + $daySeconds,
            ];

            $nextDayStart = ($day % 7) * $daySeconds;
            $segments[] = [
                'index' => $index,
                'start' => $nextDayStart,
                'end' => $nextDayStart + $toSeconds,
            ];
        }

        usort($segments, fn(array $a, array $b): int => $a['start'] <=> $b['start']);

        for ($i = 1; $i < count($segments); $i++) {
            $prev = $segments[$i - 1];
            $curr = $segments[$i];

            if ($curr['start'] < $prev['end']) {
                $errors["weekly_rules.{$curr['index']}.from"] = 'Недельные интервалы не должны пересекаться.';
                $errors["weekly_rules.{$prev['index']}.from"] = 'Недельные интервалы не должны пересекаться.';
            }
        }
    }

    private function validateCycleConfig(array $cycle, array &$errors): void
    {
        $anchorDate = $cycle['anchor_date'] ?? null;
        if (!is_string($anchorDate) || trim($anchorDate) === '') {
            $errors['cycle.anchor_date'] = 'Укажите дату старта цикла.';
        } else {
            try {
                Carbon::parse($anchorDate);
            } catch (\Throwable) {
                $errors['cycle.anchor_date'] = 'Некорректная дата старта цикла.';
            }
        }

        $workDays = (int)($cycle['work_days'] ?? 0);
        if ($workDays < 1 || $workDays > 14) {
            $errors['cycle.work_days'] = 'Количество рабочих дней должно быть в диапазоне 1..14.';
        }

        $restDays = (int)($cycle['rest_days'] ?? 0);
        if ($restDays < 1 || $restDays > 14) {
            $errors['cycle.rest_days'] = 'Количество выходных дней должно быть в диапазоне 1..14.';
        }

        $fromSeconds = $this->timeToSeconds((string)($cycle['from'] ?? ''));
        if ($fromSeconds === null) {
            $errors['cycle.from'] = 'Некорректное время начала смены.';
        }

        $toSeconds = $this->timeToSeconds((string)($cycle['to'] ?? ''));
        if ($toSeconds === null) {
            $errors['cycle.to'] = 'Некорректное время окончания смены.';
        }

        if ($fromSeconds !== null && $toSeconds !== null && $fromSeconds === $toSeconds) {
            $errors['cycle.to'] = 'Начало и конец смены не должны совпадать.';
        }
    }

    private function timeToSeconds(string $time): ?int
    {
        $parts = explode(':', $time);
        if (count($parts) < 2) {
            return null;
        }

        $hours = (int)$parts[0];
        $minutes = (int)$parts[1];
        $seconds = isset($parts[2]) ? (int)$parts[2] : 0;

        if ($hours < 0 || $hours > 23 || $minutes < 0 || $minutes > 59 || $seconds < 0 || $seconds > 59) {
            return null;
        }

        return $hours * 3600 + $minutes * 60 + $seconds;
    }

    /**
     * @param array<int, array{type: string, from: string, to: string}> $exceptions
     * @param array{type: string, from: string, to: string} $candidate
     * @return array<int, array{type: string, from: string, to: string}>
     */
    private function reconcileExceptionRanges(array $exceptions, array $candidate): array
    {
        $candidateType = $candidate['type'];
        $candidateStart = Carbon::parse($candidate['from']);
        $candidateEnd = Carbon::parse($candidate['to']);
        $mergedStart = $candidateStart->copy();
        $mergedEnd = $candidateEnd->copy();
        $result = [];

        foreach ($exceptions as $exception) {
            $type = $exception['type'] ?? null;
            if (!in_array($type, ['work', 'free'], true)) {
                continue;
            }

            $start = Carbon::parse($exception['from']);
            $end = Carbon::parse($exception['to']);

            if ($type === $candidateType && $this->rangesTouchOrOverlap($start, $end, $mergedStart, $mergedEnd)) {
                $mergedStart = $start->lt($mergedStart) ? $start : $mergedStart;
                $mergedEnd = $end->gt($mergedEnd) ? $end : $mergedEnd;

                continue;
            }

            if ($type !== $candidateType) {
                foreach ($this->subtractRange($start, $end, $candidateStart, $candidateEnd) as $segment) {
                    $result[] = [
                        'type' => $type,
                        'from' => $segment['start']->format('Y-m-d H:i:s'),
                        'to' => $segment['end']->format('Y-m-d H:i:s'),
                    ];
                }

                continue;
            }

            $result[] = [
                'type' => $type,
                'from' => $start->format('Y-m-d H:i:s'),
                'to' => $end->format('Y-m-d H:i:s'),
            ];
        }

        $result[] = [
            'type' => $candidateType,
            'from' => $mergedStart->format('Y-m-d H:i:s'),
            'to' => $mergedEnd->format('Y-m-d H:i:s'),
        ];

        return $this->normalizeExceptions($result);
    }

    private function rangesTouchOrOverlap(
        Carbon $leftStart,
        Carbon $leftEnd,
        Carbon $rightStart,
        Carbon $rightEnd
    ): bool {
        return $leftStart->lte($rightEnd) && $leftEnd->gte($rightStart);
    }

    /**
     * @return array<int, array{start: Carbon, end: Carbon}>
     */
    private function subtractRange(Carbon $start, Carbon $end, Carbon $cutStart, Carbon $cutEnd): array
    {
        if ($cutEnd->lte($start) || $cutStart->gte($end)) {
            return [
                [
                    'start' => $start,
                    'end' => $end,
                ],
            ];
        }

        $segments = [];

        if ($cutStart->gt($start)) {
            $segments[] = [
                'start' => $start,
                'end' => $cutStart->copy()->min($end),
            ];
        }

        if ($cutEnd->lt($end)) {
            $segments[] = [
                'start' => $cutEnd->copy()->max($start),
                'end' => $end,
            ];
        }

        return array_values(
            array_filter(
                $segments,
                static fn(array $segment): bool => $segment['start']->lt($segment['end'])
            )
        );
    }
}
