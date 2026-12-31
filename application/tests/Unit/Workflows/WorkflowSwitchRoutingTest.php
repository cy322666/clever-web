<?php

namespace Tests\Unit\Workflows;

use App\Models\User;
use App\Models\Workflows\Workflow;
use App\Models\Workflows\WorkflowRun;
use App\Services\Workflows\{WorkflowBrowserDocument, WorkflowCanvasGraph, WorkflowExecutionGraph, WorkflowGraph, WorkflowTransfer};
use App\Workflows\Context\WorkflowContext;
use App\Workflows\Engine\{WorkflowDebugger, WorkflowExecutor, WorkflowTestRunner};
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Support\WorkflowBrowserDatabase;
use Tests\Support\WorkflowCanvasFixture;
use Tests\TestCase;

class WorkflowSwitchRoutingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        WorkflowBrowserDatabase::prepare();
        $this->actingAs(User::findOrFail(1));
        Http::preventStrayRequests();
    }

    private function edge(string $from, string $port, string $to): array
    {
        return ['sourceId' => $from === 'trigger' ? $from : 'action:'.$from, 'sourcePort' => $port, 'targetId' => 'action:'.$to];
    }

    private function definition(): array
    {
        $step = fn ($id) => ['id' => $id, 'name' => $id, 'type' => 'workflow_delay', 'config' => ['seconds' => 0]];
        return ['version' => 2, 'trigger' => ['type' => 'manual', 'config' => []], 'actions' => [
            ['id' => 'route', 'type' => 'workflow_switch', 'config' => ['conditions' => [
                ['id' => 'case_a', 'label' => 'Первая', 'left' => '{{ $json.status }}', 'operator' => 'equals', 'right' => '10'],
                ['id' => 'case_b', 'label' => 'Вторая', 'left' => '{{ $json.status }}', 'operator' => 'in', 'right' => '10,20'],
            ]]],
            $step('a'), $step('b'), $step('other'),
        ], 'connections' => [
            $this->edge('trigger', 'output', 'route'), $this->edge('route', 'case_a', 'a'),
            $this->edge('route', 'case_b', 'b'), $this->edge('route', 'fallback', 'other'),
        ]];
    }

    private function debug(array $definition, array $input): array
    {
        $debugger = app(WorkflowDebugger::class);
        $session = $debugger->start($definition, $input, null, null);
        while ($session['status'] === 'ready') $session = $debugger->advance($session);
        return $session['results'];
    }

    public function test_preview_debug_and_history_use_the_same_first_matching_port(): void
    {
        $definition = $this->definition();
        foreach ([[10, 'a', 'case_a', 'Первая'], [20, 'b', 'case_b', 'Вторая'], [99, 'other', 'fallback', 'Иначе']] as [$status, $id, $port, $label]) {
            $preview = app(WorkflowTestRunner::class)->test($definition, compact('status'));
            $debug = $this->debug($definition, compact('status'));
            foreach ([$preview['steps'], $debug] as $results) {
                $this->assertSame(['route', $id], array_column($results, 'id'));
                $this->assertSame(['port' => $port, 'label' => $label], $results[0]['output']);
            }
            $graph = WorkflowExecutionGraph::build($definition, $debug);
            $this->assertSame('Ветка «'.$label.'»', $graph['results'][0]['display_output']);
            $active = array_filter($graph['edges'], fn ($edge) => $edge['sourceId'] === 'action:route' && $edge['active']);
            $this->assertSame([$port], array_column($active, 'sourcePort'));
        }
    }

    public function test_runtime_skips_unreached_expressions_and_never_routes_errors_to_fallback(): void
    {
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
        foreach ([[10, 'a', 'case_a'], [20, 'b', 'case_b'], [99, 'other', 'fallback'], [30, null, null]] as [$status, $next, $port]) {
            $definition = $this->definition();
            if (in_array($status, [10, 30], true)) {
                $definition['actions'][0]['config']['conditions'][1]['left'] = '{{ $json.missing }}';
            }
            $workflow = (new Workflow)->forceFill(['user_id' => 1, 'name' => 'Switch', 'is_active' => false,
                'failure_strategy' => 'stop', 'definition' => $definition]);
            $workflow->save();
            $context = (new WorkflowContext)->setTriggerData(compact('status'));
            $run = (new WorkflowRun)->forceFill(['workflow_id' => $workflow->id, 'user_id' => 1,
                'status' => 'pending', 'trigger_source' => 'manual', 'context_data' => $context->toArray()]);
            $run->save();
            $result = app(WorkflowExecutor::class)->execute($run)->fresh(['steps']);
            $this->assertSame($next ? 'completed' : 'failed', $result->status->value, $result->error_message ?? '');
            $expected = $next ? ['route', $next] : ['route'];
            $this->assertSame($expected, $result->steps->sortBy('id')->pluck('step_id')->all());
            $this->assertSame($expected, array_column($this->debug($definition, compact('status')), 'id'));
            $graph = WorkflowExecutionGraph::fromRun($result);
            $active = array_filter($graph['edges'], fn ($edge) => $edge['sourceId'] === 'action:route' && $edge['active']);
            $this->assertSame($port ? [$port] : [], array_column($active, 'sourcePort'));
            if (!$next) $this->assertStringContainsString('$json.missing', $result->error_message);
            if ($port) {
                $result->context_data = null;
                $history = WorkflowExecutionGraph::fromRun($result);
                $this->assertTrue($history['historical_fallback']);
                $this->assertSame($port, $history['edges'][1]['sourcePort']);
                $this->assertContains($port, WorkflowGraph::ports($history['definition']['actions'][0]));
            }
        }
        Http::assertNothingSent();
    }

    public function test_disabled_switch_uses_fallback_and_an_unconnected_match_stops(): void
    {
        $definition = $this->definition();
        unset($definition['connections'][1]);
        $this->assertSame(['route'], array_column($this->debug($definition, ['status' => 10]), 'id'));
        $placeholders = array_filter(WorkflowCanvasGraph::edges($definition['actions'], $definition['connections']),
            fn ($edge) => $edge['sourceId'] === 'action:route' && $edge['targetId'] === null && !isset($edge['branch']));
        $this->assertSame(['case_a'], array_column($placeholders, 'sourcePort'));
        $definition['actions'][0]['disabled'] = true;
        $results = $this->debug($definition, ['status' => 10]);
        $this->assertSame(['route', 'other'], array_column($results, 'id'));
        $this->assertSame('skipped', $results[0]['status']);
    }

    public function test_loop_recomputes_a_separate_branch_for_every_item(): void
    {
        $definition = $this->definition();
        $items = [['status' => 10], ['status' => 20], ['status' => 99]];
        $definition['actions'][] = ['id' => 'loop', 'type' => 'workflow_loop', 'config' => ['items' => $items, 'mode' => 'all']];
        $definition['connections'][0] = $this->edge('trigger', 'output', 'loop');
        $definition['connections'][] = $this->edge('loop', 'each', 'route');
        foreach (['a', 'b', 'other'] as $id) $definition['connections'][] = $this->edge($id, 'output', 'loop');
        $preview = app(WorkflowTestRunner::class)->test($definition);
        $this->assertSame(['loop', 'route', 'a', 'route', 'b', 'route', 'other'], array_column($preview['steps'], 'id'));
    }

    public function test_reordering_keeps_connections_and_manual_bends_during_save_and_transfer(): void
    {
        $definition = $this->definition();
        $rules = &$definition['actions'][0]['config']['conditions'];
        $rules = array_reverse($rules);
        $key = json_encode(['action:route', 'case_b', 'action:b']);
        $definition['canvas_edge_routes'][$key] = ['kind' => 'curve', 'x' => 10, 'y' => 20];
        $document = app(WorkflowBrowserDocument::class)->document();
        $document['definition'] = WorkflowTransfer::decode(WorkflowTransfer::encode('Switch', $definition))['definition'];
        $response = $this->postJson('/workflow-editor/document', ['document' => $document, 'version' => null])->assertOk();
        $saved = Workflow::findOrFail($response->json('document.id'))->definition;
        $this->assertSame($rules, $saved['actions'][0]['config']['conditions']);
        $this->assertSame($definition['connections'], $saved['connections']);
        $this->assertEquals($definition['canvas_edge_routes'], $saved['canvas_edge_routes']);
        $this->assertSame(['route', 'b'], array_column($this->debug($saved, ['status' => 10]), 'id'));
    }

    public function test_wrong_ports_and_missing_graph_are_rejected(): void
    {
        foreach (['case_b', 'fallback', 'case_unknown', 'missing_graph'] as $id) {
            $definition = $this->definition();
            if ($id === 'missing_graph') unset($definition['connections']);
            else $definition['actions'][0]['config']['conditions'][0]['id'] = $id;
            try {
                WorkflowGraph::ordered($definition);
                $this->fail('Invalid switch graph accepted: '.$id);
            } catch (\InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
        $preview = app(WorkflowTestRunner::class)->test($definition);
        $this->assertFalse($preview['success']);
        $this->assertSame([], $preview['steps']);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Switch');
        $this->debug($definition, []);
    }

    public function test_inserting_into_an_edge_preserves_its_target_only_on_the_first_port(): void
    {
        $page = Livewire::test(WorkflowCanvasFixture::class)
            ->call('openAddActionOnConnection', 'action:condition', 'no', 'action:note')
            ->call('selectActionType', 'workflow_switch');
        $definition = $page->get('definition');
        $id = 'action:'.$definition['actions'][1]['id'];
        $this->assertSame([$id], WorkflowGraph::targets($definition['connections'], 'action:condition', 'no'));
        $this->assertSame(['action:note'], WorkflowGraph::targets($definition['connections'], $id, 'case_1'));
        $this->assertSame([], WorkflowGraph::targets($definition['connections'], $id, 'case_2'));
        $this->assertSame([], WorkflowGraph::targets($definition['connections'], $id, 'fallback'));
    }

    public function test_removing_a_branch_in_the_inspector_only_disconnects_that_port(): void
    {
        $definition = $this->definition();
        $key = json_encode(['action:route', 'case_a', 'action:a']);
        $definition['canvas_edge_routes'][$key] = ['kind' => 'curve', 'x' => 20, 'y' => 40];
        $page = Livewire::test(WorkflowCanvasFixture::class, ['definition' => $definition, 'workflowActions' => $definition['actions']])
            ->call('openWorkflowActionEditor', 'route');
        $rules = $page->get('mountedActions.0.data.conditions');
        unset($rules[array_key_first($rules)]);
        $page->set('mountedActions.0.data.conditions', $rules)->call('callMountedAction')->assertHasNoErrors();
        $saved = $page->get('definition');
        unset($definition['connections'][1]);
        $this->assertSame(array_values($definition['connections']), $saved['connections']);
        $this->assertArrayNotHasKey($key, $saved['canvas_edge_routes']);
        $this->assertCount(4, WorkflowGraph::ordered($saved));
    }
}
