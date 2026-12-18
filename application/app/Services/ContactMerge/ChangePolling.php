<?php

namespace App\Services\ContactMerge;

use App\Jobs\ContactMerge\PollChanges;
use App\Models\Integrations\ContactMerge\Setting;
use App\Services\ContactMerge\Api\AmoContactMergeService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\LazyCollection;

/** Used only when amoCRM rejects webhook registration with HTTP 402. */
final class ChangePolling
{
    public function __construct(private Access $access, private Discovery $discovery) {}

    private static function key(Setting $setting): string
    {
        return implode(':', ['cm-changes', $setting->id, $setting->user_id, $setting->account_id, $setting->account?->amo_account_id]);
    }

    public static function start(Setting $setting): void
    {
        // Repeated registration attempts must not advance the cursor. Never replay the existing database.
        if (Cache::add(self::key($setting), ['from' => now()->timestamp + 1, 'checked' => null], now()->addHour())) {
            Log::warning('contact-merge.webhook', ['setting_id' => $setting->id, 'code' => 402, 'polling' => true]);
        }
    }

    public static function stop(Setting $setting): void
    {
        Cache::forget(self::key($setting));
    }

    public static function notice(Setting $setting): ?string
    {
        if ($setting->connected_at || ! $setting->enabled || ! $setting->options()['auto_enabled']) {
            return null;
        }
        $state = Cache::get(self::key($setting));
        if (! $state) {
            return null;
        }
        $message = 'amoCRM отклонила регистрацию вебхука (HTTP 402). ';
        if (! $state['checked']) {
            return $message.'Ожидается первая проверка через API.';
        }

        return $message.($state['checked'] >= now()->subMinutes(3)->timestamp
            ? 'Clever проверяет изменения через API раз в минуту.'
            : 'Проверка через API задерживается.');
    }

    public function schedule(): void
    {
        Setting::where('active', true)->where('enabled', true)->whereNotNull('account_id')
            ->whereNull('connected_at')->where('settings->auto_enabled', true)->with('account')
            ->eachById(function (Setting $setting) {
                if (Cache::has(self::key($setting))) {
                    PollChanges::dispatch($setting->id, $setting->account_id);
                }
            });
    }

    public function run(int $settingId, int $accountId): void
    {
        $setting = Setting::where('account_id', $accountId)->with('account')->find($settingId);
        if (! $setting) {
            return;
        }
        $key = self::key($setting);
        $state = Cache::get($key);
        if (! $state) {
            return;
        }
        if (! $this->eligible($setting)) {
            Cache::forget($key);

            return;
        }
        $from = $state['from'];
        $to = now()->timestamp - 5;
        if ($from > $to) {
            return;
        }
        $api = app()->makeWith(AmoContactMergeService::class, ['account' => $setting->account]);
        foreach (['contacts', 'leads'] as $entity) {
            $changes = LazyCollection::make(fn () => yield from $api->changes($entity, $from, $to));
            foreach ($changes->chunk(100) as $chunk) {
                if (self::key($setting->refresh()) !== $key || ! $this->eligible($setting) || Cache::get($key) !== $state) {
                    return;
                }
                if ($entity === 'contacts') {
                    $this->discovery->receive($setting, ['update' => $chunk->all()]);
                } else {
                    $this->discovery->receive($setting, [], $chunk->all());
                }
            }
        }
        // Overlap the last few seconds. The contact inbox and lead job deduplicate replays.
        if (Cache::get($key) === $state) {
            Cache::put($key, ['from' => max($from, $to - 5), 'checked' => now()->timestamp], now()->addHour());
        }
    }

    private function eligible(Setting $setting): bool
    {
        return ! $setting->connected_at && $setting->options()['auto_enabled'] && $this->access->canRun($setting);
    }
}
