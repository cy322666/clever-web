<?php

namespace App\Services\Payments\Adesk;

use App\Models\App;
use App\Models\Core\Account;
use App\Models\Integrations\Adesk\Setting;
use App\Support\Crm\CrmProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class Installation
{
    public static function configured(): bool
    {
        $config = config('services.amocrm.widgets.adesk');

        return filled($config['client_id'] ?? null) && filled($config['client_secret'] ?? null) && filled($config['redirect_uri'] ?? null);
    }

    public static function url(Setting $setting): ?string
    {
        $user = auth()->user();
        abort_unless($user?->active && (int) $setting->user_id === (int) $user->id && App::allowsWidget('adesk', $user), 403);
        $id = config('services.amocrm.widgets.adesk.client_id');
        if (! self::configured()) {
            return null;
        }
        $state = 'adesk.'.Str::random(48);
        Cache::put($state, $setting->id, now()->addMinutes(30));

        return CrmProvider::authorizationUrl('amocrm').'?'.http_build_query(['client_id' => $id, 'state' => $state]);
    }

    public static function owner(string $state): ?int
    {
        if (! App::inDevelopment('adesk') && ! str_starts_with($state, 'adesk.')) {
            return null;
        }
        $id = preg_match('/^adesk\.[a-zA-Z0-9]{48}$/D', $state) ? Cache::pull($state) : null;
        $setting = $id ? Setting::find($id) : null;
        if (! $setting || ! App::allowsWidget('adesk', (int) $setting->user_id)) {
            throw ValidationException::withMessages(['connection' => 'Откройте подключение Adesk в Clever ещё раз.']);
        }

        return $setting->user_id;
    }

    public static function bind(App $app, Account $account): void
    {
        DB::transaction(function () use ($app, $account) {
            $setting = Setting::where('user_id', $account->user_id)->lockForUpdate()->findOrFail($app->setting_id);
            if ($setting->amo_account_id && $setting->amo_account_id !== $account->amo_account_id) {
                throw new RuntimeException('Adesk уже привязан к другому аккаунту amoCRM.');
            }
            $setting->forceFill(['account_id' => $account->id, 'amo_account_id' => $account->amo_account_id])->save();
        });
    }
}
