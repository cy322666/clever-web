<?php

namespace App\Models\Workflows;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Leek\FilamentWorkflows\Models\WorkflowRun as BaseWorkflowRun;
use Leek\FilamentWorkflows\Models\WorkflowRunStep;

class WorkflowRun extends BaseWorkflowRun
{
    protected function casts(): array
    {
        $casts = parent::casts();
        unset($casts['started_at'], $casts['completed_at']);

        return $casts;
    }

    protected function startedAt(): Attribute
    {
        return $this->executionTimestamp();
    }

    protected function completedAt(): Attribute
    {
        return $this->executionTimestamp();
    }

    private function executionTimestamp(): Attribute
    {
        return Attribute::make(
            get: fn ($value) => $value === null ? null : $this->asDateTime($value),
            set: fn ($value) => $value === null ? null : $this->asDateTime($value)->format('Y-m-d H:i:s.u'),
        )->withoutObjectCaching();
    }

    public function setContextDataAttribute(?array $context): void
    {
        if ($context !== null) {
            $saved = $this->fromJson($this->attributes['context_data'] ?? null)['variables'] ?? [];

            if ((int) ($saved['_snapshot_workflow_id'] ?? 0) === (int) $this->workflow_id
                && is_array($saved['_definition_snapshot'] ?? null)) {
                // Trigger handlers add their input after creation without replacing the queued definition.
                $context['variables'] = array_replace(
                    $context['variables'] ?? [],
                    array_intersect_key($saved, array_fill_keys([
                        '_snapshot_workflow_id', '_definition_snapshot', '_node_names', '_snapshot_failure_strategy',
                    ], true)),
                );
            }
        }

        $this->attributes['context_data'] = $context === null ? null : $this->castAttributeAsJson('context_data', $context);
    }

    public function entityLinks(): HasMany
    {
        return $this->hasMany(WorkflowRunEntity::class, 'workflow_run_id');
    }

    public function latestStep(): HasOne
    {
        /** @var class-string<WorkflowRunStep> $modelClass */
        $modelClass = config('filament-workflows.models.workflow_run_step', WorkflowRunStep::class);

        return $this->hasOne($modelClass, 'workflow_run_id')->latestOfMany();
    }

    protected static function getCurrentTenantId(): int|string|null
    {
        //архив
//        return \App\Services\Workflows\WorkflowAdminAccess::tenantId();
        return \App\Services\Workflows\WorkflowAdminAccess::tenantId();
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'user_id');
    }
}
