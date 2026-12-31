<?php

namespace Tests\Unit\Workflows;

use App\Services\Workflows\WorkflowDefinitionValidator;
use App\Services\Workflows\WorkflowInspectorSchema;
use App\Services\Workflows\WorkflowNodeCatalog;
use App\Services\Workflows\WorkflowNodeReferences;
use App\Workflows\Actions\WorkflowSwitchAction;
use App\Workflows\Context\WorkflowContext;
use App\Workflows\Engine\WorkflowDebugger;
use Leek\FilamentWorkflows\Actions\ActionRegistry;
use Livewire\Livewire;
use Tests\Support\WorkflowCanvasDatabase;
use Tests\Support\WorkflowCanvasFixture;
use Tests\TestCase;

class WorkflowSwitchActionTest extends TestCase
{
    public function test_registered_switch_has_two_stable_ports_and_a_reorderable_visual_rule_editor(): void
    {
        $registry = app(ActionRegistry::class);
        $type = 'workflow_switch';
        $this->assertTrue(WorkflowNodeCatalog::includesAction($type));
        $this->assertInstanceOf(WorkflowSwitchAction::class, $registry->resolve($type));
        $this->assertSame(['users', 'pipelines'], WorkflowNodeReferences::plan($type));
        $defaults = $registry->getDefaultConfig($type);
        $this->assertSame(['case_1' => 'Ветка 1', 'case_2' => 'Ветка 2', 'fallback' => 'Иначе'], WorkflowSwitchAction::labels($defaults));

        $schema = app(WorkflowInspectorSchema::class)->describe(new WorkflowCanvasFixture, $registry->getConfigSchema($type), $defaults);
        $this->assertSame(['conditions'], array_column($schema, 'name'));
        $this->assertTrue($schema[0]['reorderable']);
        $this->assertSame('Добавить ветку', $schema[0]['addLabel']);
        $this->assertSame('hidden', $schema[0]['children'][0]['kind']);
        $fields = array_column($schema[0]['children'][2]['children'], null, 'name');
        $this->assertSame('value', $fields['left']['kind']);
        $this->assertSame('В списке', $fields['operator']['options']['in']);
        $this->assertSame('hidden', $fields['selection']['kind']);
        $this->assertSame('value', $fields['right']['kind']);
    }

    public function test_native_inspector_keeps_existing_port_and_generates_an_id_for_new_rows(): void
    {
        WorkflowCanvasDatabase::prepare();
        $config = ['conditions' => [
            ['id' => 'case_existing', 'label' => 'Текущая', 'left' => 'A', 'operator' => 'equals', 'right' => 'A'],
            ['left' => 'B', 'operator' => 'equals', 'right' => 'B'],
        ]];
        $editor = Livewire::test(WorkflowCanvasFixture::class, ['workflowActions' => [[
            'id' => 'pick', 'type' => 'workflow_switch', 'config' => $config,
        ]]])->call('openWorkflowActionEditor', 'pick');
        $rows = array_values($editor->get('mountedActions.0.data.conditions'));
        $this->assertSame('case_existing', $rows[0]['id']);
        $this->assertMatchesRegularExpression('/^case_[a-f0-9-]+$/D', $rows[1]['id']);
        $editor->call('callMountedAction')->assertHasNoErrors();
        $this->assertSame(array_column($rows, 'id'), array_column($editor->get('workflowActions.0.config.conditions'), 'id'));
    }

    public function test_only_first_match_is_selected_and_later_missing_fields_are_not_read(): void
    {
        $action = new WorkflowSwitchAction;
        $rules = [
            ['id' => 'case_budget', 'label' => 'Крупный заказ', 'left' => '{{ $json.price }}', 'operator' => 'gt', 'right' => 99],
            ['id' => 'case_status', 'left' => '{{ $json.status_id }}', 'operator' => 'in', 'right' => '142,143'],
            ['id' => 'case_missing', 'left' => '{{ $json.missing }}', 'operator' => 'equals', 'right' => 123],
        ];
        $context = (new WorkflowContext)->setTriggerData(['price' => 100, 'status_id' => 142]);
        $result = $action->executeInWorkflow(['conditions' => $rules], $context);
        $this->assertSame(['success' => true, 'output' => ['port' => 'case_budget', 'label' => 'Крупный заказ']], $result);
        $step = ['id' => 'switch1', 'type' => 'workflow_switch', 'config' => ['conditions' => $rules]];
        $session = app(WorkflowDebugger::class)->executeNode($step, [], ['price' => 100], null, null);
        $this->assertSame('completed', $session['status']);
        $this->assertSame($result['output'], $session['results'][0]['output']);
        $context->setTriggerData(['price' => 10, 'status_id' => 143]);
        $this->assertSame(['port' => 'case_status', 'label' => 'Ветка 2'], $action->handle(['conditions' => $rules], $context)['output']);
        $context->setTriggerData(['price' => 10, 'status_id' => 14]);
        $result = $action->handle(['conditions' => $rules], $context);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('$json.missing', $result['error']);
        array_pop($rules);
        $this->assertSame(['port' => 'fallback', 'label' => 'Иначе'], $action->handle(['conditions' => $rules], $context)['output']);
    }

    public function test_picked_stage_respects_pipeline_and_a_unary_rule_accepts_null(): void
    {
        $config = ['conditions' => [
            ['id' => 'case_win', 'left' => '{{ $json.status_id }}', 'operator' => 'in', 'selection' => [
                'kind' => 'stage', 'ids' => ['142'], 'pipeline_id' => '31', 'deal_pipeline_id' => '{{ $json.pipeline_id }}',
            ]],
            ['id' => 'case_empty', 'left' => '{{ $json.note }}', 'operator' => 'is_empty'],
        ]];
        $action = new WorkflowSwitchAction;
        $this->assertSame([], WorkflowDefinitionValidator::configIssues('workflow_switch', $config));
        foreach ([31 => 'case_win', 32 => 'case_empty'] as $pipeline => $expected) {
            $context = (new WorkflowContext)->setTriggerData(['status_id' => 142, 'pipeline_id' => $pipeline, 'note' => null]);
            $this->assertSame($expected, $action->handle($config, $context)['output']['port']);
        }
    }

    public function test_incomplete_rules_invalid_or_reused_ports_cannot_silently_route_to_fallback(): void
    {
        $rule = ['id' => 'case_good', 'left' => 0, 'operator' => 'equals', 'right' => '0'];
        $action = new WorkflowSwitchAction;
        $this->assertSame('case_good', $action->handle(['conditions' => [$rule]])['output']['port']);
        foreach ([[], 'invalid', [$rule, $rule], [null], [['id' => 'fallback'] + $rule], [['id' => 'case_!'] + $rule],
            [['left' => ''] + $rule], [['operator' => 'unknown'] + $rule], [['right' => ''] + $rule]] as $conditions) {
            $config = compact('conditions');
            $this->assertNotEmpty(WorkflowDefinitionValidator::configIssues('workflow_switch', $config));
            $this->assertFalse($action->handle($config)['success']);
        }
    }
}
