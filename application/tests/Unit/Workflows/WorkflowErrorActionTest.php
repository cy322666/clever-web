<?php

namespace Tests\Unit\Workflows;

use App\Models\Workflows\Workflow;
use App\Models\Workflows\WorkflowRun;
use App\Services\Workflows\WorkflowCanvasGraph;
use App\Services\Workflows\WorkflowDefinitionValidator;
use App\Services\Workflows\WorkflowGraph;
use App\Services\Workflows\WorkflowRunFailure;
use App\Workflows\Actions\WorkflowErrorAction;
use App\Workflows\Engine\WorkflowDebugger;
use App\Workflows\Engine\WorkflowExecutor;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Leek\FilamentWorkflows\Enums\StepStatus;
use Leek\FilamentWorkflows\Exceptions\NonRetryableWorkflowException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\WorkflowCanvasFixture;
use Tests\Support\WorkflowListDatabase;
use Tests\TestCase;

class WorkflowErrorActionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        WorkflowListDatabase::prepare();
        Http::preventStrayRequests();
        Schema::table('workflow_runs', function ($table): void {
            $table->string('ulid')->nullable();
            $table->string('trigger_source')->default('manual');
            $table->integer('current_step_index')->default(0);
            $table->text('context_data')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
        });
        (require database_path('migrations/2026_06_09_160734_create_workflow_run_steps_table.php'))->up();
    }

    public static function failureStrategies(): array
    {
        return [['stop'], ['continue']];
    }

    #[DataProvider('failureStrategies')]
    public function test_reaching_error_fails_the_persisted_run_and_stops_remaining_work(string $strategy): void
    {
        $message = "Контакт не найден.\nПроверьте ID.";
        $definition = ['trigger' => ['type' => 'manual'], 'actions' => [
            $this->variable('before'), $this->error($message), $this->variable('after'),
        ], 'connections' => [
            $this->edge('trigger', 'output', 'action:before'),
            $this->edge('action:before', 'output', 'action:error'),
            $this->edge('action:before', 'output', 'action:after'),
        ]];
        $run = $this->pendingRun($definition, $strategy);
        $executor = app(WorkflowExecutor::class);
        $result = $executor->execute($run);

        $this->assertSame('failed', $result->status->value);
        $this->assertSame($message, $result->error_message);
        $this->assertNotNull($result->completed_at);
        $this->assertInstanceOf(NonRetryableWorkflowException::class, $executor->getLastException());
        $steps = $result->steps()->orderBy('id')->get();
        $this->assertSame(['before', 'error'], $steps->pluck('step_id')->all());
        $this->assertSame(StepStatus::COMPLETED, $steps[0]->status);
        $this->assertSame(StepStatus::FAILED, $steps[1]->status);
        $this->assertSame($message, $steps[1]->error_message);
        $this->assertSame($message, WorkflowRunFailure::message($result->load('steps')));
        $this->assertSame('failed', $executor->execute($result)->status->value);
        $this->assertSame(2, $result->steps()->count());
        Http::assertNothingSent();
    }

    public function test_an_error_in_an_unselected_branch_does_not_fail_the_run(): void
    {
        $definition = ['trigger' => ['type' => 'manual'], 'actions' => [
            ['id' => 'if', 'type' => 'control-condition', 'config' => [
                'conditions' => [['left' => '1', 'operator' => 'equals', 'right' => '2']],
                'has_true_branch' => true, 'has_false_branch' => true,
            ]], $this->error(), $this->variable('safe'),
        ], 'connections' => [
            $this->edge('trigger', 'output', 'action:if'),
            $this->edge('action:if', 'yes', 'action:error'),
            $this->edge('action:if', 'no', 'action:safe'),
        ]];
        $result = app(WorkflowExecutor::class)->execute($this->pendingRun($definition));

        $this->assertSame('completed', $result->status->value);
        $this->assertNull($result->error_message);
        $this->assertSame(['if', 'safe'], $result->steps()->orderBy('id')->pluck('step_id')->all());
    }

    public function test_error_inside_loop_fails_the_run_before_done_and_further_iterations(): void
    {
        $definition = ['trigger' => ['type' => 'manual'], 'actions' => [
            ['id' => 'loop', 'type' => 'workflow_loop', 'config' => ['items' => '[1,2]', 'mode' => 'all']],
            $this->error(), $this->variable('after'),
        ], 'connections' => [
            $this->edge('trigger', 'output', 'action:loop'),
            $this->edge('action:loop', 'each', 'action:error'),
            $this->edge('action:loop', 'done', 'action:after'),
        ]];
        $result = app(WorkflowExecutor::class)->execute($this->pendingRun($definition));

        $this->assertSame('failed', $result->status->value);
        $this->assertSame('Остановлено пользователем.', $result->error_message);
        $this->assertSame(['workflow_loop', 'workflow_error'], $result->steps()->orderBy('id')->pluck('action_type')->all());
    }

    public function test_legacy_branch_ends_at_error_without_a_canvas_continuation(): void
    {
        $definition = ['trigger' => ['type' => 'manual'], 'actions' => [$this->variable('before'), $this->error()]];
        $this->assertSame([], WorkflowDefinitionValidator::issues($definition));
        $this->assertSame([], array_values(array_filter(WorkflowCanvasGraph::edges($definition['actions']),
            fn ($edge) => $edge['sourceId'] === 'action:error')));
        $this->assertSame('failed', app(WorkflowExecutor::class)->execute($this->pendingRun($definition))->status->value);

        $definition['actions'][] = $this->variable('after');
        $this->assertSame(['Нода «Ошибка» должна быть последней в ветке.'], WorkflowDefinitionValidator::issues($definition));
    }

    public function test_explicit_outgoing_links_from_error_are_rejected(): void
    {
        $definition = ['trigger' => ['type' => 'manual'], 'actions' => [$this->error(), $this->variable('after')],
            'connections' => [$this->edge('action:error', 'output', 'action:after')]];
        $this->assertSame(['После ноды «Ошибка» нельзя добавлять продолжение.'], WorkflowDefinitionValidator::issues($definition));
    }

    public function test_catalogue_adds_a_terminal_node_with_only_its_message_field(): void
    {
        $page = Livewire::test(WorkflowCanvasFixture::class)
            ->assertSeeHtml('<strong>Ошибка</strong>')
            ->call('openAddActionOnConnection', 'action:task', 'output', null)
            ->call('selectActionType', 'workflow_error');
        $actions = $page->get('workflowActions');
        $error = end($actions);
        $this->assertSame('workflow_error', $error['type']);
        $page->call('openWorkflowActionEditor', $error['id'])
            ->assertSee('Текст ошибки')
            ->set('mountedActions.0.data.message', 'Контакт не найден.')
            ->call('callMountedAction')->assertHasNoErrors();
        $nodes = WorkflowGraph::nodes($page->get('workflowActions'));
        $this->assertSame(['message' => 'Контакт не найден.'], $nodes['action:'.$error['id']]['step']['config']);
        $this->assertSame([], WorkflowGraph::ports($error));
        foreach ([false, true] as $readOnly) {
            $html = Blade::render('<x-filament-workflows::workflows.action-card :action="$action" :read-only="$readOnly"/>', ['action' => $error, 'readOnly' => $readOnly]);
            $this->assertStringContainsString('workflow-node-port--input', $html);
            $this->assertStringNotContainsString('workflow-node-port--output', $html);
            $this->assertStringContainsString('data-node-tone="error"', $html);
        }
    }

    public function test_inserting_error_in_an_existing_connection_keeps_the_original_graph(): void
    {
        $page = Livewire::test(WorkflowCanvasFixture::class);
        $before = $page->get('workflowActions');
        $page->call('openAddActionOnConnection', 'action:condition', 'yes', 'action:task')
            ->call('selectActionType', 'workflow_error');
        $this->assertSame($before, $page->get('workflowActions'));
    }

    public function test_message_is_required_and_manual_preview_reports_the_same_error(): void
    {
        $this->assertSame(['Укажите текст ошибки.'], WorkflowDefinitionValidator::configIssues('workflow_error', ['message' => '  ']));
        $this->assertSame(['Текст ошибки должен быть строкой.'], WorkflowDefinitionValidator::configIssues('workflow_error', ['message' => ['bad']]));
        $schema = WorkflowErrorAction::workflowConfigSchema();
        $this->assertCount(1, $schema);
        $this->assertSame('message', $schema[0]->getName());
        $session = app(WorkflowDebugger::class)->executeNode($this->error('Причина: {{ $json.reason }}'), [], ['reason' => 'нет контакта'], null, null);
        $this->assertSame('failed', $session['status']);
        $this->assertSame('Причина: нет контакта', $session['error']);
    }

    private function pendingRun(array $definition, string $strategy = 'stop'): WorkflowRun
    {
        $workflow = (new Workflow)->forceFill(['user_id' => 1, 'name' => 'Ошибка', 'is_active' => false,
            'failure_strategy' => $strategy, 'definition' => $definition]);
        $workflow->save();
        $run = (new WorkflowRun)->forceFill(['workflow_id' => $workflow->id, 'user_id' => 1, 'status' => 'pending', 'trigger_source' => 'manual']);
        $run->save();
        return $run;
    }

    private function error(string $message = 'Остановлено пользователем.'): array
    {
        return ['id' => 'error', 'type' => 'workflow_error', 'config' => ['message' => $message]];
    }

    private function variable(string $id): array
    {
        return ['id' => $id, 'type' => 'workflow_set_variable', 'config' => ['assignments' => [['name' => $id, 'value' => 123]]]];
    }

    private function edge(string $sourceId, string $sourcePort, string $targetId): array
    {
        return compact('sourceId', 'sourcePort', 'targetId');
    }
}
