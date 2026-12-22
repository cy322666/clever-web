<?php

namespace App\Services\Distribution;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

class ScheduleDayPreview
{
    private array $settings;

    private array $exceptions;

    public readonly string $timezone;

    public function __construct(?string $settingsJson, ScheduleSettingsService $service)
    {
        $this->settings = $service->decodeSettings($settingsJson);
        $this->timezone = $service->timezone($this->settings['timezone'] ?? null);
        $exceptions = $this->settings['exceptions'] ?? [];
        $this->exceptions = [];

        foreach ($service->normalizeExceptions(is_array($exceptions) ? $exceptions : []) as $exception) {
            try {
                $this->exceptions[] = [
                    'rule' => $exception,
                    'start' => CarbonImmutable::parse($exception['from'], $this->timezone),
                    'end' => CarbonImmutable::parse($exception['to'], $this->timezone),
                ];
            } catch (\Exception) {
                continue;
            }
        }
    }

    public function isConfigured(): bool
    {
        return $this->settings !== [];
    }

    /** @return array{override: bool, periods: list<array{from: string, to: string}>} */
    public function forDate(string $date): array
    {
        if (!$this->isConfigured()) {
            return ['override' => false, 'periods' => []];
        }

        $day = CarbonImmutable::parse($date, $this->timezone)->startOfDay();
        if ($day->toDateString() !== $date) {
            return ['override' => false, 'periods' => []];
        }
        $nextDay = $day->addDay()->startOfDay();
        $boundaries = [$day->timestamp, $nextDay->timestamp];
        $exceptions = [];

        foreach ($this->exceptions as $exception) {
            if ($exception['end']->lt($day) || $exception['start']->gte($nextDay)) {
                continue;
            }

            $exceptions[] = $exception['rule'];
            $boundaries[] = max($day->timestamp, $exception['start']->timestamp);
            $boundaries[] = min($nextDay->timestamp, $exception['end']->timestamp + 1);
        }

        $rules = match ($this->settings['mode'] ?? 'weekly') {
            'weekly' => $this->settings['weekly_rules'] ?? [],
            'cycle' => [$this->settings['cycle'] ?? []],
            default => [],
        };

        $wallMidnight = CarbonImmutable::parse($date, 'UTC')->timestamp;
        // Include clock changes and both occurrences of a repeated local time.
        $transitions = $day->getTimezone()->getTransitions($day->timestamp, $nextDay->timestamp) ?: [];
        $offsets = array_unique([$day->offset, ...array_column($transitions, 'offset')]);
        foreach ($transitions as $transition) {
            $boundaries[] = $transition['ts'];
        }

        foreach ((array)$rules as $rule) {
            foreach (['from' => 0, 'to' => 1] as $key => $offset) {
                $time = $rule[$key] ?? null;
                if (is_string($time) && preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?\z/', $time)) {
                    [$hours, $minutes, $seconds] = array_pad(array_map('intval', explode(':', $time)), 3, 0);
                    $wallTime = $wallMidnight + $hours * 3600 + $minutes * 60 + $seconds + $offset;
                    foreach ($offsets as $utcOffset) {
                        $boundaries[] = max($day->timestamp, min($nextDay->timestamp, $wallTime - $utcOffset));
                    }
                }
            }
        }

        $boundaries = array_values(array_unique($boundaries));
        sort($boundaries, SORT_NUMERIC);
        $settings = json_encode([...$this->settings, 'exceptions' => $exceptions], JSON_THROW_ON_ERROR);
        $ranges = [];

        // Between these boundaries the existing evaluator cannot change its answer.
        for ($index = 0; $index < count($boundaries) - 1; $index++) {
            $from = $boundaries[$index];
            $to = $boundaries[$index + 1];

            if (!ScheduleEvaluator::isWorkingNow($settings, Carbon::createFromTimestamp($from, $this->timezone), $this->timezone)) {
                continue;
            }

            $last = array_key_last($ranges);
            if ($last !== null && $ranges[$last]['to'] === $from) {
                $ranges[$last]['to'] = $to;
            } else {
                $ranges[] = ['from' => $from, 'to' => $to];
            }
        }

        return [
            'override' => $exceptions !== [],
            'periods' => array_map(fn (array $range): array => [
                'from' => $this->timeAt($range['from']),
                'to' => $range['to'] === $nextDay->timestamp ? '00:00' : $this->timeAt($range['to']),
            ], $ranges),
        ];
    }

    private function timeAt(int $timestamp): string
    {
        return CarbonImmutable::createFromTimestamp($timestamp, $this->timezone)->format('H:i');
    }
}
