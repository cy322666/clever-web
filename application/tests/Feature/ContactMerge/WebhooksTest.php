<?php

namespace Tests\Feature\ContactMerge;

use App\Jobs\ContactMerge\ConnectWebhooks;
use App\Jobs\ContactMerge\PollChanges;
use App\Jobs\ContactMerge\RefreshContact;
use App\Jobs\ContactMerge\ResolveLeadContacts;
use App\Models\Integrations\ContactMerge\Setting;
use App\Services\amoCRM\Client;
use App\Services\ContactMerge\Access;
use App\Services\ContactMerge\Api\AmoContactMergeService;
use App\Services\ContactMerge\ChangePolling;
use App\Services\ContactMerge\Discovery;
use App\Services\ContactMerge\Webhooks;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class WebhooksTest extends TestCase
{
    private Setting $setting;

    private Client $client;

    private Webhooks $hooks;

    private string $destination;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'app.key' => str_repeat('w', 32), 'cache.default' => 'array', 'workflow-webhooks.public_url' => 'https://fixture.test']);
        DB::purge('sqlite');
        Queue::fake();
        Schema::create('users', fn (Blueprint $t) => $t->id());
        Schema::create('accounts', function (Blueprint $t) {
            $t->id();
            $t->integer('user_id');
            $t->string('subdomain');
            $t->integer('amo_account_id');
        });
        (require database_path('migrations/2026_12_17_120000_create_contact_merge_tables.php'))->up();
        (require database_path('migrations/2026_12_17_120100_create_contact_merge_discovery_tables.php'))->up();
        (require database_path('migrations/2026_12_18_120000_add_merge_limit_to_contact_merge_scans.php'))->up();
        DB::table('users')->insert(['id' => 1]);
        DB::table('accounts')->insert(['id' => 9, 'user_id' => 1, 'amo_account_id' => 103, 'subdomain' => 'demo']);
        $this->setting = Setting::create(['user_id' => 1, 'account_id' => 9, 'enabled' => true, 'active' => true,
            'settings' => ['auto_enabled' => true]]);
        $access = Mockery::mock(Access::class);
        $access->allows('canRun')->andReturnUsing(fn ($s) => $s->active && $s->enabled);
        $this->app->instance(Access::class, $access);
        $this->client = Mockery::mock(Client::class);
        $this->app->bind(Client::class, fn () => $this->client);
        $this->hooks = app(Webhooks::class);
        $this->destination = 'https://fixture.test'.route('contact-merge.hook', [$this->setting->id, $this->hooks->signature($this->setting)], false);
    }

    public function test_incomplete_remote_subscription_is_repaired_and_confirmed_on_the_exact_destination(): void
    {
        $settings = ['add_contact', 'update_contact', 'update_lead'];
        $hook = ['destination' => $this->destination, 'account_id' => 103, 'settings' => $settings];
        $this->client->shouldReceive('requestV4')->twice()->with('GET', '/api/v4/webhooks', [], ['filter' => ['destination' => $this->destination]])
            ->andReturn(['_embedded' => ['webhooks' => [['settings' => ['add_contact', 'update_contact']] + $hook]]],
                ['_embedded' => ['webhooks' => [$hook]]]);
        $this->client->shouldReceive('requestV4')->once()->with('GET', '/api/v4/account')
            ->andReturn(['id' => 103, 'subdomain' => 'demo']);
        $this->client->shouldReceive('requestV4')->once()->with('POST', '/api/v4/webhooks', ['destination' => $this->destination, 'settings' => $settings])
            ->andReturn([]);
        $this->hooks->connect($this->setting);
        $this->assertNotNull($this->setting->fresh()->connected_at);
    }

    public function test_lead_update_resolves_current_links_off_request_and_runs_normal_duplicate_checks(): void
    {
        $api = Mockery::mock(AmoContactMergeService::class);
        $this->app->bind(AmoContactMergeService::class, fn () => $api);
        $path = parse_url($this->destination, PHP_URL_PATH);
        $payload = ['account' => ['id' => '103', 'subdomain' => 'demo'],
            'leads' => ['update' => [['id' => '1234', 'last_modified' => '12345', 'contacts' => [['id' => 999]]]]]];
        $this->postJson($path, ['account' => ['id' => 777]] + $payload)->assertForbidden();
        $this->postJson($path, ['leads' => ['update' => [['id' => -1]]]] + $payload)->assertUnprocessable();
        Queue::assertNothingPushed();
        $this->post($path, $payload)->assertOk()->assertJsonPath('accepted', 1);
        $this->assertDatabaseCount('contact_merge_events', 0);
        Queue::assertPushed(ResolveLeadContacts::class, 1);
        $discovery = app(Discovery::class);
        $job = Queue::pushed(ResolveLeadContacts::class)->sole();
        $api->shouldReceive('leadContactIds')->with(1234)->once()->andReturn([31, 32]);
        $job->handle($discovery);
        $job->handle($discovery);
        $this->post($path, $payload)->assertOk()->assertJsonPath('accepted', 0);
        Queue::assertPushed(RefreshContact::class, 2);
        $this->assertSame([31, 32], DB::table('contact_merge_events')->orderBy('id')->pluck('contact_id')->all());

        $card = fn ($id) => ['id' => $id, 'account_id' => 103, 'updated_at' => 1,
            'custom_fields_values' => [['field_id' => 7, 'field_code' => 'EMAIL', 'values' => [['value' => 'same@example.org']]]]];
        $api->shouldReceive('contacts')->once()->andReturn(['contacts' => [$card(7)], 'next_page' => null]);
        $this->assertFalse($discovery->scanBatch($discovery->reindex($this->setting)));
        $api->shouldReceive('contact')->with(31)->once()->andReturn($card(31));
        $this->assertTrue($discovery->refresh(DB::table('contact_merge_events')->where('contact_id', 31)->value('id')));
        $this->assertDatabaseHas('contact_merge_operations', ['primary_id' => 7, 'secondary_id' => 31,
            'source' => 'webhook', 'status' => 'queued']);
    }

    public function test_mixed_payload_queues_both_types_and_stale_lead_job_does_not_read_rebound_account(): void
    {
        $api = Mockery::mock(AmoContactMergeService::class);
        $api->shouldNotReceive('leadContactIds');
        $this->app->bind(AmoContactMergeService::class, fn () => $api);
        $body = ['account' => ['id' => 103], 'contacts' => ['update' => [['id' => 12]]],
            'leads' => ['update' => [['id' => 12]]]];
        $this->post(parse_url($this->destination, PHP_URL_PATH), $body)->assertOk()->assertJsonPath('accepted', 2);
        Queue::assertPushed(RefreshContact::class, 1);
        DB::table('accounts')->update(['amo_account_id' => 104]);
        Queue::pushed(ResolveLeadContacts::class)->sole()->handle(app(Discovery::class));
        $this->assertDatabaseCount('contact_merge_events', 1);
    }

    public function test_only_registration_402_enables_incremental_checks_until_subscription_is_confirmed(): void
    {
        $this->travelTo(now()->startOfMinute());
        $start = now()->timestamp;
        $hook = ['destination' => $this->destination, 'account_id' => 103, 'settings' => ['add_contact', 'update_contact', 'update_lead']];
        $this->client->shouldReceive('requestV4')->twice()->with('GET', '/api/v4/webhooks', [], ['filter' => ['destination' => $this->destination]])
            ->andReturn([], ['_embedded' => ['webhooks' => [$hook]]]);
        $this->client->shouldReceive('requestV4')->once()->with('GET', '/api/v4/account')
            ->andReturn(['id' => 103, 'subdomain' => 'demo']);
        $this->client->shouldReceive('requestV4')->once()->with('POST', '/api/v4/webhooks', Mockery::any())
            ->andThrow(new \RuntimeException('Payment Required', 402));
        $this->hooks->connect($this->setting);
        $this->assertNull($this->setting->refresh()->connected_at);
        $this->assertStringContainsString('402', ChangePolling::notice($this->setting));
        $this->travel(1)->minute();
        ChangePolling::start($this->setting);
        $this->artisan('contact-merge:dispatch')->assertSuccessful();
        $job = Queue::pushed(PollChanges::class)->sole();
        $api = Mockery::mock(AmoContactMergeService::class);
        $this->app->bind(AmoContactMergeService::class, fn () => $api);
        $api->shouldReceive('changes')->once()->with('contacts', $start + 1, $start + 55)
            ->andReturn([['id' => 12, 'updated_at' => $start + 54]]);
        $api->shouldReceive('changes')->once()->with('leads', $start + 1, $start + 55)
            ->andReturn([['id' => 20, 'updated_at' => $start + 30]]);
        $job->handle(app(ChangePolling::class));
        Queue::assertPushed(ResolveLeadContacts::class, 1);
        Queue::assertPushed(RefreshContact::class, 1);
        $this->assertStringContainsString('раз в минуту', ChangePolling::notice($this->setting));
        $this->travel(1)->minute();
        $api->shouldReceive('changes')->once()->with('contacts', $start + 50, $start + 115)
            ->andReturn([['id' => 12, 'updated_at' => $start + 54]]);
        $api->shouldReceive('changes')->once()->with('leads', $start + 50, $start + 115)->andReturn([]);
        $job->handle(app(ChangePolling::class));
        Queue::assertPushed(RefreshContact::class, 1);
        $this->hooks->connect($this->setting);
        $this->assertNotNull($this->setting->refresh()->connected_at);
        $this->assertNull(ChangePolling::notice($this->setting));
        $job->handle(app(ChangePolling::class));
        Queue::fake();
        $this->artisan('contact-merge:dispatch')->assertSuccessful();
        Queue::assertNotPushed(PollChanges::class);
    }

    public function test_polling_stops_on_access_loss_without_reading_the_account(): void
    {
        ChangePolling::start($this->setting);
        $this->setting->update(['active' => false]);
        $this->travel(1)->minute();
        (new PollChanges($this->setting->id, 9))->handle(app(ChangePolling::class));
        $this->assertNull(ChangePolling::notice($this->setting));
        Queue::assertNothingPushed();
    }

    public function test_in_flight_registration_aborts_if_auto_is_disabled_before_post(): void
    {
        $this->client->shouldReceive('requestV4')->once()->with('GET', '/api/v4/webhooks', [], ['filter' => ['destination' => $this->destination]])
            ->andReturn([]);
        $this->client->shouldReceive('requestV4')->once()->with('GET', '/api/v4/account')->andReturnUsing(function () {
            $this->setting->update(['settings' => ['auto_enabled' => false]]);

            return ['id' => 103, 'subdomain' => 'demo'];
        });
        $this->hooks->connect($this->setting);
        $this->assertNull($this->setting->fresh()->connected_at);
    }

    public function test_periodic_recheck_recovers_unconfirmed_and_old_hooks_but_skips_recent_or_disabled(): void
    {
        $this->artisan('contact-merge:check-webhooks')->assertSuccessful();
        Queue::assertPushed(ConnectWebhooks::class, 1);
        $this->setting->forceFill(['connected_at' => now()])->save();
        Queue::fake();
        $this->artisan('contact-merge:check-webhooks')->assertSuccessful();
        Queue::assertNothingPushed();
        $this->travel(6)->hours();
        $this->artisan('contact-merge:check-webhooks')->assertSuccessful();
        Queue::assertPushed(ConnectWebhooks::class, 1);
        $this->setting->update(['settings' => ['auto_enabled' => false]]);
        Queue::fake();
        $this->artisan('contact-merge:check-webhooks')->assertSuccessful();
        Queue::assertNothingPushed();
    }

    public function test_form_delivery_validates_path_and_account_and_deduplicates_replays(): void
    {
        $path = parse_url($this->destination, PHP_URL_PATH);
        $body = ['account' => ['id' => '103', 'subdomain' => 'demo'], 'contacts' => [
            'add' => [['id' => '12', 'last_modified' => '100']], 'update' => [['id' => '13', 'last_modified' => '101']],
        ]];
        $this->post($path, $body)->assertOk()->assertJsonPath('accepted', 2);
        $this->post($path, $body)->assertOk()->assertJsonPath('accepted', 0);
        $this->post($path, ['account' => ['id' => 99, 'subdomain' => 'demo']] + $body)->assertForbidden();
        $this->post(str_replace($this->hooks->signature($this->setting), str_repeat('a', 64), $path), $body)->assertForbidden();
        $this->setting->update(['settings' => ['auto_enabled' => false]]);
        $body['contacts']['add'][0]['id'] = '14';
        $this->post($path, $body)->assertOk()->assertJsonPath('accepted', 0);
        $this->assertDatabaseCount('contact_merge_events', 2);
        Queue::assertPushed(\App\Jobs\ContactMerge\RefreshContact::class, 2);
    }

    public function test_disabled_subscription_prevents_remote_calls_even_for_previously_queued_job(): void
    {
        $this->setting->update(['active' => false]);
        (new ConnectWebhooks($this->setting->id, 9))->handle($this->hooks);
        $this->assertNull($this->setting->fresh()->connected_at);
    }
}
