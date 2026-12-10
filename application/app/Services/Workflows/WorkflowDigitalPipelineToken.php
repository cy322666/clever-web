<?php

namespace App\Services\Workflows;

use App\Models\Core\Account;
use LogicException;

final class WorkflowDigitalPipelineToken
{
    public function issue(Account $account, int $workflowId): string
    {
        $key = config('app.key');
        if (!is_string($key) || $key === '') {
            throw new LogicException('The application key must be configured.');
        }

        $scope = [
            'workflows.digital-pipeline.v1',
            (int) $account->getKey(),
            (int) $account->user_id,
            (int) $account->amo_account_id,
            strtolower(trim((string) $account->subdomain)),
            strtolower(trim((string) ($account->zone ?: 'ru'))),
            (string) $account->client_id,
            $workflowId,
        ];

        return hash_hmac('sha256', json_encode($scope, JSON_THROW_ON_ERROR), $key);
    }

    public function matches(Account $account, int $workflowId, string $token): bool
    {
        return hash_equals($this->issue($account, $workflowId), $token);
    }
}
