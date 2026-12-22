<?php

namespace App\Services\Integrations;

use App\Models\Core\Account;
use LogicException;

final class AmoCrmDigitalPipelineToken
{
    public static function forTarget(Account $account, string $scopeName, int|string $target): string
    {
        $key = config('app.key');
        if (!is_string($key) || $key === '') {
            throw new LogicException('The application key must be configured.');
        }

        $scope = [
            $scopeName,
            (int) $account->getKey(),
            (int) $account->user_id,
            (int) $account->amo_account_id,
            strtolower(trim((string) $account->subdomain)),
            strtolower(trim((string) ($account->zone ?: 'ru'))),
            (string) $account->client_id,
            $target,
        ];

        return hash_hmac('sha256', json_encode($scope, JSON_THROW_ON_ERROR), $key);
    }
}
