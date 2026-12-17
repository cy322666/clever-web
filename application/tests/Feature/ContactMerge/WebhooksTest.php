<?php

namespace Tests\Feature\ContactMerge;

use App\Jobs\ContactMerge\ConnectWebhooks;
use App\Models\Integrations\ContactMerge\Setting;
use App\Services\amoCRM\Client;
use App\Services\ContactMerge\Access;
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
        $settings = ['add_contact', 'update_contact'];
        $hook = ['destination' => $this->destination, 'account_id' => 103, 'settings' => $settings];
        $this->client->shouldReceive('requestV4')->twice()->with('GET', '/api/v4/webhooks', [], ['filter' => ['destination' => $this->destination]])
            ->andReturn(['_embedded' => ['webhooks' => [$hook + ['disabled' => true]]]], ['_embedded' => ['webhooks' => [$hook]]]);
        $this->client->shouldReceive('requestV4')->once()->with('GET', '/api/v4/account')
            ->andReturn(['id' => 103, 'subdomain' => 'demo']);
        $this->client->shouldReceive('requestV4')->once()->with('POST', '/api/v4/webhooks', ['destination' => $this->destination, 'settings' => $settings])
            ->andReturn([]);
        $this->hooks->connect($this->setting);
        $this->assertNotNull($this->setting->fresh()->connected_at);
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
