<?php

namespace App\Services\Payments\Adesk;

use App\Models\App;
use App\Models\Integrations\Adesk\Setting;
use App\Services\amoCRM\Client;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

final class WidgetAuth
{
    /** amoCRM $authorizedAjax disposable JWT. Trust neither the request body nor Referer for tenancy. */
    public function authenticate(string $token): Setting
    {
        $config = config('services.amocrm.widgets.adesk');
        $parts = explode('.', $token);
        abort_unless(count($parts) === 3 && filled($config['client_secret']) && filled($config['client_id']), 401);
        [$header, $body, $signature] = $parts;
        $mac = hash_hmac('sha256', $header.'.'.$body, $config['client_secret'], true);
        abort_unless(hash_equals(rtrim(strtr(base64_encode($mac), '+/', '-_'), '='), $signature), 401);
        $decode = fn ($s) => json_decode((string) base64_decode(strtr($s, '-_', '+/'), true), true);
        $claims = $decode($body);
        $now = now()->timestamp;
        $audience = preg_replace('~^(https?://[^/]+).*~', '$1', $config['redirect_uri']);
        abort_unless(($decode($header)['alg'] ?? null) === 'HS256'
            && ($claims['client_uuid'] ?? null) === $config['client_id']
            && rtrim((string) ($claims['aud'] ?? ''), '/') === $audience
            && Str::isUuid($claims['jti'] ?? '') && (int) ($claims['account_id'] ?? 0) > 0 && (int) ($claims['user_id'] ?? 0) > 0
            && ($claims['nbf'] ?? PHP_INT_MAX) <= $now && ($claims['iat'] ?? PHP_INT_MAX) <= $now
            && ($claims['exp'] ?? 0) > $now, 401);

        $setting = Setting::where('amo_account_id', $claims['account_id'])->first();
        abort_unless($setting?->available(), 403, 'Сначала подключите Adesk в кабинете Clever.');
        $account = $setting->account;
        $zone = $account->zone ?: 'ru';
        $host = $account->subdomain.'.'.(str_contains($zone, '.') ? $zone : "amocrm.$zone");
        abort_unless(($claims['iss'] ?? '') === 'https://'.$host, 401);
        abort_unless(Cache::add('adesk:jwt:'.$claims['jti'], 1, $claims['exp'] - $now), 401);

        if (App::inDevelopment('adesk')) {
            $actorId = (int) $claims['user_id'];
            try {
                $actor = (new Client($account))->requestV4('GET', '/api/v4/users/'.$actorId);
            } catch (\Exception) {
                abort(403, 'Не удалось проверить права администратора amoCRM.');
            }
            abort_unless((int) ($actor['id'] ?? 0) === $actorId
                && ($actor['rights']['is_active'] ?? null) === true && ($actor['rights']['is_admin'] ?? null) === true,
                403, 'Виджет в разработке. Доступ только для администраторов amoCRM.');
        }

        return $setting;
    }
}
