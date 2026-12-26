<?php

namespace Tests\Unit\Workflows;

use App\Models\Core\Account;
use App\Models\Workflows\Workflow;
use App\Models\Workflows\WorkflowRun;
use App\Services\Billing\WidgetSubscriptionAccessService;
use App\Services\Workflows\WorkflowGenericWebhookService;
use App\Services\Workflows\WorkflowManualAmoCrmRunService;
use App\Workflows\FailureStrategies;
use App\Workflows\Triggers\GenericWebhookTrigger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Leek\FilamentWorkflows\Engine\WorkflowExecutor;
use Leek\FilamentWorkflows\Enums\RunStatus;
use Leek\FilamentWorkflows\Jobs\ExecuteWorkflowJob;
use Tests\Support\WorkflowListDatabase;
use Tests\TestCase;

class WorkflowQueuedDefinitionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        WorkflowListDatabase::prepare();
        Schema::drop('workflow_runs');
        (require database_path('migrations/2026_06_09_160733_create_workflow_runs_table.php'))->up();
        (require database_path('migrations/2026_06_09_160734_create_workflow_run_steps_table.php'))->up();
        $access = $this->createMock(WidgetSubscriptionAccessService::class);
        $access->method('canUse')->with(1, 'workflows')->willReturn(true);
        $this->app->instance(WidgetSubscriptionAccessService::class, $access);
        Http::preventStrayRequests();
        Bus::fake([ExecuteWorkflowJob::class]);
    }

    private function definition(string $value): array
    {
        return ['trigger' => ['type' => 'manual'], 'actions' => [[
            'id' => 'set-version',
            'type' => 'workflow_set_variable',
            'config' => ['assignments' => [['name' => 'version', 'value' => $value]]],
        ]]];
    }

    private function workflow(): Workflow
    {
        $workflow = (new Workflow)->forceFill([
            'user_id' => 1, 'name' => 'Original', 'trigger_type' => 'manual', 'is_active' => true,
            'definition' => $this->definition('queued'), 'failure_strategy' => FailureStrategies::STOP,
        ]);
        $workflow->saveQuietly();

        return $workflow;
    }

    public function test_queued_job_executes_original_definition_after_live_workflow_changes(): void
    {
        $workflow = $this->workflow();
        $account = (new Account)->forceFill(['id' => 1, 'user_id' => 1, 'subdomain' => 'test', 'zone' => 'ru']);
        $result = app(WorkflowManualAmoCrmRunService::class)->startForLead($workflow, $account, 17);
        Bus::assertDispatched(ExecuteWorkflowJob::class, fn ($job) => $job->workflowRunId === $result['run_id']);

        $queued = WorkflowRun::findOrFail($result['run_id']);
        $this->assertSame($workflow->definition, data_get($queued->context_data, 'variables._definition_snapshot'));
        $this->assertSame(17, data_get($queued->context_data, 'trigger_data.lead.id'));
        $workflow->forceFill(['definition' => $this->definition('edited'), 'failure_strategy' => FailureStrategies::CONTINUE])->saveQuietly();

        (new ExecuteWorkflowJob($queued->id))->handle(app(WorkflowExecutor::class));

        $queued->refresh();
        $this->assertSame(RunStatus::COMPLETED, $queued->status);
        $this->assertSame('queued', data_get($queued->context_data, 'step_outputs.set-version.version'));
        $this->assertSame(FailureStrategies::STOP, data_get($queued->context_data, 'variables._snapshot_failure_strategy'));
        $this->assertSame('edited', data_get($workflow->fresh()->definition, 'actions.0.config.assignments.0.value'));
    }

    public function test_a_legacy_queued_run_without_a_snapshot_still_executes(): void
    {
        $workflow = $this->workflow();
        $executor = app(WorkflowExecutor::class);
        $run = $executor->start($workflow);
        DB::table('workflow_runs')->where('id', $run->id)->update(['context_data' => null]);
        $workflow->forceFill(['definition' => $this->definition('legacy')])->saveQuietly();

        (new ExecuteWorkflowJob($run->id))->handle($executor);

        $run->refresh();
        $this->assertSame(RunStatus::COMPLETED, $run->status);
        $this->assertSame('legacy', data_get($run->context_data, 'step_outputs.set-version.version'));
    }

    public function test_webhook_input_does_not_replace_the_queued_snapshot(): void
    {
        $workflow = $this->workflow();
        $definition = $this->definition('webhook-original');
        $definition['trigger']['type'] = GenericWebhookTrigger::type();
        $workflow->forceFill(['definition' => $definition])->saveQuietly();
        $result = app(WorkflowGenericWebhookService::class)->handleIncomingWebhook(
            $workflow, Request::create('/webhook-test', 'POST', ['example' => 'kept']),
        );
        $run = WorkflowRun::findOrFail($result['run_id']);
        Bus::assertDispatched(ExecuteWorkflowJob::class, fn ($job) => $job->workflowRunId === $run->id);
        $this->assertSame('kept', data_get($run->context_data, 'trigger_data.body.example'));
        $this->assertSame($definition, data_get($run->context_data, 'variables._definition_snapshot'));
        $workflow->forceFill(['definition' => $this->definition('later')])->saveQuietly();

        (new ExecuteWorkflowJob($run->id))->handle(app(WorkflowExecutor::class));

        $run->refresh();
        $this->assertSame(RunStatus::COMPLETED, $run->status);
        $this->assertSame('webhook-original', data_get($run->context_data, 'step_outputs.set-version.version'));
    }
}
