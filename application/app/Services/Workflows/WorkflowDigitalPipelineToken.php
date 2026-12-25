<?php

namespace App\Services\Workflows;

use App\Models\Core\Account;
use App\Services\Integrations\AmoCrmDigitalPipelineToken;

final class WorkflowDigitalPipelineToken
{
    public function issue(Account $account, int $workflowId, string $entity = 'lead'): string
    {
        $scope = match ($entity) {
            'lead' => 'workflows.digital-pipeline.v1',
            'customer' => 'workflows.digital-pipeline.customer.v1',
            'both' => 'workflows.digital-pipeline.both.v1',
        };

        return AmoCrmDigitalPipelineToken::forTarget($account, $scope, $workflowId);
    }

    public function matches(Account $account, int $workflowId, string $token, string $entity = 'lead'): bool
    {
        return hash_equals($this->issue($account, $workflowId, $entity), $token);
    }
}
