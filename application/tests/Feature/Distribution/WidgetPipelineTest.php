<?php

namespace Tests\Feature\Distribution;

use App\Http\Middleware\Api\StoreApiRequest;
use App\Jobs\Distribution\ResponsibleSend;
use App\Models\Integrations\Distribution\Setting;
use App\Models\Integrations\Distribution\Transaction;
use App\Services\amoCRM\Client;
use App\Services\Billing\WidgetSubscriptionAccessService;
use App\Services\Workflows\WorkflowAmoCrmActorAccess;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery;
use Tests\Support\FinderDatabase;
use Tests\TestCase;
use Ufee\Amo\Oauthapi;

class WidgetPipelineTest extends TestCase
{
    private const BASE = '/api/amocrm/distribution';
    private Setting $setting;
    private string $queue;

    protected function setUp(): void
    {
        parent::setUp();
        FinderDatabase::prepare();
        $this->withoutMiddleware(StoreApiRequest::class);
        config(['backup.notifications.mail.to' => 'qa@example.test']);
        config(['services.amocrm.widgets.distribution' => [
            'client_id' => 'distribution-fixture', 'client_secret' => 'fixture-secret', 'redirect_uri' => 'https://clever.example/callback',
        ]]);
        Schema::table('amocrm_staffs', fn (Blueprint $table) => $table->timestamps());
        Schema::table('accounts', fn (Blueprint $table) => $table->string('client_id')->default('platform-fixture'));
        foreach ([
            '2023_12_06_093444_create_settings_table', '2023_12_07_093339_create_transactions_table',
            '2023_12_27_164457_create_schedulers_table', '2023_12_30_211104_add_fields_dist_tr',
            '2026_04_05_100000_update_distribution_for_cursor_and_idempotency', '2026_07_06_000000_add_queue_scope_to_distribution_schedulers',
        ] as $file) {
            (require database_path('migrations/'.$file.'.php'))->up();
        }
        $this->setting = Setting::create(['user_id' => 1, 'active' => true, 'settings' => json_encode([[
            'name' => 'Продажи', 'strategy' => 'rotation', 'staffs' => ['51', '52'], 'schedule' => 'schedule_yes',
        ]]), 'cursors' => json_encode(['legacy:0' => ['last_staff_id' => 52]])]);
        foreach ([51, 52] as $staffId) {
            $id = DB::table('amocrm_staffs')->insertGetId(['staff_id' => $staffId, 'user_id' => 1, 'name' => 'Менеджер '.$staffId, 'active' => true]);
            DB::table('distribution_schedulers')->insert(['staff_id' => $id, 'user_id' => 1, 'template' => 0, 'settings' => '{"mode":"always"}']);
        }
        (require database_path('migrations/2026_12_21_150000_add_distribution_staff_availability_and_pipeline_receipts.php'))->up();
        $this->queue = array_key_first($this->setting->refresh()->pipelineQueues());
        $this->assertNotEmpty($this->queue);
        $this->assertSame(52, json_decode($this->setting->cursors, true)[$this->queue]['last_staff_id']);
        $this->mock(WidgetSubscriptionAccessService::class)->shouldReceive('canUse')->with(1, 'distribution')->andReturn(true);
        $this->mock(WorkflowAmoCrmActorAccess::class)->shouldReceive('assertCanConfigureDigitalPipeline')
            ->andReturnUsing(fn ($account, int $actor) => abort_unless($actor === 50, 403));
        Queue::fake();
    }

    public function test_manager_switch_and_native_pipeline_assign_only_to_available_staff_once(): void
    {
        $this->getJson(self::BASE.'/availability', $this->headersFor(51))->assertOk()->assertJsonPath('available', true);
        $this->putJson(self::BASE.'/availability', ['available' => false], $this->headersFor(51))->assertOk()->assertJsonPath('available', false);
        $this->getJson(self::BASE.'/availability', $this->headersFor(51))->assertJsonPath('available', false);
        $this->getJson(self::BASE.'/queues', $this->headersFor(51))->assertForbidden();
        $queue = $this->getJson(self::BASE.'/queues', $this->headersFor(50))->assertOk()->json('queues.0');
        $this->assertSame('Продажи', $queue['name']);
        $body = $this->delivery($queue, 42);
        $url = self::BASE.'/digital-pipeline';
        $this->postJson($url, $body)->assertAccepted()->assertJsonPath('queued', true);
        $body['event']['time'] = (string) $body['event']['time'];
        $this->post($url, $body)->assertOk()->assertJsonPath('duplicate', true);
        Queue::assertPushed(ResponsibleSend::class, 1);
        $lead = $this->fakeLead();
        $job = Queue::pushed(ResponsibleSend::class)->first();
        $job->handle();
        $job->handle();
        $this->assertSame([52], $lead->assignments);
        $this->assertDatabaseHas('distribution_transactions', ['lead_id' => 42, 'staff_amocrm_id' => 52, 'status' => true]);
        $this->assertStringNotContainsString($queue['queue_token'], Transaction::firstOrFail()->body);

        $this->putJson(self::BASE.'/availability', ['available' => true], $this->headersFor(51))->assertJsonPath('available', true);
        $body['event']['time'] = (int) $body['event']['time'] + 60;
        $this->postJson($url, $body)->assertAccepted();
        Queue::pushed(ResponsibleSend::class)->last()->handle();
        $this->assertSame([52, 51], $lead->assignments);
    }

    public function test_delivery_can_be_retried_after_queue_publication_fails(): void
    {
        $queue = $this->getJson(self::BASE.'/queues', $this->headersFor(50))->assertOk()->json('queues.0');
        $body = $this->delivery($queue, 47);
        $dispatcher = Bus::getFacadeRoot();
        Bus::shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('Queue unavailable'));
        try {
            $this->postJson(self::BASE.'/digital-pipeline', $body)->assertServerError();
            $this->assertDatabaseHas('distribution_transactions', ['lead_id' => 47, 'pipeline_queued_at' => null]);
        } finally {
            Bus::swap($dispatcher);
        }
        $this->postJson(self::BASE.'/digital-pipeline', $body)->assertAccepted();
        $this->postJson(self::BASE.'/digital-pipeline', $body)->assertOk();
        Queue::assertPushed(ResponsibleSend::class, 1);
        $this->assertDatabaseCount('distribution_transactions', 1);
    }

    public function test_manager_on_a_shared_platform_connection_updates_only_their_own_tenant(): void
    {
        config(['services.amocrm.client_id' => 'platform-fixture']);
        DB::table('accounts')->where('id', 1)->update(['user_id' => 2, 'widget' => 'tilda']);
        DB::table('amocrm_staffs')->insert(['user_id' => 2, 'staff_id' => 51, 'name' => 'Менеджер', 'active' => true]);
        $this->app->make(WidgetSubscriptionAccessService::class)->shouldReceive('canUse')->with(2, 'distribution')->andReturn(true);

        $this->putJson(self::BASE.'/availability', ['available' => false], $this->headersFor(51))->assertOk();
        $this->assertDatabaseHas('amocrm_staffs', ['user_id' => 1, 'staff_id' => 51, 'distribution_available' => true]);
        $this->assertDatabaseHas('amocrm_staffs', ['user_id' => 2, 'staff_id' => 51, 'distribution_available' => false]);

        DB::table('accounts')->where('id', 1)->update(['client_id' => 'another-widget-fixture']);
        $this->getJson(self::BASE.'/availability', $this->headersFor(51))->assertForbidden();
    }

    public function test_all_paused_or_outside_their_shift_leaves_no_assignee_for_each_strategy(): void
    {
        $queue = $this->getJson(self::BASE.'/queues', $this->headersFor(50))->assertOk()->json('queues.0');
        DB::table('amocrm_staffs')->where('staff_id', 51)->update(['distribution_available' => false]);
        DB::table('distribution_schedulers')->where('queue_uuid', $this->queue)->where('staff_id',
            DB::table('amocrm_staffs')->where('staff_id', 52)->value('id'))->update(['settings' => '{"mode":"weekly","weekly_rules":[]}']);
        $this->app->bind(Client::class, fn () => $this->fail('No CRM call when no manager is available.'));
        foreach (['rotation', 'random', 'schedule'] as $i => $strategy) {
            $templates = json_decode($this->setting->settings, true);
            $templates[0]['strategy'] = $strategy;
            $this->setting->update(['settings' => json_encode($templates)]);
            $this->postJson(self::BASE.'/digital-pipeline', $this->delivery($queue, 50 + $i))->assertAccepted();
            Queue::pushed(ResponsibleSend::class)->last()->handle();
            $this->assertDatabaseHas('distribution_transactions', ['lead_id' => 50 + $i, 'staff_amocrm_id' => null, 'status' => false]);
        }
    }

    public function test_only_an_authorized_owner_queue_accepts_a_deal_event(): void
    {
        $this->putJson(self::BASE.'/availability', ['available' => false])->assertForbidden();
        $this->putJson(self::BASE.'/availability', ['available' => false], $this->headersFor(999))->assertNotFound();
        $queue = $this->getJson(self::BASE.'/queues', $this->headersFor(50))->assertOk()->json('queues.0');
        $event = $this->delivery($queue, 45);
        $event['event']['data']['element_type'] = 12;
        $this->postJson(self::BASE.'/digital-pipeline', $event)->assertUnprocessable();
        $event = $this->delivery($queue, 45);
        unset($event['action']['settings']['widget']['settings']['queue_token']);
        $this->postJson(self::BASE.'/digital-pipeline', $event)->assertForbidden();
        $event = $this->delivery($queue, 45);
        $this->setting->update(['settings' => '[]']);
        $this->postJson(self::BASE.'/digital-pipeline', $event)->assertUnprocessable();
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('distribution_transactions', 0);
    }

    private function fakeLead(): object
    {
        $lead = new class {
            public int $responsible_user_id = 0;
            public array $assignments = [];
            public function save(): void { $this->assignments[] = $this->responsible_user_id; }
        };
        $collection = Mockery::mock();
        $collection->shouldReceive('find')->andReturn($lead);
        $client = $this->createMock(Client::class);
        $client->method('initLogs')->willReturnSelf();
        $client->service = Mockery::mock(Oauthapi::class);
        $client->service->shouldReceive('leads')->andReturn($collection);
        $this->app->bind(Client::class, fn () => $client);

        return $lead;
    }

    private function delivery(array $queue, int $lead): array
    {
        return [
            'account_id' => 123, 'subdomain' => 'finder-test',
            'event' => ['type' => 14, 'time' => 1800000000, 'data' => ['id' => $lead, 'element_type' => 2, 'pipeline_id' => 8, 'status_id' => 12]],
            'action' => ['settings' => ['widget' => ['settings' => ['queue_uuid' => $queue['id'], 'queue_token' => $queue['queue_token']]]]],
        ];
    }

    private function headersFor(int $user): array
    {
        $encode = fn (string $part) => rtrim(strtr(base64_encode($part), '+/', '-_'), '=');
        $time = now()->timestamp;
        $payload = [
            'iss' => 'https://finder-test.amocrm.ru', 'aud' => 'https://clever.example', 'client_uuid' => 'distribution-fixture',
            'jti' => (string) Str::uuid(), 'user_id' => $user, 'account_id' => 123, 'iat' => $time, 'nbf' => $time, 'exp' => $time + 60,
        ];
        $parts = $encode('{"alg":"HS256"}').'.'.$encode(json_encode($payload, JSON_THROW_ON_ERROR));

        return ['X-Auth-Token' => $parts.'.'.$encode(hash_hmac('sha256', $parts, 'fixture-secret', true))];
    }
}
