<?php

namespace App\Services\Workflows;

use App\Models\amoCRM\Staff;
use App\Models\Workflows\Workflow;
use Leek\FilamentWorkflows\Context\WorkflowContext;

final readonly class WorkflowConditionSelection
{
    private function __construct(
        private string $kind,
        private bool $negative,
        private array $ids,
        private array $groups,
        private ?string $pipeline,
        private mixed $dealPipeline,
    ) {}

    /** Manual conditions continue to use their original operator and right value. */
    public static function fromCondition(array $condition): ?self
    {
        $selection = $condition['selection'] ?? null;
        $operator = $condition['operator'] ?? 'equals';
        if (!is_array($selection) || !in_array($selection['kind'] ?? null, ['stage', 'pipeline', 'owner'], true)
            || !in_array($operator, ['equals', 'not_equals', 'in', 'not_in'], true)) {
            return null;
        }

        return new self(
            $selection['kind'],
            in_array($operator, ['not_equals', 'not_in'], true),
            self::ids($selection['ids'] ?? []),
            $selection['kind'] === 'owner' ? self::ids($selection['group_ids'] ?? []) : [],
            self::id($selection['pipeline_id'] ?? null),
            $selection['deal_pipeline_id'] ?? null,
        );
    }

    public function matches(mixed $value, ?WorkflowContext $context): bool
    {
        $id = self::id($value);
        if ($id === null || (!$this->ids && !$this->groups)) return false;

        if ($this->kind === 'stage') {
            // Final statuses (142, 143) are shared by different pipelines.
            $actual = $context ? $context->resolve($this->dealPipeline) : $this->dealPipeline;
            if ($this->pipeline === null || self::id($actual) !== $this->pipeline) return false;
        }

        $matches = in_array($id, $this->ids, true);
        if (!$matches && $this->groups) {
            $person = self::staff($id, $context);
            // Missing identity or stale directory must not pass a negative check either.
            if (!$person) return false;
            $matches = in_array(self::id($person->group_id), $this->groups, true);
        }

        return $this->negative ? !$matches : $matches;
    }

    public function describe(): string
    {
        $labels = $this->ids;
        foreach ($this->groups as $group) $labels[] = 'отдел #'.$group;
        if ($this->kind === 'stage' && $this->pipeline) $labels[] = 'воронка #'.$this->pipeline;
        return implode(', ', $labels);
    }

    private static function staff(string $staffId, ?WorkflowContext $context): ?Staff
    {
        if ($context?->getWorkflowId()) {
            $owner = Workflow::query()->select('user_id')->whereKey($context->getWorkflowId());
        } elseif ($context && !$context->getWorkflowRunId() && in_array($context->getTriggerSource(), ['debug', 'test'], true)) {
            // The editor supplies the authenticated user for an unsaved workflow.
            $owner = WorkflowAdminAccess::tenantId() ?: $context->getTriggeredBy();
        } else {
            return null;
        }

        return $owner ? Staff::query()->where('user_id', $owner)->where('staff_id', $staffId)
            ->where('active', true)->first(['group_id']) : null;
    }

    private static function id(mixed $value): ?string
    {
        if (!is_int($value) && !is_string($value)) return null;
        $id = trim((string) $value);
        return preg_match('/^[1-9][0-9]*$/D', $id) ? $id : null;
    }

    /** @return list<string> */
    private static function ids(mixed $values): array
    {
        return is_array($values) ? array_values(array_filter(array_map(self::id(...), $values))) : [];
    }
}
