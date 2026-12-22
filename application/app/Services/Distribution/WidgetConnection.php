<?php

namespace App\Services\Distribution;

use App\Models\Core\Account;
use App\Models\User;
use App\Services\Integrations\AmoCrmOwnershipGuard;
use App\Services\Integrations\AmoCrmWidgetInstallationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

final class WidgetConnection
{
    public static function connect(User $user, string $code, string $subdomain, string $zone): Account
    {
        abort_unless(in_array($zone, ['ru', 'com'], true), 422, 'Неизвестный домен amoCRM.');
        try {
            $grant = app(AmoCrmWidgetInstallationService::class)->exchangeAccountGrant(
                $code, $subdomain.'.amocrm.'.$zone, 'distribution',
            );
        } catch (Throwable $e) {
            Log::warning('distribution.oauth.exchange_failed', ['user_id' => $user->id, 'exception' => $e::class]);
            abort(422, 'Не удалось подтвердить аккаунт amoCRM. Подключите распределение ещё раз.');
        }

        $id = $grant['account']['id'] ?? null;
        $domain = $grant['account']['subdomain'] ?? null;
        abort_unless(is_int($id) && $id > 0 && is_string($domain) && strcasecmp($domain, $subdomain) === 0,
            422, 'amoCRM не подтвердила ID и домен аккаунта.');

        // Never exchange a one-time code inside a retriable database transaction.
        return app(AmoCrmOwnershipGuard::class)->transaction($subdomain, $zone, $id, function () use ($user, $grant, $id, $subdomain, $zone) {
            $account = $user->accounts()->lockForUpdate()->firstOrNew(['widget' => 'distribution']);
            abort_if($account->amo_account_id !== null && $account->amo_account_id !== $id,
                409, 'Распределение уже подключено к другому аккаунту amoCRM.');

            $token = $grant['token'];
            $account->forceFill($grant['oauth'] + [
                'subdomain' => $subdomain, 'zone' => $zone, 'amo_account_id' => $id,
                'access_token' => $token['access_token'], 'refresh_token' => $token['refresh_token'],
                'expires_in' => (int) ($token['expires_in'] ?? 86400), 'created_at' => (int) ($token['created_at'] ?? time()),
                'active' => true, 'code' => null,
            ])->save();

            return $account;
        });
    }

    public static function forAmoAccount(int $amoAccountId): ?Account
    {
        $accounts = Account::query()
            ->where('amo_account_id', $amoAccountId)
            ->where('active', true)->whereNotNull('refresh_token')->where('refresh_token', '<>', '')
            ->where(function (Builder $query): void {
                $query->whereNull('widget')->orWhereIn('widget', [Account::DEFAULT_WIDGET, 'distribution']);
                $sharedClient = (string) config('services.amocrm.client_id');
                if ($sharedClient !== '') {
                    $query->orWhere(fn (Builder $shared) => $shared->where('client_id', $sharedClient)
                        ->whereNotIn('widget', Account::dedicatedConnectorWidgets()));
                }
            })
            ->whereHas('user', fn (Builder $query) => $query->where('active', true))
            ->orderByRaw("CASE WHEN widget = 'distribution' THEN 0 WHEN widget = ? OR widget IS NULL THEN 1 ELSE 2 END", [Account::DEFAULT_WIDGET])
            ->latest('id')->get();

        return $accounts->pluck('user_id')->unique()->count() === 1 ? $accounts->first() : null;
    }
}
