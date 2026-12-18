<?php

namespace App\Services\ContactMerge;

use App\Jobs\ContactMerge\ConnectWebhooks;
use App\Models\Integrations\ContactMerge\Setting;
use App\Services\amoCRM\Client;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class Webhooks
{
    private const EVENTS = ['add_contact', 'update_contact'];

    public function signature(Setting $setting): string
    {
        return hash_hmac('sha256', implode('|', ['contact-merge', $setting->id, $setting->user_id,
            $setting->account_id, $setting->account?->amo_account_id]), (string) config('app.key'));
    }

    public function resume(Setting $setting): void
    {
        if ($this->wanted($setting)) {
            ConnectWebhooks::dispatchAfterCommit($setting->id, $setting->account_id);
            app(Discovery::class)->reindex($setting);
        }
    }

    public function scheduleChecks(): void
    {
        Setting::query()->where('active', true)->where('enabled', true)->whereNotNull('account_id')
            ->where('settings->auto_enabled', true)
            ->where(fn ($q) => $q->whereNull('connected_at')->orWhere('connected_at', '<=', now()->subHours(6)))
            ->with(['account', 'user'])->chunkById(100, function ($settings) {
                foreach ($settings as $setting) {
                    if (app(Access::class)->canRun($setting)) {
                        ConnectWebhooks::dispatchAfterCommit($setting->id, $setting->account_id);
                    }
                }
            });
    }

    public function connect(Setting $setting): void
    {
        if (! $this->wanted($setting)) {
            return;
        }
        $url = rtrim(config('workflow-webhooks.public_url') ?: config('app.url'), '/')
            .route('contact-merge.hook', [$setting->id, $this->signature($setting)], false);
        if (parse_url($url, PHP_URL_SCHEME) !== 'https') {
            throw new RuntimeException('Для подписки на события нужен HTTPS.');
        }
        $accountId = $setting->account_id;
        $amoId = $setting->account->amo_account_id;
        try {
            $client = app()->makeWith(Client::class, ['account' => $setting->account]);
            if (! $this->confirmed($client, $url, $amoId)) {
                $this->mark($setting, $accountId, null);
                $remote = $client->requestV4('GET', '/api/v4/account');
                if ((int) ($remote['id'] ?? 0) !== $amoId || strcasecmp((string) ($remote['subdomain'] ?? ''), $setting->account->subdomain) !== 0) {
                    throw new RuntimeException('amoCRM не подтвердила аккаунт перед подпиской.');
                }
                $setting->refresh();
                if ($setting->account_id != $accountId || $setting->account?->amo_account_id !== $amoId || ! $this->wanted($setting)) {
                    return;
                }
                try {
                    $client->requestV4('POST', '/api/v4/webhooks', ['destination' => $url, 'settings' => self::EVENTS]);
                } catch (Throwable $exception) {
                    if ((int) $exception->getCode() !== 402) {
                        throw $exception;
                    }
                    $setting->refresh();
                    if ($setting->account_id == $accountId && $setting->account?->amo_account_id === $amoId
                        && ! $setting->connected_at && $this->wanted($setting)) {
                        ChangePolling::start($setting);
                    }

                    return;
                }
                if (! $this->confirmed($client, $url, $amoId)) {
                    throw new RuntimeException('amoCRM не подтвердила подписку.');
                }
            }
        } catch (Throwable $exception) {
            $this->mark($setting, $accountId, null);
            // The response body or request URL can contain the signed destination.
            Log::warning('contact-merge.webhook', ['setting_id' => $setting->id, 'code' => (int) $exception->getCode()]);
            throw new RuntimeException('Не удалось подтвердить вебхук в amoCRM.', (int) $exception->getCode());
        }

        $this->mark($setting, $accountId, now());
        ChangePolling::stop($setting);
    }

    private function confirmed(Client $client, string $url, int $amoId): bool
    {
        $hooks = $client->requestV4('GET', '/api/v4/webhooks', [], ['filter' => ['destination' => $url]]);
        foreach ($hooks['_embedded']['webhooks'] ?? [] as $hook) {
            $events = $hook['settings'] ?? null;
            if (($hook['destination'] ?? null) === $url && empty($hook['disabled'])
                && (int) ($hook['account_id'] ?? $amoId) === $amoId && is_array($events)
                && count($events) === count(self::EVENTS) && ! array_diff(self::EVENTS, $events)) {
                return true;
            }
        }

        return false;
    }

    private function wanted(Setting $setting): bool
    {
        return $setting->options()['auto_enabled'] && app(Access::class)->canRun($setting);
    }

    private function mark(Setting $setting, int $accountId, ?\DateTimeInterface $confirmedAt): void
    {
        Setting::whereKey($setting->id)->where('account_id', $accountId)->where('enabled', true)->where('active', true)
            ->where('settings->auto_enabled', true)->update(['connected_at' => $confirmedAt]);
    }
}
