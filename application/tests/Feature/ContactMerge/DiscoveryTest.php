<?php

namespace Tests\Feature\ContactMerge;

use App\Jobs\ContactMerge\RefreshContact;
use App\Jobs\ContactMerge\ScanContacts;
use App\Models\Billing\WidgetSubscription;
use App\Models\Integrations\ContactMerge\Operation;
use App\Models\Integrations\ContactMerge\Setting;
use App\Services\ContactMerge\Access;
use App\Services\ContactMerge\Api\AmoContactMergeService;
use App\Services\ContactMerge\Discovery;
use App\Services\ContactMerge\Operations;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class DiscoveryTest extends TestCase
{
    private Setting $setting;

    private AmoContactMergeService $api;

    private Discovery $service;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.foreign_key_constraints' => true,
            'app.key' => 'base64:'.base64_encode(str_repeat('d', 32)),
        ]);
        DB::purge('sqlite');
        Queue::fake();
        Schema::create('users', fn (Blueprint $t) => $t->id());
        Schema::create('accounts', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('user_id');
            $t->unsignedBigInteger('amo_account_id');
            $t->string('subdomain');
        });
        (require database_path('migrations/2026_12_17_120000_create_contact_merge_tables.php'))->up();
        (require database_path('migrations/2026_12_17_120100_create_contact_merge_discovery_tables.php'))->up();
        (require database_path('migrations/2026_12_18_120000_add_merge_limit_to_contact_merge_scans.php'))->up();
        (require database_path('migrations/2026_12_28_190000_add_waiting_operation_to_contact_merge_discovery.php'))->up();
        DB::table('users')->insert(['id' => 1]);
        DB::table('accounts')->insert(['id' => 10, 'user_id' => 1, 'amo_account_id' => 77, 'subdomain' => 'fixture']);
        $this->setting = Setting::create(['user_id' => 1, 'account_id' => 10, 'active' => true, 'enabled' => true,
            'settings' => ['auto_enabled' => true]]);
        $access = Mockery::mock(Access::class);
        $access->shouldReceive('canRun')->andReturnUsing(fn ($setting) => $setting->active && $setting->enabled);
        $this->app->instance(Access::class, $access);
        $this->api = Mockery::mock(AmoContactMergeService::class);
        $this->app->bind(AmoContactMergeService::class, fn () => $this->api);
        $this->service = app(Discovery::class);
    }

    private function card(int $id, string $phone = '89991234567'): array
    {
        return ['id' => $id, 'account_id' => 77, 'updated_at' => 100,
            'custom_fields_values' => [['field_code' => 'PHONE', 'field_id' => 14, 'values' => [['value' => $phone]]]]];
    }

    public function test_database_scan_resumes_and_analyzes_each_unordered_pair_once_on_two_pages(): void
    {
        $this->api->shouldReceive('contacts')->with(1, 100)->once()->andReturn([
            'contacts' => array_map($this->card(...), range(1, 12)), 'next_page' => 2,
        ]);
        $this->api->shouldReceive('contacts')->with(2, 100)->once()->andReturn([
            'contacts' => array_map($this->card(...), range(13, 17)), 'next_page' => null,
        ]);
        $runId = $this->service->reindex($this->setting);
        $this->assertSame($runId, $this->service->start($this->setting, 'analyze'));
        Queue::assertPushed(ScanContacts::class, 1);
        $continued = 0;
        while ($this->service->scanBatch($runId)) {
            $this->assertLessThan(8, ++$continued);
        }
        $stats = $this->service->stats($this->setting);
        $this->assertSame(17, $stats['indexed_contacts']);
        $this->assertSame(17, $stats['last_run']['processed']);
        $this->assertSame('completed', $stats['last_run']['status']);
        $this->assertSame(136, DB::table('contact_merge_operations')->where('status', 'analyzed')->count());
        $this->assertStringNotContainsString('89991234567', DB::table('contact_merge_index')->value('snapshot'));
    }

    private function simulateCrm(array $cards, int $pageSize = 100): void
    {
        $live = array_column($cards, null, 'id');
        $this->api->allows('contacts')->andReturnUsing(function ($page) use (&$live, $pageSize) {
            $pages = array_chunk(array_values($live), $pageSize);

            return ['contacts' => $pages[$page - 1] ?? [], 'next_page' => isset($pages[$page]) ? $page + 1 : null];
        });
        $this->api->allows('contact')->andReturnUsing(function ($id) use (&$live) {
            return $live[$id] ?? null;
        });
        $this->api->allows('compare')->andReturn([]);
        $this->api->allows('resultElement')->andReturnUsing(fn ($comparison, $plan) => $plan['contact']);
        $this->api->allows('save')->andReturnUsing(function ($main, $other, $result) use (&$live) {
            $this->assertArrayHasKey($main, $live);
            $this->assertArrayHasKey($other, $live);
            $live[$main] = $result;
            unset($live[$other]);

            return ['job_id' => 'fixture'];
        });
        $this->api->allows('mergeEvent')->andReturn(['event_id' => 'confirmed', 'unmerge_hash' => null]);
    }

    private function finishScan(int $run): void
    {
        for ($batch = 0; $batch < 100; $batch++) {
            $more = $this->service->scanBatch($run);
            $waiting = DB::table('contact_merge_scans')->where('id', $run)->value('waiting_operation_id');
            if ($waiting) {
                $this->assertFalse($more);
                $this->assertFalse($this->service->scanBatch($run));
                app(Operations::class)->process(Operation::findOrFail($waiting));
            } elseif (! $more) {
                $this->assertDatabaseHas('contact_merge_scans', ['id' => $run, 'status' => 'completed']);

                return;
            }
        }
        $this->fail('Scan did not finish.');
    }

    public function test_limited_scan_waits_for_a_webhook_and_counts_only_its_own_merges(): void
    {
        $this->simulateCrm(array_map($this->card(...), range(1, 19)), 8);
        $external = app(Operations::class)->candidate($this->setting, $this->card(1), $this->card(2), 'merge', 'webhook');
        DB::table('contact_merge_exclusions')->insert(['amo_account_id' => 77, 'first_id' => 1, 'second_id' => 3]);
        $run = $this->service->reindex($this->setting);
        $this->assertSame($run, $this->service->start($this->setting, 'merge', 5));
        $this->finishScan($run);
        $this->assertSame('merged', $external->fresh()->status);
        $this->assertSame(5, Operation::where('run_id', $run)->where('status', 'merged')->count());
        $this->assertDatabaseHas('contact_merge_scans', ['id' => $run, 'selected_pairs' => 5, 'processed' => 19]);

        $next = $this->service->start($this->setting, 'merge', 200);
        $this->finishScan($next);
        $this->assertSame(2, $this->service->stats($this->setting)['indexed_contacts']);
        $this->assertSame(17, Operation::where('status', 'merged')->count());
        $this->assertSame(17, Operation::count());
        $this->assertDatabaseMissing('contact_merge_operations', ['primary_id' => 1, 'secondary_id' => 3]);
    }

    public function test_retry_after_partial_matching_preserves_the_limit_and_a_later_full_scan_selects_the_rest(): void
    {
        $this->simulateCrm(array_map($this->card(...), range(1, 5)));
        $run = $this->service->start($this->setting, 'merge', 2);
        $this->assertTrue($this->service->scanBatch($run));
        $inserts = 0;
        Operation::created(function () use (&$inserts): void {
            if (++$inserts === 1) {
                throw new \RuntimeException('Interrupted batch');
            }
        });
        try {
            $this->service->scanBatch($run);
            $this->fail('Expected the interrupted batch to be retried.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Interrupted batch', $exception->getMessage());
        }
        $this->assertSame(0, Operation::where('run_id', $run)->count());
        $this->assertDatabaseHas('contact_merge_scans', ['id' => $run, 'status' => 'matching', 'selected_pairs' => 0, 'cursor' => 0]);
        $this->finishScan($run);
        $this->assertSame(2, Operation::where('run_id', $run)->count());
        $all = $this->service->start($this->setting, 'merge');
        $this->finishScan($all);
        $this->assertSame(2, Operation::where('run_id', $all)->count());
        $this->assertSame(4, Operation::where('status', 'merged')->count());
    }

    public function test_webhook_waits_for_index_and_deduplicates_before_and_after_processing(): void
    {
        $event = ['update' => [['id' => 12, 'last_modified' => 444]]];
        $this->assertSame(1, $this->service->receive($this->setting, $event));
        $this->assertSame(0, $this->service->receive($this->setting, $event));
        Queue::assertPushed(RefreshContact::class, 1);
        $id = DB::table('contact_merge_events')->value('id');
        $this->assertFalse($this->service->refresh($id));
        $run = DB::table('contact_merge_scans')->value('id');
        $this->assertFalse($this->service->refresh($id));
        $this->api->shouldReceive('contacts')->once()->andReturn(['contacts' => [$this->card(8)], 'next_page' => null]);
        $this->assertFalse($this->service->scanBatch($run));
        $this->api->shouldReceive('contact')->with(12)->once()->andReturn($this->card(12, '+79991234567'));
        $this->assertTrue($this->service->refresh($id));
        $this->assertTrue($this->service->refresh($id));
        $this->assertSame(0, $this->service->receive($this->setting, $event));
        $this->assertDatabaseHas('contact_merge_operations', ['source' => 'webhook', 'status' => 'queued',
            'primary_id' => 8, 'secondary_id' => 12]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('restoredPairs')]
    public function test_overlapping_webhooks_resume_from_the_confirmed_survivor(bool $previouslyUndone): void
    {
        $this->simulateCrm(array_map($this->card(...), [10, 20, 30]));
        $this->service->scanBatch($this->service->reindex($this->setting));
        if ($previouslyUndone) {
            DB::table('contact_merge_exclusions')->insert(['amo_account_id' => 77, 'first_id' => 10, 'second_id' => 20]);
        }
        $this->service->receive($this->setting, ['add' => [['id' => 30]], 'update' => [['id' => 30]]]);
        $events = DB::table('contact_merge_events')->orderBy('id')->pluck('id');
        foreach ($events as $id) {
            $this->assertTrue($this->service->refresh($id));
        }
        $first = Operation::sole();
        $this->assertTrue($first->isPair(10, 30));
        $this->assertSame(2, DB::table('contact_merge_events')->where('waiting_operation_id', $first->id)->count());
        $this->assertTrue($this->service->refresh($events->first()));
        app(Operations::class)->process($first);
        $this->assertSame('merged', $first->fresh()->status);
        $this->assertSame(2, DB::table('contact_merge_events')->where('contact_id', 10)->whereNull('waiting_operation_id')->count());
        $this->assertDatabaseMissing('contact_merge_index', ['contact_id' => 30]);
        foreach ($events as $id) {
            Queue::assertPushed(RefreshContact::class, fn ($job) => $job->eventId === $id);
            $this->service->refresh($id);
        }
        if (! $previouslyUndone) {
            $next = Operation::where('status', 'queued')->sole();
            $this->assertTrue($next->isPair(10, 20));
            app(Operations::class)->process($next);
            foreach ($events as $id) {
                $this->service->refresh($id);
            }
        }
        $expected = $previouslyUndone ? 1 : 2;
        $this->assertSame($expected, Operation::count());
        $this->assertSame($expected, Operation::where('status', 'merged')->count());
        $this->assertSame(2, DB::table('contact_merge_events')->whereNotNull('completed_at')->count());
    }

    public static function restoredPairs(): array
    {
        return ['three duplicates' => [false], 'doublecontacts with a previous undo' => [true]];
    }

    public function test_an_undo_exclusion_follows_the_contact_when_a_third_card_becomes_primary(): void
    {
        $this->setting->update(['settings' => ['primary' => 'newest']]);
        $cards = array_map(fn ($id) => $this->card($id) + ['created_at' => $id], [10, 20, 30]);
        $this->simulateCrm($cards);
        DB::table('contact_merge_exclusions')->insert(['amo_account_id' => 77, 'first_id' => 10, 'second_id' => 20]);
        $this->finishScan($this->service->start($this->setting, 'merge'));
        $operation = Operation::sole();
        $this->assertSame('merged', $operation->status);
        $this->assertEquals(30, $operation->primary_id);
        $this->assertDatabaseCount('contact_merge_index', 2);
    }

    public function test_scan_rechecks_values_inherited_by_the_survivor_against_earlier_contacts(): void
    {
        $this->setting->update(['settings' => ['groups' => [['name', 'phone'], ['email']]]]);
        $a = $this->card(10, '89990000001') + ['name' => 'Анна'];
        $b = $this->card(20, '89990000002') + ['name' => 'А.'];
        $c = $this->card(30, '89990000002') + ['name' => 'Анна'];
        $email = ['field_code' => 'EMAIL', 'field_id' => 15, 'values' => [['value' => 'anna@example.test']]];
        $a['custom_fields_values'][] = $email;
        $b['custom_fields_values'][] = $email;
        $this->simulateCrm([$c, $a, $b]);
        $this->finishScan($this->service->start($this->setting, 'merge'));

        $this->assertSame([20, 30], Operation::orderBy('id')->pluck('secondary_id')->all());
        $this->assertSame(['name', 'phone'], Operation::latest('id')->firstOrFail()->reasons);
        $this->assertSame(2, Operation::where('status', 'merged')->count());
        $this->assertDatabaseCount('contact_merge_index', 1);
    }

    public function test_recovery_resumes_a_waiter_left_by_an_old_worker_only_after_confirmation(): void
    {
        $this->simulateCrm([$this->card(1), $this->card(2)]);
        $this->service->scanBatch($this->service->reindex($this->setting));
        $this->service->receive($this->setting, ['add' => [['id' => 2]]]);
        $id = DB::table('contact_merge_events')->value('id');
        $this->service->refresh($id);
        Queue::fake();
        $this->travel(11)->minutes();
        $this->service->recoverLostJobs();
        Queue::assertNotPushed(RefreshContact::class);
        Operation::sole()->update(['status' => 'merged', 'due_at' => null, 'submitted_at' => now(),
            'event_id' => 'old-worker', 'after' => $this->card(1)]);
        $this->service->recoverLostJobs();
        $this->service->recoverLostJobs();
        Queue::assertPushed(RefreshContact::class, 1);
        $this->assertDatabaseHas('contact_merge_events', ['id' => $id, 'contact_id' => 1, 'waiting_operation_id' => null]);
        $this->assertDatabaseMissing('contact_merge_index', ['contact_id' => 2]);
    }

    public function test_exhausted_trial_stops_a_running_merge_but_keeps_webhook_index_ready_for_upgrade(): void
    {
        Schema::create('apps', fn (Blueprint $t) => $t->id());
        (require database_path('migrations/2026_06_14_020000_create_manual_subscription_tables.php'))->up();
        $subscription = WidgetSubscription::create(['user_id' => 1, 'widget' => 'contact-merge',
            'status' => WidgetSubscription::STATUS_TRIAL, 'starts_at' => today()]);
        $run = $this->service->start($this->setting, 'merge');
        DB::table('contact_merge_operations')->insert(array_map(fn ($i) => [
            'setting_id' => $this->setting->id, 'account_id' => 10, 'amo_account_id' => 77,
            'primary_id' => 1000 + $i, 'secondary_id' => 2000 + $i, 'source' => 'scan', 'reasons' => '["phone"]',
            'status' => 'merged', 'submitted_at' => now(),
        ], range(1, 100)));
        $this->assertFalse($this->service->scanBatch($run));
        $this->assertSame('stopped', $this->service->stats($this->setting)['last_run']['status']);

        $this->service->receive($this->setting, ['add' => [['id' => 12]]]);
        $event = DB::table('contact_merge_events')->value('id');
        $this->assertFalse($this->service->refresh($event));
        $this->api->shouldReceive('contacts')->once()->andReturn(['contacts' => [$this->card(8)], 'next_page' => null]);
        $this->assertFalse($this->service->scanBatch(DB::table('contact_merge_scans')->max('id')));
        $this->api->shouldReceive('contact')->with(12)->once()->andReturn($this->card(12));
        $this->assertTrue($this->service->refresh($event));
        $this->assertDatabaseCount('contact_merge_index', 2);
        $this->assertDatabaseMissing('contact_merge_operations', ['status' => 'queued']);

        $subscription->update(['status' => WidgetSubscription::STATUS_ACTIVE]);
        $this->service->receive($this->setting, ['update' => [['id' => 13]]]);
        $this->api->shouldReceive('contact')->with(13)->once()->andReturn($this->card(13));
        $this->assertTrue($this->service->refresh(DB::table('contact_merge_events')->max('id')));
        $this->assertDatabaseHas('contact_merge_operations', ['source' => 'webhook', 'status' => 'queued',
            'primary_id' => 8, 'secondary_id' => 13]);
        $this->assertSame(1, Operation::where('status', 'queued')->count());
        $this->assertGreaterThan($run, $this->service->start($this->setting, 'merge'));
    }

    public function test_scheduler_recovers_lost_deliveries_once_and_leaves_terminal_records_alone(): void
    {
        $run = $this->service->reindex($this->setting);
        $this->service->receive($this->setting, ['update' => [['id' => 12]]]);
        $event = DB::table('contact_merge_events')->value('id');
        Queue::fake();
        $this->travel(11)->minutes();
        $this->service->recoverLostJobs();
        $this->service->recoverLostJobs();
        Queue::assertPushed(ScanContacts::class, 1);
        Queue::assertPushed(RefreshContact::class, 1);
        $this->service->failRun($run);
        $this->service->failEvent($event);
        $this->travel(11)->minutes();
        $this->service->recoverLostJobs();
        Queue::assertPushed(ScanContacts::class, 1);
        Queue::assertPushed(RefreshContact::class, 1);
    }

    public function test_disabling_or_rebinding_stops_an_older_run_and_hides_its_stats(): void
    {
        $run = $this->service->start($this->setting, 'merge');
        $this->setting->update(['enabled' => false]);
        $this->assertFalse($this->service->scanBatch($run));
        $this->assertSame('stopped', $this->service->stats($this->setting)['last_run']['status']);

        $this->setting->update(['enabled' => true]);
        $run = $this->service->start($this->setting, 'merge');
        DB::table('accounts')->where('id', 10)->update(['amo_account_id' => 88]);
        $this->assertFalse($this->service->scanBatch($run));
        $this->assertNull($this->service->stats($this->setting->fresh())['last_run']);
    }
}
