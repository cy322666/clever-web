<?php

namespace Tests\Unit\Workflows;

use App\Models\User;
use App\Services\Workflows\WorkflowExecutionExplanation;
use App\Workflows\Actions\ControlConditionAction;
use App\Workflows\Context\WorkflowContext;
use App\Workflows\Engine\WorkflowDebugger;
use App\Workflows\Engine\WorkflowExecutor;
use App\Workflows\Engine\WorkflowTestRunner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Leek\FilamentWorkflows\Actions\ActionRegistry;
use Tests\Support\WorkflowBrowserDatabase;
use Tests\TestCase;

class WorkflowConditionSelectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        WorkflowBrowserDatabase::prepare();
        Http::preventStrayRequests();
        Schema::table('amocrm_staffs', function ($table) {
            if (!Schema::hasColumn('amocrm_staffs', 'group_id')) $table->integer('group_id')->nullable();
            if (!Schema::hasColumn('amocrm_staffs', 'group_name')) $table->string('group_name')->nullable();
        });
        DB::table('workflows')->insert(['id' => 11, 'user_id' => 1, 'name' => 'Поток', 'trigger_type' => 'manual']);
        DB::table('amocrm_staffs')->insert([
            ['user_id' => 1, 'staff_id' => 50, 'name' => 'Ира', 'group_id' => 7, 'active' => true],
            ['user_id' => 1, 'staff_id' => 51, 'name' => 'Иван', 'group_id' => 7, 'active' => false],
            ['user_id' => 2, 'staff_id' => 50, 'name' => 'Пётр', 'group_id' => 9, 'active' => true],
        ]);
    }

    private function step(string $left, string $operator, array $selection): array
    {
        $right = implode(', ', $selection['ids']);
        return ['id' => 'if', 'type' => 'control-condition', 'config' => [
            'conditions' => [compact('left', 'operator', 'right', 'selection')],
        ]];
    }

    private function execute(array $step, WorkflowContext $context): array
    {
        $executor = new class(app(ActionRegistry::class)) extends WorkflowExecutor {
            public function one(array $step, WorkflowContext $context): array
            {
                return $this->runActionStep($step, $context);
            }
        };
        $result = $executor->one($step, $context);
        $this->assertTrue($result['success'], $result['error'] ?? '');
        return $result['output'];
    }

    public function test_department_is_resolved_at_execution_for_the_workflow_owner_and_can_be_combined_with_staff_ids(): void
    {
        $step = $this->step('{{lead.responsible_user_id}}', 'in', ['kind' => 'owner', 'ids' => [], 'group_ids' => ['7']]);
        $input = ['lead' => ['responsible_user_id' => 50], 'user_id' => 2];
        $context = (new WorkflowContext($input))->setWorkflowId(11)->setTriggeredBy(2);
        $output = $this->execute($step, $context);
        $this->assertTrue($output['passed']);
        $explanation = WorkflowExecutionExplanation::forResult($step + ['status' => 'completed', 'output' => $output]);
        $this->assertSame('отдел #7', $explanation['details'][0]['expected']);
        DB::table('amocrm_staffs')->where('user_id', 1)->update(['group_id' => 8]);
        $this->assertFalse($this->execute($step, $context)['passed']);
        $step['config']['conditions'][0]['selection']['group_ids'] = [9];
        $this->assertFalse($this->execute($step, $context)['passed']);
        $step['config']['conditions'][0]['selection']['ids'] = ['50', '60'];
        $this->assertTrue($this->execute($step, $context)['passed']);
        Http::assertNothingSent();
    }

    public function test_editor_and_test_run_support_department_without_trusting_trigger_data(): void
    {
        $step = $this->step('{{lead.responsible_user_id}}', 'in', ['kind' => 'owner', 'ids' => [], 'group_ids' => [7]]);
        $input = ['lead' => ['responsible_user_id' => 50], 'user_id' => 2];
        $session = app(WorkflowDebugger::class)->executeNode($step, [], $input, null, 1);
        $this->assertSame('completed', $session['status'], $session['error'] ?? '');
        $this->assertTrue($session['results'][0]['output']['passed']);
        $this->actingAs(User::findOrFail(1));
        $definition = ['trigger' => ['type' => 'manual'], 'actions' => [$step],
            'connections' => [['sourceId' => 'trigger', 'sourcePort' => 'output', 'targetId' => 'action:if']]];
        $test = app(WorkflowTestRunner::class)->test($definition, $input);
        $this->assertTrue($test['success'], $test['error'] ?? '');
        $this->assertTrue($test['steps'][0]['condition_result']);
        $this->assertStringContainsString('отдел #7', $test['steps'][0]['description']);
        foreach (['in', 'not_in'] as $operator) {
            $step['config']['conditions'][0]['operator'] = $operator;
            $this->assertFalse($this->execute($step, (new WorkflowContext($input))->setTriggeredBy(1))['passed']);
            $this->assertFalse($this->execute($step, (new WorkflowContext($input))->setWorkflowId(99)->setTriggeredBy(1))['passed']);
            $inactive = new WorkflowContext(['lead' => ['responsible_user_id' => 51]]);
            $this->assertFalse($this->execute($step, $inactive->setWorkflowId(11))['passed']);
        }
    }

    public function test_stage_checks_the_pipeline_from_the_same_node_even_for_shared_final_stages(): void
    {
        $step = $this->step('{{ $("Получить сделки").status_id }}', 'equals', [
            'kind' => 'stage', 'ids' => ['142'], 'pipeline_id' => '10',
            'deal_pipeline_id' => '{{ $("Получить сделки").pipeline_id }}',
        ]);
        $context = (new WorkflowContext(['lead' => ['pipeline_id' => 10]]))
            ->setVariable('_node_names', ['Получить сделки' => ['deals']]);
        foreach ([['equals', 10, 142, true], ['in', 20, 142, false], ['not_equals', 10, 143, true],
                  ['not_in', 20, 143, false], ['not_in', null, 143, false]] as [$op, $pipeline, $status, $expected]) {
            $step['config']['conditions'][0]['operator'] = $op;
            $deal = ['id' => 111, 'status_id' => $status, 'pipeline_id' => $pipeline];
            $context->setStepOutput('deals', ['data' => $deal, 'items' => [$deal], 'has_more' => false]);
            $this->assertSame($expected, $this->execute($step, $context)['passed']);
        }
    }

    public function test_pipeline_selection_matches_exact_ids_and_manual_conditions_still_use_their_right_value(): void
    {
        $step = $this->step('{{lead.pipeline_id}}', 'in', ['kind' => 'pipeline', 'ids' => ['10', 20]]);
        foreach ([10 => true, 20 => true, 110 => false] as $id => $passed) {
            $this->assertSame($passed, $this->execute($step, new WorkflowContext(['lead' => ['pipeline_id' => $id]]))['passed']);
        }
        $rule = ['left' => '142', 'operator' => 'in', 'right' => '142, 143', 'selection' => null];
        $this->assertTrue((new ControlConditionAction)->handle(['conditions' => [$rule]])['output']['passed']);
    }
}
