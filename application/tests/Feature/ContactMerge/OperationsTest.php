<?php

namespace Tests\Feature\ContactMerge;

use App\Models\Billing\WidgetSubscription;
use App\Models\Integrations\ContactMerge\Operation;
use App\Models\Integrations\ContactMerge\Setting;
use App\Services\ContactMerge\Access;
use App\Services\ContactMerge\Api\AmoContactMergeService;
use App\Services\ContactMerge\Api\UnsupportedMergeField;
use App\Services\ContactMerge\Operations;
use App\Services\ContactMerge\TrialLimit;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OperationsTest extends TestCase
{
    private Operations $service;

    private Setting $setting;

    private AmoContactMergeService $api;

    private array $a;

    private array $b;

    private array $merged;

    private string $remoteState = 'original';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array', 'queue.connections.redis' => [
                'driver' => 'database', 'connection' => 'sqlite', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 240,
            ],
            'app.key' => 'base64:'.base64_encode(str_repeat('w', 32))]);
        DB::purge('sqlite');
        (require database_path('migrations/2023_08_26_142354_create_jobs_table.php'))->up();
        Schema::create('users', fn (Blueprint $t) => $t->id());
        Schema::create('accounts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('amo_account_id');
        });
        (require database_path('migrations/2026_12_17_120000_create_contact_merge_tables.php'))->up();
        (require database_path('migrations/2026_12_17_120100_create_contact_merge_discovery_tables.php'))->up();
        (require database_path('migrations/2026_12_28_190000_add_waiting_operation_to_contact_merge_discovery.php'))->up();
        (require database_path('migrations/2026_12_18_080000_add_archived_at_to_contact_merge_operations.php'))->up();
        DB::table('users')->insert(['id' => 1]);
        DB::table('accounts')->insert(['id' => 2, 'amo_account_id' => 42]);
        $this->setting = Setting::create(['user_id' => 1, 'account_id' => 2, 'active' => true, 'enabled' => true]);
        $access = Mockery::mock(Access::class);
        $access->shouldReceive('canRun')->andReturnUsing(fn ($setting) => $setting->enabled && $setting->active);
        $this->service = new Operations($access);
        $this->app->instance(Operations::class, $this->service);
        $this->api = Mockery::mock(AmoContactMergeService::class);
        $this->app->bind(AmoContactMergeService::class, fn () => $this->api);
        $this->a = ['id' => 101, 'account_id' => 42, 'name' => 'First', 'custom_fields_values' => [
            ['field_id' => 7, 'field_code' => 'EMAIL', 'values' => [['value' => 'test@example.org']]],
        ], '_embedded' => ['leads' => [['id' => 5]]]];
        $this->b = array_replace($this->a, ['id' => 202, 'name' => 'Second', '_embedded' => ['leads' => [['id' => 6]]]]);
        $this->merged = $this->a;
        $this->merged['_embedded']['leads'][] = ['id' => 6];
        $this->api->shouldReceive('contact')->andReturnUsing(function ($id) {
            if ($this->remoteState === 'merged') {
                return $id === 101 ? $this->merged : null;
            }

            return $id === 101 ? $this->a : $this->b;
        });
    }

    private function offer(): Operation
    {
        $this->service->candidate($this->setting, $this->a, $this->b, 'merge', 'scan', 1);

        return Operation::firstOrFail();
    }

    private function process(Operation $op): void
    {
        $this->travel(2)->minutes();
        $this->service->process($op->fresh());
    }

    private function compareAndSave(bool $timeout = false, bool $completeImmediately = false): void
    {
        $email = '{"VALUE":"test@example.org","DESCRIPTION":"WORK"}';
        $source = fn ($value) => ['values' => [['value' => $value]]];
        $this->api->shouldReceive('compare')->with(101, 202)->once()->andReturn([
            'NAME' => [101 => $source('First'), 202 => $source('Second')],
            'LEADS' => [101 => $source([5 => ['name' => 'A']]), 202 => $source([6 => ['name' => 'B']])],
            'cfv_7' => [101 => $source($email), 202 => $source($email)],
        ]);
        $this->api->shouldReceive('resultElement')->once()->passthru();
        $save = $this->api->shouldReceive('save')->with(101, 202, [
            'ID' => 101, 'NAME' => 'First', 'LEADS' => [5, 6], 'cfv' => [7 => [$email]],
        ])->once();
        if ($timeout) {
            $save->andThrow(new \RuntimeException('timeout'));
        } else {
            $save->andReturnUsing(function () use ($completeImmediately) {
                if ($completeImmediately) {
                    $this->remoteState = 'merged';
                }

                return ['job_id' => 'receipt'];
            });
        }
    }

    public function test_worker_confirms_merge_and_undo_without_a_scheduler_tick(): void
    {
        $this->travelTo(now()->startOfSecond());
        $this->compareAndSave(completeImmediately: true);
        $hash = str_repeat('f', 40);
        $this->api->shouldReceive('mergeEvent')->twice()->andReturn(['event_id' => 'evt', 'unmerge_hash' => $hash]);
        $this->api->shouldReceive('unmerge')->with($hash)->once()->andReturnUsing(function () {
            $this->remoteState = 'original';

            return ['job_id' => 'undo-receipt'];
        });
        DB::beginTransaction();
        $this->offer();
        $this->assertDatabaseCount('jobs', 0);
        DB::rollBack();
        $op = $this->offer();
        $this->offer();
        $this->assertDatabaseCount('jobs', 1);
        $worker = $this->app->make('queue.worker');
        $options = new WorkerOptions(sleep: 0);
        $worker->runNextJob('redis', 'default', $options);
        $this->assertSame('merged', $op->fresh()->status);
        $this->assertDatabaseCount('jobs', 0);

        DB::beginTransaction();
        $this->assertSame(1, $this->service->queueUndo($this->setting, [$op->id]));
        $this->assertDatabaseCount('jobs', 0);
        DB::rollBack();
        $this->assertSame(1, $this->service->queueUndo($this->setting, [$op->id]));
        $this->assertSame(0, $this->service->queueUndo($this->setting, [$op->id]));
        $this->assertDatabaseCount('jobs', 1);
        $worker->runNextJob('redis', 'default', $options);
        $this->assertSame('undone', $op->fresh()->status);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_worker_honours_configured_delay_and_only_rechecks_an_asynchronous_merge(): void
    {
        $this->travelTo(now()->startOfSecond());
        $this->setting->update(['settings' => ['delay_seconds' => 10]]);
        $op = $this->offer();
        $this->compareAndSave();
        $this->api->shouldReceive('mergeEvent')->once()->andReturn(['event_id' => 'evt', 'unmerge_hash' => null]);
        $worker = $this->app->make('queue.worker');
        $options = new WorkerOptions(sleep: 0);
        $worker->runNextJob('redis', 'default', $options);
        $this->assertSame('queued', $op->fresh()->status);
        $this->travel(10)->seconds();
        $worker->runNextJob('redis', 'default', $options);
        $op->refresh();
        $this->assertSame('verifying', $op->status);
        $this->assertSame(now()->addSeconds(2)->timestamp, $op->due_at->timestamp);
        $this->assertDatabaseCount('jobs', 1);
        $this->remoteState = 'merged';
        $this->travel(2)->seconds();
        $worker->runNextJob('redis', 'default', $options);
        $this->assertSame('merged', $op->fresh()->status);
        $this->assertDatabaseCount('jobs', 0);
    }

    private function trialWith99Merges(): WidgetSubscription
    {
        Schema::create('apps', fn (Blueprint $t) => $t->id());
        (require database_path('migrations/2026_06_14_020000_create_manual_subscription_tables.php'))->up();
        $subscription = WidgetSubscription::create(['user_id' => 1, 'widget' => 'contact-merge',
            'status' => WidgetSubscription::STATUS_TRIAL, 'starts_at' => today()->subDays(2), 'ends_at' => today()->addDays(5)]);
        DB::table('contact_merge_operations')->insert(array_map(fn ($i) => [
            'setting_id' => $this->setting->id, 'account_id' => 2, 'amo_account_id' => 42,
            'primary_id' => 1000 + $i, 'secondary_id' => 2000 + $i, 'source' => 'webhook', 'reasons' => '["email"]',
            'status' => 'merged', 'submitted_at' => now()->subDay(), 'archived_at' => now(),
        ], range(1, 99)));

        return $subscription;
    }

    public function test_last_trial_slot_survives_timeout_verification_undo_and_archiving(): void
    {
        $op = $this->offer();
        $this->trialWith99Merges();
        $this->assertSame(1, TrialLimit::remaining($this->setting));
        $this->compareAndSave(true);
        $this->process($op);
        $this->assertSame('verifying', $op->fresh()->status);
        $this->assertSame(0, TrialLimit::remaining($this->setting));

        $this->setting->update(['settings' => ['auto_enabled' => true]]);
        $this->service->candidate($this->setting, array_replace($this->a, ['id' => 303]),
            array_replace($this->b, ['id' => 404]), 'merge', 'webhook');
        $extra = Operation::latest('id')->firstOrFail();
        $this->process($extra);
        $this->assertSame('skipped', $extra->fresh()->status);
        $this->assertSame(TrialLimit::EXHAUSTED, $extra->fresh()->detail);
        $this->assertNull($extra->fresh()->dedup_key);
        $this->assertNull($extra->fresh()->submitted_at);

        $this->remoteState = 'merged';
        $hash = str_repeat('b', 40);
        $this->api->shouldReceive('mergeEvent')->twice()->andReturn(['event_id' => 'evt', 'unmerge_hash' => $hash]);
        $this->process($op);
        $this->assertSame('merged', $op->fresh()->status);
        $this->assertSame(1, $this->service->queueUndo($this->setting, [$op->id]));
        $this->assertSame(0, TrialLimit::remaining($this->setting));
        $this->api->shouldReceive('unmerge')->once()->andReturn(['job_id' => 'undo']);
        $this->process($op);
        $this->assertSame(0, TrialLimit::remaining($this->setting));
        $this->remoteState = 'original';
        $this->process($op);
        $this->assertSame('undone', $op->fresh()->status);
        $this->assertSame(0, TrialLimit::remaining($this->setting));
    }

    public function test_competing_submission_during_comparison_blocks_save_until_upgrade(): void
    {
        $op = $this->offer();
        $subscription = $this->trialWith99Merges();
        $this->api->shouldReceive('compare')->once()->andReturnUsing(function () {
            Operation::create(['setting_id' => $this->setting->id, 'account_id' => 2, 'amo_account_id' => 42,
                'primary_id' => 303, 'secondary_id' => 404, 'source' => 'webhook', 'reasons' => ['email'],
                'status' => 'verifying', 'submitted_at' => now()]);

            return [];
        });
        $this->api->shouldReceive('resultElement')->once()->andReturn([]);
        $this->process($op);
        $this->assertSame(TrialLimit::EXHAUSTED, $op->fresh()->detail);
        $this->assertNull($op->fresh()->submitted_at);
        $this->assertDatabaseCount('contact_merge_claims', 0);
        Operation::where('status', 'verifying')->update(['status' => 'review']);
        $this->assertSame(0, TrialLimit::remaining($this->setting));

        $subscription->update(['status' => WidgetSubscription::STATUS_ACTIVE]);
        $this->assertNull(TrialLimit::remaining($this->setting));
        $this->offer();
        $paid = Operation::latest('id')->firstOrFail();
        $this->compareAndSave();
        $this->process($paid);
        $this->assertSame('receipt', $paid->fresh()->job_id);
    }

    public function test_ambiguous_post_is_verified_without_resubmission_and_undo_excludes_pair(): void
    {
        $op = $this->offer();
        $this->offer();
        $this->assertSame(1, Operation::count());
        $this->compareAndSave(true);
        $this->process($op);
        $this->assertSame('verifying', $op->fresh()->status);
        $this->assertSame(2, DB::table('contact_merge_claims')->count());
        $this->assertStringNotContainsString('test@example.org', DB::table('contact_merge_operations')->value('before'));
        $this->process($op);
        $this->assertSame('verifying', $op->fresh()->status);
        $this->remoteState = 'merged';
        $hash = str_repeat('a', 40);
        $this->api->shouldReceive('mergeEvent')->twice()->andReturn(['event_id' => 'evt', 'unmerge_hash' => $hash]);
        $this->process($op);
        $this->assertSame('merged', $op->fresh()->status);
        $this->assertNotSame($hash, DB::table('contact_merge_operations')->value('unmerge_hash'));
        $this->assertSame(0, DB::table('contact_merge_claims')->count());
        $this->assertSame(1, $this->service->queueUndo($this->setting, [$op->id]));
        $this->api->shouldReceive('unmerge')->with($hash)->once()->andReturn(['job_id' => 'undo-receipt']);
        $this->process($op);
        $this->assertSame('undo_verifying', $op->fresh()->status);
        $this->remoteState = 'original';
        $this->process($op);
        $this->assertSame('undone', $op->fresh()->status);
        $this->assertSame(2, count($op->fresh()->restored));
        $this->assertSame(1, DB::table('contact_merge_exclusions')->count());
        $this->service->candidate($this->setting, $this->b, $this->a, 'analyze', 'scan', 2);
        $this->assertSame(1, Operation::count());
    }

    public function test_missing_lead_after_merge_requires_review(): void
    {
        $op = $this->offer();
        $this->compareAndSave();
        $this->process($op);
        $this->assertSame([5, 6], $op->fresh()->before['expected']['leads']);
        $this->remoteState = 'merged';
        $this->merged['_embedded']['leads'] = [['id' => 5]];
        $this->api->shouldReceive('mergeEvent')->once()->andReturn(['event_id' => 'evt', 'unmerge_hash' => str_repeat('a', 40)]);
        $this->process($op);
        $this->assertSame('review', $op->fresh()->status);
        $this->assertSame(2, DB::table('contact_merge_claims')->count());
    }

    public function test_overlapping_pair_is_held_while_post_is_pending(): void
    {
        $op = $this->offer();
        $this->compareAndSave();
        $this->process($op);
        $blocked = $this->service->candidate($this->setting, $this->a, array_replace($this->b, ['id' => 303]), 'merge', 'scan');
        $this->assertSame($op->id, $blocked->id);
        $this->assertFalse($blocked->wasRecentlyCreated);
        $this->assertSame(1, Operation::count());
        $this->assertSame(2, DB::table('contact_merge_claims')->count());
        $this->travel(35)->minutes();
        $this->service->process($op->fresh());
        $this->assertSame('review', $op->fresh()->status);
        $this->assertSame(2, DB::table('contact_merge_claims')->count());
        $this->assertNull($this->service->candidate($this->setting, $this->a, array_replace($this->b, ['id' => 303]), 'merge', 'scan'));
    }

    public function test_subscription_loss_or_account_rebinding_prevents_any_write(): void
    {
        $op = $this->offer();
        $this->setting->update(['active' => false]);
        $this->process($op);
        $this->assertSame('skipped', $op->fresh()->status);
        $this->assertNull($op->fresh()->dedup_key);
        $this->setting->update(['active' => true]);
        $this->offer();
        $next = Operation::latest('id')->first();
        DB::table('accounts')->update(['amo_account_id' => 9001]);
        $this->process($next);
        $this->assertSame('skipped', $next->fresh()->status);
        $this->assertSame(0, Operation::forSetting($this->setting->fresh())->count());
    }

    public function test_field_change_before_send_cancels_candidate(): void
    {
        $op = $this->offer();
        $this->b['custom_fields_values'] = [];
        $this->process($op);
        $this->assertSame('skipped', $op->fresh()->status);
        $this->assertSame('У контактов больше нет совпадения по полям поиска.', $op->fresh()->detail);
        $this->assertSame(0, DB::table('contact_merge_claims')->count());
    }

    public function test_overlapping_row_queued_by_an_older_worker_names_the_confirmed_winner(): void
    {
        $op = $this->offer();
        $legacy = Operation::create(['setting_id' => $this->setting->id, 'account_id' => 2, 'amo_account_id' => 42,
            'primary_id' => 202, 'secondary_id' => 303, 'status' => 'queued', 'source' => 'scan', 'reasons' => ['email'], 'due_at' => now()]);
        $this->compareAndSave(completeImmediately: true);
        $this->api->shouldReceive('mergeEvent')->once()->andReturn(['event_id' => 'confirmed', 'unmerge_hash' => null]);
        $this->service->process($op);
        $this->service->process($legacy);
        $this->assertSame('merged', $op->fresh()->status);
        $this->assertSame('skipped', $legacy->fresh()->status);
        $this->assertSame('Контакт №202 уже объединён с №101.', $legacy->fresh()->detail);
        $this->assertNull($legacy->fresh()->submitted_at);
    }

    #[DataProvider('preparationErrors')]
    public function test_preparation_failure_records_only_a_safe_reason(\Throwable $error, string $message): void
    {
        $op = $this->offer();
        $this->api->shouldReceive('compare')->with(101, 202)->once()->andReturn([]);
        $this->api->shouldReceive('resultElement')->once()->andThrow($error);
        $this->api->shouldNotReceive('save');
        $this->process($op);

        $op->refresh();
        $this->assertSame('failed', $op->status);
        $this->assertNull($op->submitted_at);
        $this->assertSame($message, $op->detail);
        $this->assertSame(0, DB::table('contact_merge_claims')->count());
    }

    public static function preparationErrors(): array
    {
        $unknownField = 'Склейка остановлена до отправки. Не удалось сверить поле с данными amoCRM.';

        return [
            'mismatched linked deals' => [new UnsupportedMergeField('LEADS'),
                'Склейка остановлена до отправки. При сверке не совпали данные о связанных сделках.'],
            'custom field ID' => [new UnsupportedMergeField('cfv_12345'),
                'Склейка остановлена до отправки. Не удалось сверить поле cfv_12345 с данными amoCRM.'],
            'system field' => [new UnsupportedMergeField('TAGS'),
                'Склейка остановлена до отправки. Не удалось сверить поле TAGS с данными amoCRM.'],
            'field with trailing data' => [new UnsupportedMergeField("cfv_123\nexample@example.test"), $unknownField],
            'arbitrary uppercase key' => [new UnsupportedMergeField('PRIVATE_TOKEN'), $unknownField],
            'unrelated exception' => [new \DomainException('example@example.test'),
                'Не удалось подготовить операцию. Проверьте доступ и формат полей amoCRM.'],
        ];
    }
}
