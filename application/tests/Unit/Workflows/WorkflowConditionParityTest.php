<?php

namespace Tests\Unit\Workflows;

use App\Workflows\Context\WorkflowContext;
use App\Workflows\Engine\{WorkflowDebugger, WorkflowExecutor, WorkflowTestRunner};
use Illuminate\Support\Facades\Http;
use Leek\FilamentWorkflows\Actions\ActionRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\WorkflowBrowserDatabase;
use Tests\TestCase;

class WorkflowConditionParityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        WorkflowBrowserDatabase::prepare();
        Http::preventStrayRequests();
    }

    public static function comparisons(): array
    {
        return [
            'list membership' => [['Москва', 'Омск'], 'contains', 'Омск', true],
            'whole multiselect value' => ['["Москва","Омск"]', 'contains', 'Моск', false, 'multiselect'],
            'unchecked field' => [null, 'is_false', null, true],
            'uppercase flag' => ['TRUE', 'is_true', null, true],
            'literal message' => ['{{ $json.price }}', 'equals', '150', false],
            'invalid number' => ['50 штук', 'gt', '40', false],
        ];
    }

    #[DataProvider('comparisons')]
    public function test_full_test_debugger_and_worker_choose_the_same_branch(mixed $value, string $operator, mixed $right, bool $expected, ?string $kind = null): void
    {
        $step = ['id' => 'check', 'type' => 'control-condition', 'config' => ['conditions' => [[
            'left' => '{{ $json.value }}', 'operator' => $operator, 'right' => $right, 'left_field_type' => $kind,
        ]]]];
        $input = ['value' => $value, 'price' => '150'];
        $definition = ['trigger' => ['type' => 'manual'], 'actions' => [$step],
            'connections' => [['sourceId' => 'trigger', 'sourcePort' => 'output', 'targetId' => 'action:check']]];
        $executor = new class(app(ActionRegistry::class)) extends WorkflowExecutor {
            public function one(array $step, WorkflowContext $context): array
            {
                return $this->runActionStep($step, $context);
            }
        };
        $worker = $executor->one($step, (new WorkflowContext($input))->setTriggerData($input));
        $this->assertSame($expected, $worker['output']['passed'], 'worker');
        $debug = app(WorkflowDebugger::class)->executeNode($step, [], $input, null, null, false, $definition);
        $this->assertSame($expected, $debug['results'][0]['output']['passed'], 'debugger');
        $test = app(WorkflowTestRunner::class)->test($definition, $input);
        $this->assertTrue($test['success'], $test['error'] ?? '');
        $this->assertSame($expected, $test['steps'][0]['condition_result'], 'full test');
        $this->assertSame($value, $test['steps'][0]['output']['condition_results'][0]['left_value']);
        Http::assertNothingSent();
    }

    public function test_missing_field_stops_test_without_selecting_no(): void
    {
        $step = ['id' => 'check', 'type' => 'control-condition', 'config' => ['conditions' => [[
            'left' => '{{ $json.missing }}', 'operator' => 'equals', 'right' => '10',
        ]]]];
        $next = ['id' => 'next', 'type' => 'workflow_error', 'config' => ['message' => 'unexpected']];
        $test = app(WorkflowTestRunner::class)->test(['trigger' => ['type' => 'manual'], 'actions' => [$step, $next], 'connections' => [
            ['sourceId' => 'trigger', 'sourcePort' => 'output', 'targetId' => 'action:check'],
            ['sourceId' => 'action:check', 'sourcePort' => 'no', 'targetId' => 'action:next'],
        ]]);
        $this->assertFalse($test['success']);
        $this->assertStringContainsString('$json.missing', $test['error']);
        $this->assertSame(['check'], array_column($test['steps'], 'id'));
        $this->assertNull($test['steps'][0]['executed_branch']);
        $html = view('filament-workflows::filament.partials.test-step-result', ['step' => $test['steps'][0], 'index' => 0, 'depth' => 0])->render();
        $this->assertStringNotContainsString('пойдёт ветка', $html);
    }

    public function test_explicit_error_marks_test_failed_and_keeps_the_first_failure(): void
    {
        $step = ['id' => 'stop', 'type' => 'workflow_error', 'config' => ['message' => 'Остановка']];
        $next = ['id' => 'extra', 'type' => 'workflow_error', 'config' => ['message' => 'Позже']];
        $test = app(WorkflowTestRunner::class)->test(['trigger' => ['type' => 'manual'], 'actions' => [$step, $next]]);
        $this->assertFalse($test['success']);
        $this->assertSame('Остановка', $test['error']);
        $this->assertSame(['stop'], array_column($test['steps'], 'id'));
    }
}
