<?php

namespace App\Services\ContactMerge;

use App\Filament\Resources\Integrations\ContactMergeResource;
use App\Models\Core\Account;
use App\Models\Integrations\ContactMerge\Setting;
use App\Services\Billing\WidgetSubscriptionAccessService;
use App\Services\Integrations\AmoCrmOwnershipGuard;
use App\Services\Integrations\AmoCrmWidgetInstallationService;
use App\Support\Crm\CrmProvider;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class SharedAuthorization
{
    private const PREFIX = 'cm-shared.';

    public static function isCallback(Request $request): bool
    {
        $state = $request->query('state');

        return $request->is('api/amocrm/redirect') && is_string($state) && str_starts_with($state, self::PREFIX);
    }

    public function start(Setting $setting, Request $request): string
    {
        foreach (['client_id', 'client_secret', 'redirect_uri'] as $field) {
            abort_if(blank(config('services.amocrm.'.$field)), 503, 'Общая авторизация amoCRM не настроена.');
        }
        abort_if($setting->account_id && Account::normalizeWidget($setting->account?->widget) !== Account::DEFAULT_WIDGET, 409);
        $state = self::PREFIX.Str::random(48);
        Cache::put($state, [$setting->id, $setting->user_id, hash('sha256', $request->session()->getId())], now()->addMinutes(15));

        return CrmProvider::authorizationUrl(CrmProvider::AMOCRM).'?'.http_build_query([
            'client_id' => config('services.amocrm.client_id'),
            'state' => $state,
            'uri' => ContactMergeResource::getUrl('edit', ['record' => $setting->id], panel: 'app'),
        ]);
    }

    public function complete(Request $request): RedirectResponse
    {
        $state = (string) $request->query('state');
        abort_unless(preg_match('/^cm-shared\.[A-Za-z0-9]{48}$/D', $state), 400);
        $context = Cache::lock($state.'.lock', 5)->get(fn () => Cache::pull($state));
        abort_unless(is_array($context), 410, 'Ссылка подключения истекла. Начните подключение заново.');
        [$settingId, $userId, $sessionHash] = $context;
        abort_unless($request->user('web')?->getAuthIdentifier() == $userId
            && hash_equals($sessionHash, hash('sha256', $request->session()->getId())), 403);
        $setting = Setting::where('user_id', $userId)->findOrFail($settingId);
        $status = 'error';
        try {
            $referer = (string) $request->query('referer');
            // This widget currently supports only the Russian API. Keep the grant on that domain.
            $domain = str_contains($referer, '://') ? $referer : 'https://'.$referer;
            $host = strtolower((string) parse_url($domain, PHP_URL_HOST));
            abort_unless(preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.amocrm\.ru$/D', $host), 422);
            abort_unless($setting->user?->active && $setting->app()->exists(), 403);
            $incoming = $request->query('client_id');
            abort_if($incoming !== null && $incoming !== config('services.amocrm.client_id'), 422);
            $grant = app(AmoCrmWidgetInstallationService::class)->exchangeAccountGrant(
                (string) $request->query('code'), $host, Account::DEFAULT_WIDGET
            );
            $this->bind($setting, $grant);
            $status = 'success';
        } catch (Throwable $error) {
            Log::warning('contact-merge.oauth.failed', ['setting_id' => $setting->id, 'exception' => $error::class]);
        }

        return redirect()->to(ContactMergeResource::getUrl('edit', ['record' => $setting->id, 'amocrm_auth' => $status], panel: 'app'))
            ->withHeaders(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    private function bind(Setting $setting, array $grant): void
    {
        $remoteId = (int) ($grant['account']['id'] ?? 0);
        $subdomain = $grant['domain']['subdomain'];
        abort_unless($remoteId > 0 && strcasecmp((string) ($grant['account']['subdomain'] ?? ''), $subdomain) === 0, 409);
        app(AmoCrmOwnershipGuard::class)->transaction($subdomain, 'ru', $remoteId, function () use ($setting, $grant, $remoteId, $subdomain) {
            $locked = Setting::whereKey($setting->id)->where('user_id', $setting->user_id)->lockForUpdate()->firstOrFail();
            $user = $locked->user()->lockForUpdate()->firstOrFail();
            abort_unless($user->active && $locked->app()->exists(), 403);
            $slots = $user->accounts()->where(fn ($q) => $q->where('widget', Account::DEFAULT_WIDGET)->orWhereNull('widget'))
                ->lockForUpdate()->limit(2)->get();
            abort_if($slots->count() > 1, 409);
            $slot = $slots->first() ?? new Account(['user_id' => $user->id, 'widget' => Account::DEFAULT_WIDGET]);
            abort_if($locked->account_id && $locked->account_id != $slot->id, 409);
            abort_if($slot->amo_account_id && (int) $slot->amo_account_id !== $remoteId, 409);
            abort_if(($slot->active || filled($slot->refresh_token)) && filled($slot->subdomain)
                && strcasecmp($slot->subdomain, $subdomain) !== 0, 409);
            $token = $grant['token'];
            $slot->forceFill($grant['oauth'] + [
                'subdomain' => $subdomain, 'amo_account_id' => $remoteId, 'zone' => 'ru',
                'widget' => Account::DEFAULT_WIDGET, 'active' => true, 'code' => null,
                'access_token' => $token['access_token'], 'refresh_token' => $token['refresh_token'],
                'expires_in' => (int) ($token['expires_in'] ?? 86400), 'created_at' => (int) ($token['created_at'] ?? time()),
            ])->save();
            $locked->forceFill(['account_id' => $slot->id, 'connected_at' => null])->save();
            app(WidgetSubscriptionAccessService::class)->ensureTrialForWidget($user, 'contact-merge',
                (int) config('integrations.definitions.contact-merge.trial_days', 7));
            app(Webhooks::class)->resume($locked->refresh());
        });
    }
}
