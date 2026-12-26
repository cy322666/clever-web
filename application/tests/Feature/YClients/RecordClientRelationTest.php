<?php

namespace Tests\Feature\YClients;

use App\Models\Integrations\YClients\Client;
use App\Models\Integrations\YClients\Record;
use App\Models\Integrations\YClients\ResponsibleMapping;
use App\Models\Integrations\YClients\Setting;
use App\Models\Core\Account;
use App\Models\User;
use App\Http\Controllers\Api\YClientsController;
use App\Jobs\YClients\RecordSend;
use App\Models\amoCRM\Staff;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class RecordClientRelationTest extends TestCase
{
    public function test_record_scoped_client_is_filtered_by_tenant_and_company(): void
    {
        $expectedClient = Client::query()->create([
            'client_id' => 100500,
            'company_id' => 10,
            'user_id' => 1,
            'account_id' => 11,
            'setting_id' => 111,
            'name' => 'Expected',
        ]);

        Client::query()->create([
            'client_id' => 100500,
            'company_id' => 10,
            'user_id' => 1,
            'account_id' => 12,
            'setting_id' => 111,
            'name' => 'Wrong account',
        ]);

        Client::query()->create([
            'client_id' => 100500,
            'company_id' => 99,
            'user_id' => 1,
            'account_id' => 11,
            'setting_id' => 111,
            'name' => 'Wrong company',
        ]);

        $record = Record::query()->create([
            'record_id' => 1,
            'client_id' => 100500,
            'company_id' => 10,
            'user_id' => 1,
            'account_id' => 11,
            'setting_id' => 111,
            'status' => Record::STATUS_PENDING,
        ]);

        $record->refresh();

        $resolvedClient = $record->scopedClient();

        $this->assertNotNull($resolvedClient);
        $this->assertSame($expectedClient->id, $resolvedClient->id);
    }

    public function test_record_detects_lead_owned_by_another_yclients_record(): void
    {
        Record::query()->create([
            'record_id' => 1001,
            'client_id' => 100500,
            'company_id' => 10,
            'lead_id' => 555,
            'user_id' => 1,
            'account_id' => 11,
            'setting_id' => 111,
        ]);

        $record = Record::query()->create([
            'record_id' => 1002,
            'client_id' => 100500,
            'company_id' => 10,
            'lead_id' => 555,
            'user_id' => 1,
            'account_id' => 11,
            'setting_id' => 111,
        ]);

        $this->assertTrue($record->isLeadOwnedByAnotherYClientsRecord());
        $this->assertSame(1001, $record->leadOwnerRecord()?->record_id);
    }

    public function test_record_allows_same_yclients_record_duplicates_to_share_lead(): void
    {
        Record::query()->create([
            'record_id' => 1001,
            'client_id' => 100500,
            'company_id' => 10,
            'lead_id' => 555,
            'user_id' => 1,
            'account_id' => 11,
            'setting_id' => 111,
        ]);

        $record = Record::query()->create([
            'record_id' => 1001,
            'client_id' => 100500,
            'company_id' => 10,
            'lead_id' => 555,
            'user_id' => 1,
            'account_id' => 11,
            'setting_id' => 111,
        ]);

        $this->assertFalse($record->isLeadOwnedByAnotherYClientsRecord());
    }

    public function test_failed_export_scope_selects_errors_without_pending_by_default(): void
    {
        $failed = Record::query()->create([
            'record_id' => 1001,
            'client_id' => 100500,
            'company_id' => 10,
            'user_id' => 1,
            'account_id' => 11,
            'setting_id' => 111,
            'status' => Record::STATUS_FAILED,
        ]);

        $failedWithMessage = Record::query()->create([
            'record_id' => 1002,
            'client_id' => 100500,
            'company_id' => 10,
            'user_id' => 1,
            'account_id' => 11,
            'setting_id' => 111,
            'status' => Record::STATUS_PENDING,
            'error_message' => 'amoCRM error',
        ]);

        Record::query()->create([
            'record_id' => 1003,
            'client_id' => 100500,
            'company_id' => 10,
            'user_id' => 1,
            'account_id' => 11,
            'setting_id' => 111,
            'status' => Record::STATUS_PENDING,
        ]);

        Record::query()->create([
            'record_id' => 1004,
            'client_id' => 100500,
            'company_id' => 10,
            'user_id' => 1,
            'account_id' => 11,
            'setting_id' => 111,
            'status' => Record::STATUS_SUCCESS,
        ]);

        $ids = Record::query()->failedExport()->pluck('id')->all();

        $this->assertSame([$failed->id, $failedWithMessage->id], $ids);
    }

    public function test_failed_export_scope_can_include_pending_records(): void
    {
        $failed = Record::query()->create([
            'record_id' => 1001,
            'client_id' => 100500,
            'company_id' => 10,
            'user_id' => 1,
            'account_id' => 11,
            'setting_id' => 111,
            'status' => Record::STATUS_FAILED,
        ]);

        $pending = Record::query()->create([
            'record_id' => 1002,
            'client_id' => 100500,
            'company_id' => 10,
            'user_id' => 1,
            'account_id' => 11,
            'setting_id' => 111,
            'status' => Record::STATUS_PENDING,
        ]);

        Record::query()->create([
            'record_id' => 1003,
            'client_id' => 100500,
            'company_id' => 10,
            'user_id' => 1,
            'account_id' => 11,
            'setting_id' => 111,
            'status' => Record::STATUS_SUCCESS,
        ]);

        $ids = Record::query()->failedExport(true)->pluck('id')->all();

        $this->assertSame([$failed->id, $pending->id], $ids);
    }

    public function test_pending_mapped_fields_update_scope_skips_successfully_updated_records(): void
    {
        $pending = Record::query()->create([
            'record_id' => 1001,
            'user_id' => 1,
            'account_id' => 11,
            'setting_id' => 111,
        ]);
        $failed = Record::query()->create([
            'record_id' => 1002,
            'user_id' => 1,
            'account_id' => 11,
            'setting_id' => 111,
            'mapped_fields_update_error' => 'failed',
        ]);
        Record::query()->create([
            'record_id' => 1003,
            'user_id' => 1,
            'account_id' => 11,
            'setting_id' => 111,
            'mapped_fields_updated_at' => now(),
        ]);

        $this->assertSame(
            [$pending->id, $failed->id],
            Record::query()->pendingMappedFieldsUpdate()->orderBy('id')->pluck('id')->all()
        );
        $this->assertCount(3, Record::query()->pendingMappedFieldsUpdate(true)->get());
    }

    public function test_setting_resolves_active_amo_responsible_by_branch_and_created_user(): void
    {
        Staff::query()->create([
            'user_id' => 1,
            'staff_id' => 9001,
            'name' => 'Менеджер amoCRM',
            'active' => true,
        ]);

        $setting = new Setting([
            'user_id' => 1,
        ]);
        $setting->id = 111;

        ResponsibleMapping::query()->create([
            'setting_id' => 111,
            'amo_user_id' => 9001,
            'yc_user_keys' => ['10:4321', '10:4322'],
            'active' => true,
        ]);

        $matchingRecord = new Record([
            'company_id' => 10,
            'created_user_id' => 4321,
        ]);
        $secondMatchingRecord = new Record([
            'company_id' => 10,
            'created_user_id' => 4322,
        ]);
        $otherBranchRecord = new Record([
            'company_id' => 99,
            'created_user_id' => 4321,
        ]);

        $this->assertSame(9001, $setting->responsibleUserIdForRecord($matchingRecord));
        $this->assertSame(9001, $setting->responsibleUserIdForRecord($secondMatchingRecord));
        $this->assertNull($setting->responsibleUserIdForRecord($otherBranchRecord));
    }

    public function test_setting_uses_default_responsible_when_creator_mapping_is_missing(): void
    {
        Staff::query()->create([
            'user_id' => 1,
            'staff_id' => 9001,
            'name' => 'Ответственный по умолчанию',
            'active' => true,
        ]);

        $setting = new Setting([
            'user_id' => 1,
            'default_responsible_user_id' => 9001,
        ]);
        $setting->id = 111;

        $record = new Record([
            'company_id' => 10,
            'created_user_id' => 4321,
        ]);

        $this->assertSame(9001, $setting->responsibleUserIdForRecord($record));
    }

    public function test_setting_ignores_inactive_default_responsible(): void
    {
        Staff::query()->create([
            'user_id' => 1,
            'staff_id' => 9001,
            'name' => 'Уволенный пользователь',
            'active' => false,
        ]);

        $setting = new Setting([
            'user_id' => 1,
            'default_responsible_user_id' => 9001,
        ]);
        $setting->id = 111;

        $record = new Record([
            'company_id' => 10,
            'created_user_id' => 4321,
        ]);

        $this->assertNull($setting->responsibleUserIdForRecord($record));
    }

    public function test_mapping_reports_yclients_users_reserved_by_other_amo_users(): void
    {
        $first = ResponsibleMapping::query()->create([
            'setting_id' => 111,
            'amo_user_id' => 9001,
            'yc_user_keys' => ['10:4321', '10:4322'],
            'active' => true,
        ]);
        ResponsibleMapping::query()->create([
            'setting_id' => 111,
            'amo_user_id' => 9002,
            'yc_user_keys' => ['10:4323', '20:5001'],
            'active' => true,
        ]);

        $this->assertSame(['10:4323', '20:5001'], $first->reservedUserKeysByOtherMappings());
    }

    public function test_prune_records_command_deletes_only_records_older_than_retention(): void
    {
        config(['cache.yclients_lock_store' => 'array', 'queue.default' => 'sync']);
        $oldRecord = Record::query()->create([
            'record_id' => 1001,
            'status' => Record::STATUS_SUCCESS,
            'client_id' => 100500,
            'company_id' => 10,
            'user_id' => 1,
            'account_id' => 11,
            'setting_id' => 111,
        ]);
        $oldRecord->forceFill([
            'created_at' => now()->subDays(6),
            'updated_at' => now()->subDays(6),
        ])->save();

        $freshRecord = Record::query()->create([
            'record_id' => 1002,
            'status' => Record::STATUS_SUCCESS,
            'client_id' => 100500,
            'company_id' => 10,
            'user_id' => 1,
            'account_id' => 11,
            'setting_id' => 111,
        ]);
        $freshRecord->forceFill([
            'created_at' => now()->subDays(4),
            'updated_at' => now()->subDays(4),
        ])->save();

        $recentlyUpdatedOldRecord = Record::query()->create([
            'record_id' => 1003,
            'status' => Record::STATUS_SUCCESS,
            'client_id' => 100500,
            'company_id' => 10,
            'user_id' => 1,
            'account_id' => 11,
            'setting_id' => 111,
        ]);
        $recentlyUpdatedOldRecord->forceFill([
            'created_at' => now()->subDays(20),
            'updated_at' => now()->subDay(),
        ])->save();

        $futureAppointmentOldRecord = Record::query()->create([
            'record_id' => 1004,
            'status' => Record::STATUS_SUCCESS,
            'client_id' => 100500,
            'company_id' => 10,
            'user_id' => 1,
            'account_id' => 11,
            'setting_id' => 111,
            'datetime' => now()->addDay(),
        ]);
        $futureAppointmentOldRecord->forceFill([
            'created_at' => now()->subDays(20),
            'updated_at' => now()->subDays(20),
        ])->save();

        $this->artisan('yc:prune-records', ['--days' => 5, '--chunk' => 1])
            ->assertSuccessful();

        $this->assertDatabaseMissing('yclients_records', ['id' => $oldRecord->id]);
        $this->assertDatabaseHas('yclients_records', ['id' => $freshRecord->id]);
        $this->assertDatabaseHas('yclients_records', ['id' => $recentlyUpdatedOldRecord->id]);
        $this->assertDatabaseHas('yclients_records', ['id' => $futureAppointmentOldRecord->id]);
    }

    public function test_yclients_delete_webhook_marks_record_deleted_without_erasing_existing_lead_link(): void
    {
        Queue::fake();

        $user = User::withoutEvents(fn() => User::query()->create([
            'uuid' => (string)Str::uuid(),
            'name' => 'YClients user',
            'email' => 'yc@example.test',
            'password' => 'secret',
            'active' => true,
        ]));

        $account = Account::query()->forceCreate([
            'user_id' => $user->id,
            'subdomain' => 'test',
            'active' => true,
            'widget' => 'yclients',
        ]);

        Setting::query()->create([
            'user_id' => $user->id,
            'account_id' => $account->id,
            'active' => true,
            'status_id_delete' => '9955494.143',
        ]);

        $record = Record::query()->create([
            'record_id' => 1792150137,
            'client_id' => 360604959,
            'company_id' => 331981,
            'lead_id' => 33073703,
            'user_id' => $user->id,
            'account_id' => $account->id,
            'setting_id' => 1,
            'staff_name' => 'Дашкова Екатерина Вадимовна',
            'datetime' => now()->addDay(),
            'attendance' => 0,
            'status' => Record::STATUS_SUCCESS,
        ]);

        $request = Request::create('/api/yclients/hook/' . $user->uuid, 'POST', [
            'company_id' => 331981,
            'resource' => 'record',
            'resource_id' => 1792150137,
            'status' => 'delete',
            'data' => [
                'id' => 1792150137,
                'deleted' => true,
            ],
        ]);

        $response = YClientsController::record($user->fresh(), $request);

        $this->assertSame(201, $response->getStatusCode());

        $record->refresh();

        $this->assertSame(3, (int)$record->attendance);
        $this->assertSame(33073703, (int)$record->lead_id);
        $this->assertSame('Дашкова Екатерина Вадимовна', $record->staff_name);
        $this->assertSame(Record::STATUS_PENDING, $record->status);

        $event = \App\Models\Integrations\YClients\RecordEvent::query()->sole();
        $this->assertSame((int) $record->id, (int) $event->record_id);
        $this->assertSame(3, (int) $event->record_snapshot['attendance']);
        $this->assertSame('delete', $event->payload['status']);

        Queue::assertPushed(
            RecordSend::class,
            fn(RecordSend $job): bool => $job->record->id === $record->id
                && $job->account->id === $account->id
                && $job->setting->id === 1
                && $job->eventId === (int) $event->id
        );
    }

    public function test_non_record_webhooks_skip_binding_logging_and_throttling(): void
    {
        Redis::shouldReceive('connection')->never();
        Queue::fake();
        DB::enableQueryLog();

        foreach (['goods_operations_consumable', 'finances_operation', 'client', 'staff', 'service', 'good', 'unknown', [], null] as $resource) {
            $this->postJson('/api/yclients/hook/unbound', [
                'resource' => $resource, 'company_id' => 100, 'resource_id' => 50,
                'data' => ['record_id' => 25],
            ])->assertOk()->assertHeaderMissing('X-RateLimit-Limit');
        }

        $this->assertSame([], DB::getQueryLog());
        Queue::assertNothingPushed();
    }

    public function test_record_limit_ignores_stock_events_and_is_scoped_to_owner_and_company(): void
    {
        Queue::fake();
        config(['services.yclients.marketplace_application_id' => 0]);
        Schema::table('users', fn (Blueprint $table) => $table->integer('count_inputs')->default(0));
        Schema::table('accounts', fn (Blueprint $table) => $table->string('oauth_connector')->nullable());
        Schema::create('workflows', function (Blueprint $table): void {
            $table->id();
            $table->boolean('is_active');
            $table->string('trigger_type');
            $table->string('trigger_model_type');
            $table->string('trigger_event');
            $table->softDeletes();
        });
        (require database_path('migrations/2026_04_05_120000_create_api_requests_table.php'))->up();
        (require database_path('migrations/2026_06_14_020000_create_manual_subscription_tables.php'))->up();
        foreach ([1, 2] as $id) {
            DB::table('users')->insert(['id' => $id, 'uuid' => "user-$id", 'active' => true]);
            DB::table('widget_subscriptions')->insert(['user_id' => $id, 'widget' => 'yclients']);
            DB::table('accounts')->insert([
                'id' => $id, 'user_id' => $id, 'widget' => 'yclients', 'oauth_connector' => Account::CONNECTOR_WIDGET,
            ]);
            DB::table('yclients_settings')->insert(['user_id' => $id, 'account_id' => $id, 'active' => true]);
        }

        $counts = [];
        $redis = \Mockery::mock();
        $redis->shouldReceive('eval')->andReturnUsing(function ($script, $keys, $key, $now, $start, $seconds, $limit) use (&$counts) {
            $this->assertSame(60, $seconds);
            $this->assertSame(60, $limit);
            $hits = $counts[$key] = ($counts[$key] ?? 0) + 1;

            return [$hits <= $limit, $start + $seconds, $limit - $hits];
        });
        Redis::shouldReceive('connection')->with('cache')->andReturn($redis);

        $url = '/api/yclients/hook/user-1';
        $record = ['resource' => 'record', 'company_id' => 10, 'resource_id' => 101, 'data' => ['attendance' => 1]];
        DB::enableQueryLog();
        $this->postJson($url, $record)->assertCreated()->assertHeader('X-RateLimit-Remaining', 59);
        DB::disableQueryLog();
        $sql = array_column(DB::getQueryLog(), 'query');
        $this->assertCount(1, preg_grep('/from "users"/', $sql));
        $this->assertCount(1, preg_grep('/from "widget_subscriptions"/', $sql));
        $this->assertCount(1, preg_grep('/select exists .*sqlite_master.*yclients_record_events/', $sql));

        for ($i = 1; $i < 60; $i++) {
            $this->postJson($url, ['resource' => 'goods_operations_consumable'] + $record)->assertOk();
            $this->postJson($url, $record)->assertCreated()->assertHeader('X-RateLimit-Remaining', 59 - $i);
        }
        $this->postJson($url, ['resource' => 'client'] + $record)->assertOk();
        $this->postJson($url, ['company_id' => '10'] + $record)->assertTooManyRequests()->assertHeader('Retry-After');
        $this->postJson($url, ['company_id' => 11] + $record)->assertCreated()->assertHeader('X-RateLimit-Remaining', 59);
        $this->postJson('/api/yclients/hook/user-2', ['resource' => null] + $record)
            ->assertCreated()->assertHeader('X-RateLimit-Remaining', 59);

        // A transferred branch can still receive events on its previous owner's URL.
        (require database_path('migrations/2026_09_17_120000_create_yclients_marketplace_installations_table.php'))->up();
        (require database_path('migrations/2026_11_11_150000_add_webhook_user_id_to_yclients_marketplace_installations.php'))->up();
        DB::table('yclients_marketplace_installations')->insert([
            'user_id' => 1, 'setting_id' => 1, 'webhook_user_id' => 2, 'salon_id' => 10, 'application_id' => 123,
        ]);
        config(['services.yclients.marketplace_application_id' => 123]);
        $this->postJson('/api/yclients/hook/user-2', $record)->assertTooManyRequests();

        $this->assertSame([62, 1, 1], array_values($counts));
        $this->assertDatabaseCount('api_requests', 64);
        $this->assertDatabaseCount('yclients_record_events', 62);
        $this->assertDatabaseHas('users', ['id' => 1, 'count_inputs' => 61]);
        $this->assertDatabaseHas('users', ['id' => 2, 'count_inputs' => 1]);
        $this->assertDatabaseHas('api_requests', [
            'status_code' => 429, 'user_uuid' => 'user-1',
            'route_name' => 'yclients.hook', 'path' => '/api/yclients/hook/user-2',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');

        DB::purge('sqlite');
        DB::reconnect('sqlite');
        (require database_path('migrations/2026_11_11_210000_create_yclients_record_events_table.php'))->up();

        Schema::create('users', function (Blueprint $table) {
            $table->increments('id');
            $table->string('uuid')->nullable();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('accounts', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedBigInteger('user_id');
            $table->string('subdomain')->nullable();
            $table->boolean('active')->default(false);
            $table->string('widget')->nullable();
            $table->integer('created_at')->nullable();
        });

        Schema::create('apps', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->string('resource_name')->nullable();
            $table->unsignedBigInteger('setting_id')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->timestamps();
        });

        Schema::create('yclients_settings', function (Blueprint $table) {
            $table->increments('id');
            $table->boolean('active')->default(false);
            $table->string('status_id_delete')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('account_id');
            $table->timestamps();
        });

        Schema::create('yclients_clients', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('client_id');
            $table->integer('company_id')->nullable();
            $table->integer('contact_id')->nullable();
            $table->string('name')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->string('visits')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('account_id');
            $table->unsignedBigInteger('setting_id');
            $table->timestamps();
        });

        Schema::create('yclients_records', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('record_id')->nullable();
            $table->integer('client_id')->nullable();
            $table->integer('company_id')->nullable();
            $table->integer('lead_id')->nullable();
            $table->string('staff_name')->nullable();
            $table->integer('attendance')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('account_id');
            $table->unsignedBigInteger('setting_id');
            $table->string('status')->nullable();
            $table->text('error_message')->nullable();
            $table->string('lead_fields_replay_status')->nullable();
            $table->timestamp('lead_fields_replayed_at')->nullable();
            $table->text('lead_fields_replay_error')->nullable();
            $table->timestamp('mapped_fields_updated_at')->nullable();
            $table->text('mapped_fields_update_error')->nullable();
            $table->timestamp('datetime')->nullable();
            $table->timestamps();
        });

        Schema::create('amocrm_staffs', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('staff_id');
            $table->string('name')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('yclients_responsible_mappings', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedBigInteger('setting_id');
            $table->unsignedBigInteger('amo_user_id');
            $table->json('yc_user_keys')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('yclients_records');
        Schema::dropIfExists('yclients_clients');
        Schema::dropIfExists('amocrm_staffs');
        Schema::dropIfExists('yclients_responsible_mappings');

        parent::tearDown();
    }
}
