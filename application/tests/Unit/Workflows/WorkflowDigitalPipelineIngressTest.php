<?php

namespace Tests\Unit\Workflows;

use App\Http\Controllers\Api\WorkflowDigitalPipelineController;
use App\Models\Core\Account;
use App\Models\Workflows\Workflow;
use App\Services\Billing\WidgetSubscriptionAccessService;
use App\Services\Workflows\WorkflowDigitalPipelineToken;
use App\Services\Workflows\WorkflowManualAmoCrmRunService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\WorkflowListDatabase;
use Tests\TestCase;

class WorkflowDigitalPipelineIngressTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        WorkflowListDatabase::prepare();
        Http::preventStrayRequests();
        config(['app.key' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=']);

        Schema::table('accounts', function (Blueprint $table): void {
            $table->unsignedBigInteger('amo_account_id')->nullable();
            $table->string('zone')->nullable();
        });
        Schema::table('users', fn (Blueprint $table) => $table->boolean('active')->default(true));
        DB::table('accounts')->insert([
            ['id' => 1, 'user_id' => 1, 'widget' => 'workflows', 'client_id' => 'workflow-test-client',
                'amo_account_id' => 101, 'subdomain' => 'dp-test', 'zone' => 'ru', 'active' => true, 'refresh_token' => 'test'],
            ['id' => 2, 'user_id' => 2, 'widget' => 'workflows', 'client_id' => 'workflow-test-client',
                'amo_account_id' => 202, 'subdomain' => 'second-test', 'zone' => 'ru', 'active' => true, 'refresh_token' => 'test'],
        ]);
    }

    #[DataProvider('pipelineRoutes')]
    public function test_only_signed_native_events_reach_the_dedicated_pipeline_runner(string $path): void
    {
        $this->flow(31, 1);
        $payload = $this->payload(31);
        $access = $this->createMock(WidgetSubscriptionAccessService::class);
        $access->expects($this->once())->method('canUse')->with(1, 'workflows')->willReturn(true);
        $runs = $this->createMock(WorkflowManualAmoCrmRunService::class);
        $runs->expects($this->never())->method('startForLead');
        $runs->expects($this->once())->method('startDigitalPipelineForLead')
            ->with(
                $this->callback(fn (Workflow $workflow): bool => $workflow->id === 31),
                $this->callback(fn (Account $account): bool => $account->id === 1),
                42,
                ['lead_name' => '', 'pipeline_id' => 10, 'status_id' => 20],
            )
            ->willReturn(['run_id' => 7, 'run_ulid' => 'test']);
        $this->instance(WidgetSubscriptionAccessService::class, $access);
        $this->instance(WorkflowManualAmoCrmRunService::class, $runs);

        $unsigned = $payload;
        data_forget($unsigned, 'action.settings.widget.settings.dp_token');
        $this->postJson($path, $unsigned)->assertForbidden();
        $this->postJson($path, [
            'account_id' => 101, 'subdomain' => 'dp-test', 'workflow_id' => 31, 'lead_id' => 42,
        ])->assertForbidden();
        $this->postJson($path, $payload)
            ->assertAccepted()
            ->assertJsonPath('queued', true);
    }

    public static function pipelineRoutes(): array
    {
        return [
            'current action URL' => ['/api/amocrm/workflows/digital-pipeline'],
            'previously saved action URL' => ['/api/amocrm/workflows/manual-buttons/digital-pipeline'],
        ];
    }

    public function test_failed_execution_rolls_back_partial_run_creation(): void
    {
        $this->flow(31, 1);
        $request = Request::create('/test', 'POST', $this->payload(31));
        $access = $this->createMock(WidgetSubscriptionAccessService::class);
        $access->method('canUse')->willReturn(true);
        $runs = $this->createMock(WorkflowManualAmoCrmRunService::class);
        $runs->expects($this->once())->method('startDigitalPipelineForLead')->willReturnCallback(function (): never {
            DB::table('workflow_runs')->insert(['workflow_id' => 31, 'user_id' => 1, 'status' => 'pending']);
            throw new RuntimeException('Simulated dispatch failure');
        });

        try {
            (new WorkflowDigitalPipelineController)($request, new WorkflowDigitalPipelineToken, $access, $runs);
            $this->fail('Expected the simulated launch failure');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated dispatch failure', $exception->getMessage());
        }

        $this->assertDatabaseCount('workflow_runs', 0);
    }

    public function test_missing_token_or_changed_connector_or_workflow_is_denied(): void
    {
        $this->flow(31, 1);
        $this->flow(32, 1);
        $this->flow(33, 2);
        $original = $this->payload(31);
        $changedAccount = array_replace($original, ['account_id' => 202, 'subdomain' => 'second-test']);
        $mixedAccountId = array_replace($original, ['account_id' => 202]);
        $changedWorkflow = $original;
        data_set($changedWorkflow, 'action.settings.widget.settings.workflow_id', 32);
        $missingToken = $original;
        data_forget($missingToken, 'action.settings.widget.settings.dp_token');
        $legacy = [
            'account_id' => 101, 'subdomain' => 'dp-test', 'workflow_id' => 31, 'lead_id' => 42,
            'dp_token' => data_get($original, 'action.settings.widget.settings.dp_token'),
        ];
        $wrongToken = $original;
        data_set($wrongToken, 'action.settings.widget.settings.dp_token', str_repeat('0', 64));
        $access = $this->createMock(WidgetSubscriptionAccessService::class);
        $access->expects($this->never())->method('canUse');
        $runs = $this->createMock(WorkflowManualAmoCrmRunService::class);
        $runs->expects($this->never())->method('startDigitalPipelineForLead');
        $controller = new WorkflowDigitalPipelineController;

        foreach ([$changedAccount, $mixedAccountId, $changedWorkflow, $missingToken, $legacy, $wrongToken] as $payload) {
            $response = $controller(Request::create('/test', 'POST', $payload), new WorkflowDigitalPipelineToken, $access, $runs);
            $this->assertSame(403, $response->status());
        }
    }

    public function test_valid_token_cannot_run_unavailable_workflow_or_unsupported_event(): void
    {
        $this->flow(31, 1);
        $this->flow(32, 1, active: false);
        $this->flow(33, 2);
        $this->flow(34, 1, type: 'manual');
        $this->flow(35, 1, disabled: true);
        $unsupportedEvent = $this->payload(31);
        data_set($unsupportedEvent, 'event.data.element_type', 1);
        $malformedEvent = $this->payload(31);
        data_forget($malformedEvent, 'event.data.id');
        $access = $this->createMock(WidgetSubscriptionAccessService::class);
        $access->method('canUse')->willReturn(true);
        $runs = $this->createMock(WorkflowManualAmoCrmRunService::class);
        $runs->expects($this->never())->method('startDigitalPipelineForLead');
        $controller = new WorkflowDigitalPipelineController;

        foreach ([32, 33, 34, 35] as $id) {
            $response = $controller(Request::create('/test', 'POST', $this->payload($id)), new WorkflowDigitalPipelineToken, $access, $runs);
            $this->assertSame(404, $response->status());
        }
        foreach ([$unsupportedEvent, $malformedEvent] as $payload) {
            $response = $controller(Request::create('/test', 'POST', $payload), new WorkflowDigitalPipelineToken, $access, $runs);
            $this->assertSame(422, $response->status());
        }
    }

    #[DataProvider('pipelineRoutes')]
    public function test_customer_ingress_is_bound_to_the_customer_start_and_preserves_legacy_lead_tokens(string $path): void
    {
        $this->flow(31, 1, type: 'digital-pipeline-customer');
        $this->flow(32, 1);
        $account = Account::findOrFail(1);
        $tokens = new WorkflowDigitalPipelineToken;
        $customer = $this->payload(31);
        $customer['event'] = [
            'type' => '21', 'type_code' => 'customer_period_changed',
            'data' => ['id' => '42', 'element_type' => '12', 'status_id' => '20'],
        ];
        $access = $this->createMock(WidgetSubscriptionAccessService::class);
        $access->method('canUse')->willReturn(true);
        $this->instance(WidgetSubscriptionAccessService::class, $access);
        $runs = $this->createMock(WorkflowManualAmoCrmRunService::class);
        $runs->expects($this->never())->method('startDigitalPipelineForLead');
        $runs->expects($this->once())->method('startDigitalPipelineForCustomer')
            ->with($this->callback(fn (Workflow $wf) => $wf->id === 31), $this->callback(fn (Account $a) => $a->id === 1),
                42, ['customer_name' => '', 'status_id' => 20])
            ->willReturn(['run_id' => 8, 'run_ulid' => 'test']);
        $this->instance(WorkflowManualAmoCrmRunService::class, $runs);

        $this->postJson($path, $customer)->assertForbidden();
        data_set($customer, 'action.settings.widget.settings.dp_token', $tokens->issue($account, 31, 'customer'));
        $lead = $customer;
        data_set($lead, 'event.data.element_type', 2);
        $this->postJson($path, $lead)->assertForbidden();
        $this->post($path, $customer)->assertAccepted()->assertJsonPath('run_id', 8);
        data_set($customer, 'action.settings.widget.settings.workflow_id', 32);
        data_set($customer, 'action.settings.widget.settings.dp_token', $tokens->issue($account, 32, 'customer'));
        $this->postJson($path, $customer)->assertNotFound();
    }

    public function test_disabled_connection_or_subscription_denies_native_event(): void
    {
        $this->flow(31, 1);
        $request = Request::create('/test', 'POST', $this->payload(31));
        $access = $this->createMock(WidgetSubscriptionAccessService::class);
        $access->expects($this->once())->method('canUse')->with(1, 'workflows')->willReturn(false);
        $runs = $this->createMock(WorkflowManualAmoCrmRunService::class);
        $runs->expects($this->never())->method('startDigitalPipelineForLead');
        $controller = new WorkflowDigitalPipelineController;

        $this->assertSame(403, $controller($request, new WorkflowDigitalPipelineToken, $access, $runs)->status());
        DB::table('accounts')->where('id', 1)->update(['active' => false, 'refresh_token' => null]);
        $this->assertSame(403, $controller($request, new WorkflowDigitalPipelineToken, $access, $runs)->status());
    }

    private function payload(int $workflowId): array
    {
        return [
            'account_id' => 101,
            'subdomain' => 'dp-test',
            'event' => [
                'type' => 14,
                'type_code' => 'lead_status_changed',
                'data' => ['id' => 42, 'element_type' => 2, 'pipeline_id' => 10, 'status_id' => 20],
                'time' => 1_800_000_000,
            ],
            'action' => ['settings' => ['widget' => ['settings' => [
                'workflow_id' => $workflowId,
                'dp_token' => (new WorkflowDigitalPipelineToken)->issue(Account::findOrFail(1), $workflowId),
            ]]]],
        ];
    }

    private function flow(int $id, int $owner, bool $active = true, string $type = 'digital-pipeline', bool $disabled = false): void
    {
        DB::table('workflows')->insert([
            'id' => $id,
            'user_id' => $owner,
            'name' => 'Сценарий '.$id,
            'trigger_type' => 'webhook',
            'is_active' => $active,
            'definition' => json_encode([
                'trigger' => ['type' => $type, 'config' => [], 'disabled' => $disabled],
                'actions' => [],
            ], JSON_THROW_ON_ERROR),
        ]);
    }
}
