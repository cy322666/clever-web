<?php

namespace Tests\Unit\Workflows;

use App\Filament\WorkflowBuilder\Resources\WorkflowResource;
use App\Models\User;
use App\Models\Workflows\Workflow;
use Illuminate\Support\Facades\DB;
use Leek\FilamentWorkflows\Enums\RunStatus;
use Tests\Support\WorkflowListDatabase;
use Tests\TestCase;

class WorkflowDuplicationTest extends TestCase
{
    public function test_duplicating_a_workflow_from_the_list_does_not_persist_run_counts(): void
    {
        WorkflowListDatabase::prepare();
        $this->actingAs(User::findOrFail(1));

        $original = new Workflow;
        $original->forceFill([
            'name' => 'Test workflow',
            'user_id' => 1,
            'is_active' => true,
            'trigger_type' => 'manual',
            'definition' => ['trigger' => ['type' => 'manual'], 'actions' => []],
        ])->saveQuietly();

        DB::table('workflow_runs')->insert([
            ['user_id' => 1, 'workflow_id' => $original->id, 'status' => RunStatus::PENDING->value],
            ['user_id' => 1, 'workflow_id' => $original->id, 'status' => RunStatus::COMPLETED->value],
        ]);

        $record = WorkflowResource::getEloquentQuery()->findOrFail($original->id);
        $this->assertSame(2, (int) $record->runs_count);
        $this->assertSame(1, (int) $record->queued_runs_count);

        $copy = WorkflowResource::duplicateWorkflow($record);

        $this->assertNotSame($original->id, $copy->id);
        $this->assertSame($original->user_id, $copy->user_id);
        $this->assertSame($original->definition, $copy->definition);
        $this->assertFalse($copy->is_active);
        $this->assertTrue($original->fresh()->is_active);
        $this->assertDatabaseCount('workflow_runs', 2);
        $this->assertDatabaseMissing('workflow_runs', ['workflow_id' => $copy->id]);
    }
}
