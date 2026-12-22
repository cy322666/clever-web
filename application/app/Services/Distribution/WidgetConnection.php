<?php

namespace App\Services\Distribution;

use App\Models\Core\Account;
use Illuminate\Database\Eloquent\Builder;

final class WidgetConnection
{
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
