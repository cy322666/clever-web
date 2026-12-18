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
        DB::table('users')->insert(['id' => 1]);
        DB::table('accounts')->insert(['id' => 10, 'user_id' => 1, 'amo_account_id' => 77, 'subdomain' => 'fixture']);
        $this->setting = Setting::create(['user_id' => 1, 'account_id' => 10, 'active' => true, 'enabled' => true,
            'settings' => ['auto_enabled' => true]]);
        $access = Mockery::mock(Access::class);
        $access->shouldReceive('canRun')->andReturnUsing(fn ($setting) => $setting->active && $setting->enabled);
        $this->api = Mockery::mock(AmoContactMergeService::class);
        $this->app->bind(AmoContactMergeService::class, fn () => $this->api);
        $this->service = new Discovery($access, new Operations($access));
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

    public function test_limited_merge_counts_only_new_pairs_and_resumes_across_pages_and_batches(): void
    {
        $this->api->shouldReceive('contacts')->with(1, 100)->twice()->andReturn([
            'contacts' => array_map($this->card(...), range(1, 8)), 'next_page' => 2,
        ]);
        $this->api->shouldReceive('contacts')->with(2, 100)->twice()->andReturn([
            'contacts' => array_map($this->card(...), range(9, 19)), 'next_page' => null,
        ]);
        app(Operations::class)->candidate($this->setting, $this->card(1), $this->card(2), 'merge', 'webhook');
        DB::table('contact_merge_exclusions')->insert(['amo_account_id' => 77, 'first_id' => 1, 'second_id' => 3]);

        $run = $this->service->reindex($this->setting);
        $this->assertTrue($this->service->scanBatch($run));
        $this->assertSame($run, $this->service->start($this->setting, 'merge', 105));
        $this->assertTrue($this->service->scanBatch($run));
        $this->assertTrue($this->service->scanBatch($run));
        $selected = Operation::where('run_id', $run)->count();
        $this->assertGreaterThan(0, $selected);
        $this->assertLessThan(105, $selected);
        $this->assertSame($selected, $this->service->stats($this->setting)['last_run']['selected_pairs']);
        $this->assertFalse($this->service->scanBatch($run));
        $this->assertFalse($this->service->scanBatch($run));
        $this->assertSame(105, Operation::where('run_id', $run)->where('status', 'queued')->count());
        $this->assertDatabaseHas('contact_merge_scans', ['id' => $run, 'status' => 'completed', 'selected_pairs' => 105, 'processed' => 19]);

        $next = $this->service->start($this->setting, 'merge', 200);
        $batches = 0;
        while ($this->service->scanBatch($next)) {
            $this->assertLessThan(8, ++$batches);
        }
        // 19 cards give 171 pairs. One belongs to a webhook, one is excluded and 105 were already selected.
        $this->assertSame(64, Operation::where('run_id', $next)->count());
        $this->assertDatabaseHas('contact_merge_scans', ['id' => $next, 'status' => 'completed', 'selected_pairs' => 64]);
        $this->assertDatabaseMissing('contact_merge_operations', ['primary_id' => 1, 'secondary_id' => 3]);
    }

    public function test_retry_after_partial_matching_preserves_the_limit_and_a_later_full_scan_selects_the_rest(): void
    {
        $this->api->shouldReceive('contacts')->twice()->andReturn([
            'contacts' => array_map($this->card(...), range(1, 5)), 'next_page' => null,
        ]);
        $run = $this->service->start($this->setting, 'merge', 2);
        $this->assertTrue($this->service->scanBatch($run));
        $inserts = 0;
        Operation::created(function () use (&$inserts): void {
            if (++$inserts === 2) {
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
        $this->assertFalse($this->service->scanBatch($run));
        $this->assertSame(2, Operation::where('run_id', $run)->count());
        $all = $this->service->start($this->setting, 'merge');
        $this->assertTrue($this->service->scanBatch($all));
        $this->assertFalse($this->service->scanBatch($all));
        $this->assertSame(8, Operation::where('run_id', $all)->count());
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
            'primary_id' => 12, 'secondary_id' => 13]);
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
