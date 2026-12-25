<?php

namespace Tests\Feature\Integrations;

use App\Http\Middleware\Api\StoreApiRequest;
use App\Models\Core\Account;
use App\Services\amoCRM\AmoAuthFailureNotifier;
use App\Services\amoCRM\AmoCrmRequestThrottle;
use App\Services\Billing\WidgetSubscriptionAccessService;
use App\Services\Workflows\WorkflowAmoCrmActorAccess;
use App\Services\Workflows\WorkflowManualAmoCrmRunService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Leek\FilamentWorkflows\Jobs\ExecuteWorkflowJob;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\WorkflowListDatabase;
use Tests\TestCase;

class WorkflowAmoCrmWidgetAuthorizationTest extends TestCase
{
    private const SECRET = 'isolated-test-secret';

    protected function setUp(): void
    {
        parent::setUp();
        WorkflowListDatabase::prepare();
        $this->withoutMiddleware(StoreApiRequest::class);
        Http::preventStrayRequests();
        config([
            'widget_lifecycle.install_status_store' => 'array',
            'services.amocrm.widgets.workflows.client_secret' => self::SECRET,
            'services.amocrm.widgets.workflows.redirect_uri' => 'https://clever.example/api/amocrm/install/flow',
        ]);
        Schema::table('accounts', function (Blueprint $table): void {
            $table->bigInteger('amo_account_id')->nullable();
            $table->string('zone')->nullable();
        });
        Schema::table('users', fn (Blueprint $table) => $table->boolean('active')->default(true));
        DB::table('accounts')->insert([
            ['id' => 11, 'user_id' => 1, 'widget' => 'workflows', 'client_id' => 'workflow-test-client', 'amo_account_id' => 301, 'subdomain' => 'sample', 'zone' => 'ru', 'active' => true, 'refresh_token' => 'sample'],
            ['id' => 22, 'user_id' => 2, 'widget' => 'workflows', 'client_id' => 'workflow-test-client', 'amo_account_id' => 302, 'subdomain' => 'other', 'zone' => 'ru', 'active' => true, 'refresh_token' => 'other'],
        ]);
        $this->mock(WidgetSubscriptionAccessService::class)->shouldReceive('canUse')->with(1, 'workflows')->andReturn(true);
    }

    public function test_list_reuses_the_sdk_token_without_changing_the_approved_account(): void
    {
        $this->flow(1, 1, 'amo-button');
        $this->flow(2, 2, 'amo-button');
        $headers = ['X-Auth-Token' => $this->token()];
        $path = '/api/amocrm/workflows/manual-buttons?source=amo-button&subdomain=other';
        $this->getJson($path, $headers)->assertOk()->assertJsonPath('workflows.0.id', 1)->assertJsonCount(1, 'workflows');
        $this->getJson($path, $headers)->assertOk()->assertJsonPath('workflows.0.id', 1)->assertJsonCount(1, 'workflows');
    }

    public function test_reused_token_stops_working_when_it_expires(): void
    {
        $headers = ['X-Auth-Token' => $this->token()];
        $path = '/api/amocrm/workflows/manual-buttons?source=amo-button';
        $this->getJson($path, $headers)->assertOk();
        $this->travel(6)->minutes();
        $this->getJson($path, $headers)->assertForbidden();
    }

    public function test_reused_token_cannot_keep_a_disconnected_account_authorized(): void
    {
        $headers = ['X-Auth-Token' => $this->token()];
        $path = '/api/amocrm/workflows/manual-buttons?source=amo-button';
        $this->getJson($path, $headers)->assertOk();
        DB::table('accounts')->where('id', 11)->update(['active' => false]);
        $this->getJson($path, $headers)->assertForbidden()->assertJsonPath('message', 'Подключите amoCRM к «Потокам».');
    }

    public function test_rejects_missing_or_out_of_scope_authorization(): void
    {
        $path = '/api/amocrm/workflows/manual-buttons?source=amo-button';
        $this->getJson($path)->assertForbidden();
        foreach ([
            ['aud' => 'https://outside.example'],
            ['iss' => 'https://other.amocrm.ru'],
            ['account_id' => 302],
            ['nbf' => now()->addMinutes(3)->timestamp],
            ['exp' => now()->subMinutes(3)->timestamp],
            ['client_uuid' => 'different-integration'],
            ['user_id' => 0],
        ] as $claim) {
            $this->getJson($path, ['X-Auth-Token' => $this->token($claim)])->assertForbidden();
        }
        $this->getJson($path, ['X-Auth-Token' => $this->token(secret: 'another-fixture-secret')])->assertForbidden();
    }

    public function test_browser_can_send_the_authorization_header_from_amo_crm(): void
    {
        $this->call('OPTIONS', '/api/amocrm/workflows/manual-buttons/run', server: [
            'HTTP_ORIGIN' => 'https://sample.amocrm.ru',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type, x-auth-token',
        ])->assertNoContent()->assertHeader('Access-Control-Allow-Headers', 'content-type, x-auth-token');
    }

    public function test_button_checks_actor_and_entity_before_queuing(): void
    {
        $this->flow(1, 1, 'amo-button');
        $this->mock(WorkflowAmoCrmActorAccess::class)->shouldReceive('assertCanAccessEntities')->once()
            ->withArgs(fn (Account $account, int $user, array $entities) => $account->id === 11
                && $user === 42 && $entities === [['type' => 'lead', 'id' => 80]]);
        $this->mock(WorkflowManualAmoCrmRunService::class)->shouldReceive('startButtonForLead')->once()
            ->andReturn(['run_id' => 17, 'run_ulid' => 'sample-run']);
        $this->postJson('/api/amocrm/workflows/manual-buttons/run',
            ['workflow_id' => 1, 'lead_id' => 80, 'source' => 'amo-button'],
            ['X-Auth-Token' => $this->token()])->assertAccepted()->assertJsonPath('run_id', 17);
    }

    public function test_bulk_with_inaccessible_record_never_starts_even_one_run(): void
    {
        $this->flow(1, 1, 'amo-bulk');
        $this->mock(WorkflowAmoCrmActorAccess::class)->shouldReceive('assertCanAccessEntities')->once()
            ->andThrow(new HttpException(403));
        $this->mock(WorkflowManualAmoCrmRunService::class)->shouldNotReceive('startBulkForEntity');
        $this->postJson('/api/amocrm/workflows/manual-buttons/bulk-run', [
            'workflow_id' => 1,
            'entities' => [['type' => 'lead', 'id' => 80], ['type' => 'contact', 'id' => 81]],
            'source' => 'amo-bulk',
        ], ['X-Auth-Token' => $this->token()])->assertForbidden();
    }

    public function test_all_widget_entry_points_persist_and_queue_their_own_start(): void
    {
        Schema::drop('workflow_runs');
        (require database_path('migrations/2026_06_09_160733_create_workflow_runs_table.php'))->up();
        Schema::table('accounts', function (Blueprint $table): void {
            $table->string('client_secret')->nullable();
            $table->string('redirect_uri')->nullable();
        });
        DB::table('accounts')->where('id', 11)->update([
            'client_secret' => self::SECRET,
            'redirect_uri' => 'https://clever.example/api/amocrm/install/flow',
            'access_token' => 'isolated-access-token',
        ]);
        $this->mock(AmoAuthFailureNotifier::class)->shouldReceive('clearThrottle');
        $this->mock(AmoCrmRequestThrottle::class)->shouldReceive('acquire');
        Bus::fake();
        Http::fake([
            'https://sample.amocrm.ru/api/v4/users/42' => Http::response(['id' => 42, 'rights' => [
                'is_active' => true, 'is_admin' => true,
            ]]),
            'https://sample.amocrm.ru/api/v4/leads/80' => Http::response(['id' => 80]),
            'https://sample.amocrm.ru/api/v4/contacts/81' => Http::response(['id' => 81]),
            'https://sample.amocrm.ru/api/v4/companies/82' => Http::response(['id' => 82]),
        ]);

        $this->flow(1, 1, 'amo-button');
        $this->flow(2, 1, 'amo-bulk');
        $this->flow(3, 1, 'digital-pipeline');
        DB::table('workflows')->where('id', 3)->update(['definition' => json_encode([
            'trigger' => ['type' => 'digital-pipeline', 'config' => []],
            'additional_triggers' => [['id' => 'trigger:customer', 'type' => 'digital-pipeline-customer', 'config' => []]],
            'actions' => [],
        ], JSON_THROW_ON_ERROR)]);
        // The live SDK shares one valid JWT across list, refresh and launch requests.
        $headers = ['X-Auth-Token' => $this->token()];
        $base = '/api/amocrm/workflows/manual-buttons';
        foreach (['amo-button' => 1, 'amo-bulk' => 2] as $source => $workflowId) {
            $this->getJson($base.'?source='.$source, $headers)
                ->assertOk()->assertJsonCount(1, 'workflows')->assertJsonPath('workflows.0.id', $workflowId);
        }
        $dp = $this->getJson($base.'?source=digital-pipeline&entity=lead', $headers)
            ->assertOk()->assertJsonCount(1, 'workflows')->assertJsonPath('workflows.0.id', 3)
            ->json('workflows.0');

        $this->getJson($base.'?source=digital-pipeline', $headers)
            ->assertOk()->assertJsonPath('workflows.0.id', 3);
        $customer = $this->getJson($base.'?source=digital-pipeline&entity=customer', $headers)
            ->assertOk()->assertJsonCount(1, 'workflows')->assertJsonPath('workflows.0.id', 3)
            ->json('workflows.0');
        $this->assertNotSame($dp['dp_token'], $customer['dp_token']);

        $card = $this->postJson($base.'/run', [
            'workflow_id' => 1, 'lead_id' => 80, 'source' => 'amo-button',
            'initiator_user_id' => 999, 'initiator' => ['id' => 999],
            'user_id' => 999, 'user' => ['id' => 999],
        ], $headers)->assertAccepted()->json('run_id');
        $bulk = $this->postJson($base.'/bulk-run', [
            'workflow_id' => 2, 'source' => 'amo-bulk',
            'entities' => [['type' => 'lead', 'id' => 80], ['type' => 'contact', 'id' => 81], ['type' => 'company', 'id' => 82]],
            'initiator_user_id' => 999, 'initiator' => ['id' => 999],
            'user_id' => 999, 'user' => ['id' => 999],
        ], $headers)->assertAccepted()->assertJsonPath('entity_count', 3)->json('run_ids');
        $pipeline = $this->postJson('/api/amocrm/workflows/digital-pipeline', [
            'account_id' => 301, 'subdomain' => 'sample',
            'action' => ['settings' => ['widget' => ['settings' => [
                'workflow_id' => $dp['id'], 'dp_token' => $dp['dp_token'],
            ]]]],
            'event' => ['data' => ['id' => 80, 'element_type' => 2, 'pipeline_id' => 10, 'status_id' => 20]],
        ])->assertAccepted()->json('run_id');
        $customerRun = $this->postJson('/api/amocrm/workflows/digital-pipeline', [
            'account_id' => 301, 'subdomain' => 'sample',
            'action' => ['settings' => ['widget' => ['settings' => [
                'workflow_id' => $customer['id'], 'dp_token' => $customer['dp_token'],
            ]]]],
            'event' => ['data' => ['id' => 80, 'element_type' => 12, 'status_id' => 21, 'name' => 'Покупатель']],
        ])->assertAccepted()->json('run_id');

        $expected = [
            $card => [1, 'amo-button', 'lead', 80],
            $bulk[0] => [2, 'amo-bulk', 'lead', 80],
            $bulk[1] => [2, 'amo-bulk', 'contact', 81],
            $bulk[2] => [2, 'amo-bulk', 'company', 82],
            $pipeline => [3, 'digital-pipeline', 'lead', 80],
            $customerRun => [3, 'digital-pipeline-customer', 'customer', 80],
        ];
        $runs = DB::table('workflow_runs')->orderBy('id')->get()->keyBy('id');
        $this->assertCount(6, $runs);
        foreach ($expected as $runId => [$workflowId, $start, $entityType, $entityId]) {
            $run = $runs[$runId];
            $trigger = json_decode($run->context_data, true, flags: JSON_THROW_ON_ERROR)['trigger_data'];
            $this->assertSame($workflowId, (int) $run->workflow_id);
            $this->assertSame('pending', $run->status);
            $this->assertSame($start, $trigger['event']);
            $this->assertSame($entityType, $trigger['entity']);
            $this->assertSame($entityId, $trigger['entity_id']);
            $this->assertSame(1, (int) $run->triggered_by);
            $this->assertArrayNotHasKey('initiator', $trigger);
            $this->assertArrayNotHasKey('initiator', $trigger['item']);
            if (in_array($start, ['digital-pipeline', 'digital-pipeline-customer'], true)) {
                $this->assertArrayNotHasKey('user', $trigger);
                $this->assertArrayNotHasKey('user', $trigger['item']);
            } else {
                $this->assertSame(42, $trigger['user']['id']);
                $this->assertSame(42, $trigger['item']['user']['id']);
                $context = new \App\Workflows\Context\WorkflowContext($trigger);
                $this->assertSame(['responsible_user_id' => 42], $context->resolve([
                    'responsible_user_id' => '{{ $("trigger").user.id }}',
                ]));
            }
        }
        $data = json_decode($runs[$customerRun]->context_data, true, flags: JSON_THROW_ON_ERROR)['trigger_data'];
        $this->assertSame('trigger:customer', $data['_workflow_start_node_id']);
        $this->assertSame('customer', $data['widget']['entity']);
        $this->assertSame(80, $data['payload']['customer_id']);
        $this->assertSame(21, $data['payload']['status_id']);
        $this->assertSame('Покупатель', $data['customer']['name']);
        $this->assertArrayNotHasKey('lead', $data);
        $this->assertArrayNotHasKey('lead_id', $data['payload']);
        $this->assertSame(['id' => 80, 'name' => 'Покупатель', 'entity' => 'customer', 'status_id' => 21],
            \App\Services\Workflows\WorkflowOutputView::trigger($data));
        Bus::assertDispatchedTimes(ExecuteWorkflowJob::class, 6);
    }

    private function flow(int $id, int $ownerId, string $start): void
    {
        DB::table('workflows')->insert([
            'id' => $id, 'user_id' => $ownerId, 'name' => 'Fixture '.$id, 'is_active' => true,
            'trigger_type' => 'webhook',
            'definition' => json_encode(['trigger' => ['type' => $start, 'config' => []], 'actions' => []], JSON_THROW_ON_ERROR),
        ]);
    }

    private function token(array $overrides = [], string $secret = self::SECRET): string
    {
        $encode = fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $claims = $overrides + [
            'iss' => 'https://sample.amocrm.ru',
            'aud' => 'https://clever.example',
            'client_uuid' => 'workflow-test-client',
            'jti' => (string) Str::uuid(),
            'iat' => now()->timestamp,
            'nbf' => now()->timestamp,
            'exp' => now()->addMinutes(5)->timestamp,
            'account_id' => 301,
            'user_id' => 42,
        ];

        $prefix = $encode('{"alg":"HS256","typ":"JWT"}').'.'.$encode(json_encode($claims, JSON_THROW_ON_ERROR));

        return $prefix.'.'.$encode(hash_hmac('sha256', $prefix, $secret, true));
    }
}
