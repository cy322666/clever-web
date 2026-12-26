<?php

namespace Tests\Feature\YClients;

use App\Http\Middleware\Api\StoreApiRequest;
use App\Jobs\YClients\RecordSend;
use App\Models\Integrations\YClients\MarketplaceInstallation;
use App\Models\Integrations\YClients\Setting;
use App\Models\User;
use App\Services\Billing\WidgetSubscriptionAccessService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WebhookOwnerTransferTest extends TestCase
{
    private array $throttleKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'services.yclients.marketplace_application_id' => 51378, 'cache.default' => 'array',
            'cache.yclients_lock_store' => 'array']);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        $this->withoutMiddleware(StoreApiRequest::class);
        Http::preventStrayRequests();
        Queue::fake();
        Event::fake();
        $redis = \Mockery::mock();
        $redis->shouldReceive('eval')->andReturnUsing(function ($script, $count, $key): array {
            $this->throttleKeys[] = $key;

            return [1, time() + 60, 59];
        });
        Redis::shouldReceive('connection')->with('cache')->andReturn($redis);
        (require database_path('migrations/2026_11_11_210000_create_yclients_record_events_table.php'))->up();

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid');
            $table->boolean('active')->default(true);
            $table->integer('count_inputs')->default(0);
            $table->timestamps();
        });
        Schema::create('accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('subdomain');
            $table->string('widget');
            $table->boolean('active')->default(true);
        });
        Schema::create('apps', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('setting_id');
            $table->string('name');
            $table->string('resource_name');
        });
        Schema::create('yclients_settings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('account_id');
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
        Schema::create('yclients_clients', function (Blueprint $table): void {
            $table->id();
            foreach (['user_id', 'account_id', 'setting_id', 'client_id', 'company_id'] as $field) {
                $table->unsignedBigInteger($field);
            }
            foreach (['name', 'phone', 'email', 'visits'] as $field) {
                $table->string($field)->nullable();
            }
            $table->timestamps();
        });
        Schema::create('yclients_records', function (Blueprint $table): void {
            $table->id();
            foreach (['user_id', 'account_id', 'setting_id', 'record_id', 'company_id', 'client_id'] as $field) {
                $table->unsignedBigInteger($field)->nullable();
            }
            $table->string('status')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();
        });
        (require database_path('migrations/2026_09_17_120000_create_yclients_marketplace_installations_table.php'))->up();
        (require database_path('migrations/2026_11_11_150000_add_webhook_user_id_to_yclients_marketplace_installations.php'))->up();

        foreach ([1, 2, 3] as $id) {
            DB::table('users')->insert(['id' => $id, 'uuid' => 'user-'.$id]);
            DB::table('accounts')->insert(['id' => 100 + $id, 'user_id' => $id, 'widget' => 'yclients', 'subdomain' => 'account'.$id]);
            DB::table('yclients_settings')->insert(['id' => 200 + $id, 'user_id' => $id, 'account_id' => 100 + $id]);
            DB::table('apps')->insert(['id' => 300 + $id, 'user_id' => $id, 'setting_id' => 200 + $id,
                'name' => 'yclients', 'resource_name' => Setting::$resource]);
        }
        MarketplaceInstallation::create(['id' => 1, 'salon_id' => 331981, 'application_id' => 51378,
            'user_id' => 2, 'setting_id' => 202, 'webhook_user_id' => 1, 'status' => 'active']);
        $this->allowBillingFor([1, 2, 3]);
    }

    public function test_old_webhook_writes_and_dispatches_only_for_the_new_owner(): void
    {
        DB::table('users')->where('id', 1)->update(['active' => false]);
        $this->allowBillingFor([2]);
        $this->sendRecord(1)->assertCreated();
        $this->assertSame(['yclients:webhook:record:2:331981'], $this->throttleKeys);
        $this->assertDatabaseHas('yclients_records', ['user_id' => 2, 'account_id' => 102, 'setting_id' => 202, 'record_id' => 42]);
        $this->assertDatabaseHas('yclients_clients', ['user_id' => 2, 'account_id' => 102, 'setting_id' => 202, 'client_id' => 900]);
        $this->assertDatabaseMissing('yclients_records', ['user_id' => 1]);
        $this->assertDatabaseMissing('yclients_clients', ['user_id' => 1]);
        $this->assertDatabaseHas('users', ['id' => 1, 'count_inputs' => 0]);
        $this->assertDatabaseHas('users', ['id' => 2, 'count_inputs' => 1]);
        Queue::assertPushed(RecordSend::class, fn (RecordSend $job): bool =>
            (int) $job->record->user_id === 2 && (int) $job->account->id === 102 && (int) $job->setting->id === 202);
        Queue::assertPushed(RecordSend::class, 1);
    }

    public function test_current_owner_webhook_remains_valid(): void
    {
        $this->sendRecord(2)->assertCreated();
        $this->assertDatabaseHas('yclients_records', ['user_id' => 2, 'record_id' => 42]);
    }

    public function test_unrelated_user_cannot_route_into_the_transferred_account(): void
    {
        $this->sendRecord(3)->assertForbidden();
        $this->assertDatabaseCount('yclients_records', 0);
        Queue::assertNothingPushed();
    }

    public function test_other_branches_keep_the_original_owner(): void
    {
        $this->sendRecord(1, 693652)->assertCreated();
        $this->assertDatabaseHas('yclients_records', ['user_id' => 1, 'account_id' => 101, 'company_id' => 693652]);
    }

    public function test_untransferred_installation_keeps_legacy_routing(): void
    {
        DB::table('yclients_marketplace_installations')->update(['webhook_user_id' => null]);
        $this->sendRecord(1)->assertCreated();
        $this->assertDatabaseHas('yclients_records', ['user_id' => 1, 'record_id' => 42]);
    }

    public function test_another_application_does_not_change_routing(): void
    {
        DB::table('yclients_marketplace_installations')->update(['application_id' => 999]);
        $this->sendRecord(1)->assertCreated();
        $this->assertDatabaseHas('yclients_records', ['user_id' => 1, 'record_id' => 42]);
    }

    #[DataProvider('inactiveStatuses')]
    public function test_inactive_transfer_cannot_fall_back_to_old_owner(string $status): void
    {
        DB::table('yclients_marketplace_installations')->update(['status' => $status]);
        $this->sendRecord(1)->assertForbidden();
        $this->assertDatabaseCount('yclients_records', 0);
        Queue::assertNothingPushed();
    }

    public static function inactiveStatuses(): array
    {
        return [['frozen'], ['uninstalled']];
    }

    public function test_destination_user_activity_is_checked(): void
    {
        DB::table('users')->where('id', 2)->update(['active' => false]);
        $this->sendRecord(1)->assertForbidden();
        Queue::assertNothingPushed();
    }

    public function test_destination_billing_access_is_checked(): void
    {
        $this->allowBillingFor([1]);
        $this->sendRecord(1)->assertForbidden();
        Queue::assertNothingPushed();
    }

    public function test_destination_setting_must_be_active_and_match_installation(): void
    {
        DB::table('yclients_settings')->where('id', 202)->update(['active' => false]);
        $this->sendRecord(1)->assertForbidden();
        DB::table('yclients_settings')->where('id', 202)->update(['active' => true]);
        DB::table('yclients_marketplace_installations')->update(['setting_id' => 201]);
        $this->sendRecord(1)->assertForbidden();
        Queue::assertNothingPushed();
    }

    public function test_repeated_deliveries_use_the_same_target_record(): void
    {
        $this->sendRecord(1)->assertCreated();
        $this->sendRecord(2)->assertCreated();
        $this->assertDatabaseCount('yclients_records', 1);
        $this->assertDatabaseCount('yclients_clients', 1);
    }

    private function sendRecord(int $routeUser, int $company = 331981)
    {
        return $this->postJson(route('yclients.hook', ['user' => 'user-'.$routeUser]), [
            'company_id' => $company, 'resource' => 'record', 'resource_id' => 42,
            'data' => ['id' => 42, 'client' => ['id' => 900]],
        ]);
    }

    private function allowBillingFor(array $users): void
    {
        $access = $this->createMock(WidgetSubscriptionAccessService::class);
        $access->method('canUse')->willReturnCallback(fn (User $user): bool => in_array((int) $user->id, $users, true));
        $this->app->instance(WidgetSubscriptionAccessService::class, $access);
    }
}
