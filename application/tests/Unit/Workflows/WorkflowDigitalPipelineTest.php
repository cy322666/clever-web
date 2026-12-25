<?php

namespace Tests\Unit\Workflows;

use App\Http\Controllers\Api\WorkflowManualAmoCrmController;
use App\Http\Middleware\Api\VerifyWorkflowAmoCrmActor;
use App\Models\Core\Account;
use App\Models\Workflows\Workflow;
use App\Services\Billing\WidgetSubscriptionAccessService;
use App\Services\Workflows\WorkflowAmoCrmActorAccess;
use App\Services\Workflows\WorkflowDigitalPipelineToken;
use App\Services\Workflows\WorkflowManualAmoCrmRunService;
use App\Services\Workflows\WorkflowTransfer;
use App\Workflows\Triggers\DigitalPipelineTrigger;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Leek\FilamentWorkflows\Engine\WorkflowExecutor;
use Leek\FilamentWorkflows\Enums\TriggerType;
use Leek\FilamentWorkflows\Jobs\ExecuteWorkflowJob;
use Leek\FilamentWorkflows\Models\WorkflowRun;
use Livewire\Livewire;
use Tests\Support\WorkflowCanvasFixture;
use Tests\Support\WorkflowListDatabase;
use Tests\TestCase;

class WorkflowDigitalPipelineTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp(); WorkflowListDatabase::prepare(); Http::preventStrayRequests(); Bus::fake();
        $this->mock(WorkflowAmoCrmActorAccess::class, function ($mock): void {
            $mock->shouldReceive('assertCanConfigureDigitalPipeline')->byDefault();
            $mock->shouldReceive('assertCanAccessEntities')->byDefault();
        });
        DB::table('accounts')->insert(['id'=>1,'user_id'=>1,'widget'=>'workflows','client_id'=>'workflow-test-client','subdomain'=>'dp-test','active'=>true,'refresh_token'=>'test']);
    }

    private function seedFlow(int $id, string $type, array $starts = [], int $owner = 1, bool $active = true): void
    {
        DB::table('workflows')->insert(['id'=>$id,'user_id'=>$owner,'name'=>'Поток '.$id,'trigger_type'=>'manual','is_active'=>$active,
            'definition'=>json_encode(['trigger'=>['type'=>$type,'config'=>[]],'additional_triggers'=>$starts,'actions'=>[]])]);
    }

    private function access(): WidgetSubscriptionAccessService
    {
        $access = $this->createMock(WidgetSubscriptionAccessService::class);
        $access->method('canUse')->willReturn(true);
        return $access;
    }

    private function request(string $method, array $data): Request
    {
        $request = Request::create('/test', $method, $data);
        $request->attributes->set(VerifyWorkflowAmoCrmActor::ACCOUNT, Account::findOrFail(1));
        $request->attributes->set(VerifyWorkflowAmoCrmActor::USER_ID, 9);

        return $request;
    }

    public function test_dp_list_contains_only_active_owned_flows_with_primary_or_additional_dp_start(): void
    {
        $this->seedFlow(1,'manual'); $this->seedFlow(2,'digital-pipeline');
        $this->seedFlow(3,'manual',[['id'=>'trigger:dp','type'=>'digital-pipeline','config'=>[]]]);
        $this->seedFlow(4,'digital-pipeline',owner:2); $this->seedFlow(5,'digital-pipeline',active:false); $this->seedFlow(6,'schedule');
        $controller = app(WorkflowManualAmoCrmController::class);
        $response = $controller->index($this->request('GET', ['source' => 'digital-pipeline']), $this->access());
        $workflows = $response->getData(true)['workflows'];
        $this->assertSame([2, 3], array_column($workflows, 'id'));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $workflows[0]['dp_token']);
    }

    public function test_button_selector_and_run_exclude_manual_and_dp_flows(): void
    {
        $this->seedFlow(1,'manual'); $this->seedFlow(2,'digital-pipeline'); $this->seedFlow(3,'amo-button');
        $this->seedFlow(4,'manual',[['id'=>'trigger:button','type'=>'amo-button','config'=>[]]]);
        $this->seedFlow(5,'amo-button',owner:2); $this->seedFlow(6,'amo-button',active:false);
        $controller = app(WorkflowManualAmoCrmController::class);
        $response = $controller->index($this->request('GET', ['source' => 'amo-button']), $this->access());
        $this->assertSame([3, 4], array_column($response->getData(true)['workflows'], 'id'));
        $this->assertArrayNotHasKey('dp_token', $response->getData(true)['workflows'][0]);

        $runs = $this->createMock(WorkflowManualAmoCrmRunService::class);
        $runs->expects($this->never())->method('startForLead');
        $runs->expects($this->once())->method('startButtonForLead')->willReturn(['run_id' => 9, 'run_ulid' => 'test']);
        foreach ([1, 2, 5, 6] as $id) {
            try {
                $controller->run($this->request('POST', ['workflow_id' => $id, 'lead_id' => 42, 'source' => 'amo-button']), $this->access(), $runs);
                $this->fail('Unavailable workflow was dispatched.');
            } catch (ModelNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
        $response = $controller->run($this->request('POST', ['workflow_id' => 3, 'lead_id' => 42, 'source' => 'amo-button']), $this->access(), $runs);
        $this->assertSame(202, $response->status());
    }

    public function test_dp_lists_are_scoped_to_enabled_starts_and_older_widgets_can_select_both(): void
    {
        $this->seedFlow(1, 'digital-pipeline');
        $this->seedFlow(2, 'digital-pipeline-customer');
        $this->seedFlow(3, 'digital-pipeline', [['id' => 'trigger:customer', 'type' => 'digital-pipeline-customer']]);
        $this->seedFlow(4, 'manual', [['id' => 'trigger:customer', 'type' => 'digital-pipeline-customer', 'disabled' => true]]);
        $this->seedFlow(5, 'digital-pipeline-customer', owner: 2);
        $this->seedFlow(6, 'digital-pipeline-customer', active: false);
        $controller = app(WorkflowManualAmoCrmController::class);
        $tokens = new WorkflowDigitalPipelineToken;
        $account = Account::findOrFail(1);
        foreach (['lead' => [1, 3], 'customer' => [2, 3]] as $entity => $ids) {
            $response = $controller->index($this->request('GET', ['source' => 'digital-pipeline', 'entity' => $entity]), $this->access());
            $workflows = $response->getData(true)['workflows'];
            $this->assertSame($ids, array_column($workflows, 'id'));
            $this->assertSame($tokens->issue($account, 3, $entity), $workflows[1]['dp_token']);
        }
        $response = $controller->index($this->request('GET', ['source' => 'digital-pipeline']), $this->access());
        $workflows = $response->getData(true)['workflows'];
        $this->assertSame([1, 2, 3], array_column($workflows, 'id'));
        $this->assertSame($tokens->issue($account, 1), $workflows[0]['dp_token']);
        $this->assertSame($tokens->issue($account, 2, 'customer'), $workflows[1]['dp_token']);
        $this->assertSame($tokens->issue($account, 3, 'both'), $workflows[2]['dp_token']);
    }

    public function test_only_dp_starts_are_dispatched_with_webhook_context(): void
    {
        $workflow = (new Workflow)->forceFill(['id'=>1,'user_id'=>1,'definition'=>[
            'trigger'=>['type'=>'manual','config'=>[]], 'additional_triggers'=>[
                ['id'=>'trigger:dp','type'=>'digital-pipeline','config'=>[]], ['id'=>'trigger:timer','type'=>'schedule','config'=>[]],
            ],
        ]]);
        $run = $this->getMockBuilder(WorkflowRun::class)->onlyMethods(['update'])->getMock();
        $run->forceFill(['id'=>9]);
        $run->expects($this->once())->method('update')->with($this->callback(function($data) {
            $trigger = $data['context_data']['trigger_data'];
            return $trigger['_workflow_start_node_id']==='trigger:dp' && $trigger['event']==='digital-pipeline'
                && !$trigger['is_manual'] && $trigger['lead']['id']===42;
        }))->willReturn(true);
        $executor = $this->createMock(WorkflowExecutor::class);
        $executor->expects($this->once())->method('start')->with($workflow,null,TriggerType::WEBHOOK,1)->willReturn($run);
        (new WorkflowManualAmoCrmRunService($executor))->startDigitalPipelineForLead($workflow,(new Account)->forceFill(['user_id'=>1]),42);
        Bus::assertDispatchedTimes(ExecuteWorkflowJob::class,1);
    }

    public function test_dp_trigger_can_be_selected_and_transferred_without_configuration_modal(): void
    {
        $page = Livewire::test(WorkflowCanvasFixture::class)->call('beginTriggerAdd')->call('selectTriggerType','digital-pipeline')->assertSet('mountedActions',[]);
        $this->assertSame('digital-pipeline',$page->get('definition')['additional_triggers'][0]['type']);
        $this->assertFalse((new DigitalPipelineTrigger)->shouldTrigger([],null,['is_manual'=>true]));
        $this->actingAs(\App\Models\User::findOrFail(1));
        $flow = WorkflowTransfer::import(WorkflowTransfer::encode('DP',['trigger'=>['type'=>'digital-pipeline','config'=>[]],'actions'=>[]]));
        $this->assertSame(TriggerType::WEBHOOK,$flow->trigger_type);
        $this->assertFalse($flow->is_active);
    }
}
