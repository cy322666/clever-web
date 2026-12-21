<?php

namespace App\Services\Workflows;

use App\Models\Core\Account;
use App\Services\Integrations\AmoCrmDigitalPipelineToken;

final class WorkflowDigitalPipelineToken
{
    public function issue(Account $account, int $workflowId): string
    {
        return AmoCrmDigitalPipelineToken::forTarget($account, 'workflows.digital-pipeline.v1', $workflowId);
    }

    public function matches(Account $account, int $workflowId, string $token): bool
    {
        return hash_equals($this->issue($account, $workflowId), $token);
    }
}
