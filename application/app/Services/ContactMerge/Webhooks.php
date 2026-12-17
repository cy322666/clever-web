<?php

namespace App\Services\ContactMerge;

use App\Models\Integrations\ContactMerge\Setting;
use App\Services\amoCRM\Client;
use RuntimeException;

class Webhooks
{
    private const EVENTS = ['add_contact', 'update_contact'];

    public function signature(Setting $setting): string
    {
        return hash_hmac('sha256', implode('|', ['contact-merge', $setting->id, $setting->user_id,
            $setting->account_id, $setting->account?->amo_account_id]), (string) config('app.key'));
    }

    public function connect(Setting $setting): void
    {
        if (! app(Access::class)->canRun($setting) || ! $setting->options()['auto_enabled']) {
            return;
        }
        $url = rtrim(config('workflow-webhooks.public_url') ?: config('app.url'), '/')
            .route('contact-merge.hook', [$setting->id, $this->signature($setting)], false);
        if (parse_url($url, PHP_URL_SCHEME) !== 'https') {
            throw new RuntimeException('Для подписки на события нужен HTTPS.');
        }
        $client = new Client($setting->account);
        $connected = function () use ($client, $url) {
            $hooks = $client->requestV4('GET', '/api/v4/webhooks');
            $hook = collect(data_get($hooks, '_embedded.webhooks', []))->firstWhere('destination', $url);

            return $hook && empty($hook['disabled']) && ! array_diff(self::EVENTS, $hook['settings'] ?? []);
        };
        if (! $connected()) {
            $client->requestV4('POST', '/api/v4/webhooks', ['destination' => $url, 'settings' => self::EVENTS]);
            if (! $connected()) {
                throw new RuntimeException('amoCRM не подтвердил подписку на события контактов.');
            }
        }
        Setting::whereKey($setting->id)->where('account_id', $setting->account_id)->update(['connected_at' => now()]);
    }
}
