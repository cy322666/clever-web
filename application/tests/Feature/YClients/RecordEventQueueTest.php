<?php

namespace Tests\Feature\YClients;

use App\Jobs\YClients\RecordSend;
use App\Models\Core\Account;
use App\Models\Integrations\YClients\Client;
use App\Models\Integrations\YClients\Record;
use App\Models\Integrations\YClients\RecordEvent;
use App\Models\Integrations\YClients\Setting;
use App\Services\YClients\RecordEventQueue;
use App\Services\YClients\RecordSyncContext;
use App\Services\YClients\YClientsRequestThrottle;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RecordEventQueueTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'cache.yclients_lock_store' => 'database', 'alerts.enabled' => false]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        Http::preventStrayRequests();
        Queue::fake();
        Schema::create('cache_locks', function (Blueprint $table): void {
            $table->string('key')->primary(); $table->string('owner'); $table->integer('expiration');
        });
        Schema::create('cache', function (Blueprint $table): void {
            $table->string('key')->primary(); $table->text('value'); $table->integer('expiration');
        });
        Schema::create('accounts', function (Blueprint $table): void { $table->id(); $table->timestamps(); });
        Schema::create('yclients_settings', function (Blueprint $table): void { $table->id(); $table->timestamps(); });
        Schema::create('yclients_records', function (Blueprint $table): void {
            $table->id();
            foreach (['user_id', 'account_id', 'setting_id', 'company_id', 'record_id', 'client_id'] as $field) {
                $table->unsignedBigInteger($field);
            }
            $table->integer('lead_id')->nullable(); $table->integer('attendance')->default(0);
            $table->string('comment')->nullable(); $table->string('status')->default('0');
            $table->text('error_message')->nullable(); $table->timestamps();
        });
        Schema::create('yclients_clients', function (Blueprint $table): void {
            $table->id();
            foreach (['user_id', 'account_id', 'setting_id', 'company_id', 'client_id'] as $field) {
                $table->unsignedBigInteger($field);
            }
            $table->string('name'); $table->string('phone')->nullable();
            $table->integer('contact_id')->nullable(); $table->timestamps();
        });
        (require database_path('migrations/2026_10_14_120000_create_yclients_create_receipts_table.php'))->up();
        (require database_path('migrations/2026_11_11_210000_create_yclients_record_events_table.php'))->up();
        Account::forceCreate(['id' => 1]);
        Setting::forceCreate(['id' => 1]);
    }

    public function test_two_events_keep_their_own_record_and_client_and_complete_in_order(): void
    {
        [$record, $a, $b] = $this->events();
        $seen = [];
        Artisan::shouldReceive('call')->times(4)->andReturnUsing(function ($command, $args) use (&$seen): int {
            $snapshot = RecordSyncContext::record($args['record_id']);
            if ($command === 'yc:send-record') {
                $seen[] = [$snapshot->attendance, $snapshot->comment, $snapshot->scopedClient()->name];
                $snapshot->forceFill(['lead_id' => 42])->save();
                $snapshot->scopedClient()->forceFill(['contact_id' => 77])->save();
            }
            return 0;
        });
        $this->job($a)->handle();
        $this->assertSame('B', $record->fresh()->comment);
        $this->assertSame('Client B', $record->scopedClient()->name);
        $this->assertSame(Record::STATUS_PENDING, $record->fresh()->status);
        Queue::assertPushed(RecordSend::class, fn ($job) => $job->eventId === $b->id);
        $this->job($b)->handle();
        $this->assertSame([[0, 'A', 'Client A'], [1, 'B', 'Client B']], $seen);
        $this->assertSame(Record::STATUS_SUCCESS, $record->fresh()->status);
        $this->assertSame(42, (int) $record->fresh()->lead_id);
        $this->assertSame(77, (int) $record->scopedClient()->contact_id);
        $this->assertSame(2, RecordEvent::where('status', '1')->count());
        $this->assertFalse(RecordSyncContext::active());
    }

    public function test_later_and_duplicate_jobs_cannot_overtake_or_repeat_an_event(): void
    {
        [$record, $a, $b] = $this->events();
        Artisan::shouldReceive('call')->twice()->andReturn(0);
        $this->job($b)->handle();
        $this->assertSame('0', $b->fresh()->status);
        $this->job($a)->handle();
        $this->job($a)->handle();
        $this->assertSame('1', $a->fresh()->status);
        $this->assertSame('0', $b->fresh()->status);
    }

    public function test_429_defers_only_the_head_without_losing_the_second_event(): void
    {
        [$record, $a, $b] = $this->events();
        Artisan::shouldReceive('call')->once()->andThrow(new \RuntimeException('Rate limited', 429));
        $this->mock(YClientsRequestThrottle::class)->shouldReceive('retryDelay')->once()->andReturn(90);
        $queue = $this->createMock(Job::class);
        $queue->expects($this->once())->method('release')->with(90);
        $queue->expects($this->never())->method('fail');
        $job = $this->job($a);
        $job->setJob($queue);
        $job->handle();
        $this->job($b)->handle();
        $this->assertSame('0', $a->fresh()->status);
        $this->assertSame('0', $b->fresh()->status);
        $this->assertTrue($a->fresh()->available_at->greaterThan(now()->addSeconds(85)));
        $this->assertSame('B', $record->fresh()->comment);
        $this->assertNull($record->fresh()->error_message);
        $this->assertFalse(RecordSyncContext::active());
    }

    public function test_terminal_error_blocks_only_this_record_until_explicit_retry(): void
    {
        [$record, $a, $b] = $this->events();
        Artisan::shouldReceive('call')->once()->andThrow(new \RuntimeException('Invalid fields', 422));
        $queue = $this->createMock(Job::class);
        $queue->expects($this->once())->method('fail');
        $queue->expects($this->never())->method('release');
        $job = $this->job($a);
        $job->setJob($queue);
        $job->handle();
        $this->job($b)->handle();
        $this->assertSame('failed', $a->fresh()->status);
        $this->assertSame('0', $b->fresh()->status);
        $this->assertFalse(RecordEventQueue::dispatchHead((int) $record->id));
        RecordEventQueue::retryFailed((int) $record->id);
        $this->assertSame('0', $a->fresh()->status);
        $this->assertTrue(RecordEventQueue::dispatchHead((int) $record->id));
    }

    public function test_outbox_dispatches_only_one_head_and_recovers_an_expired_lease(): void
    {
        [$record, $a, $b] = $this->events();
        $this->assertTrue(RecordEventQueue::dispatchHead((int) $record->id));
        $this->assertFalse(RecordEventQueue::dispatchHead((int) $record->id));
        Queue::assertPushed(RecordSend::class, 1);
        $a->forceFill(['dispatched_at' => now()->subMinutes(16)])->save();
        $this->assertTrue(RecordEventQueue::dispatchHead((int) $record->id, true));
        Queue::assertPushed(RecordSend::class, 2);
        Queue::assertNotPushed(RecordSend::class, fn ($job) => $job->eventId === $b->id);
    }

    public function test_existing_legacy_job_uses_the_oldest_snapshot_instead_of_latest_row(): void
    {
        [$record, $a, $b] = $this->events();
        Artisan::shouldReceive('call')->twice()->andReturnUsing(function ($command, $args): int {
            $this->assertSame('A', RecordSyncContext::record($args['record_id'])->comment);
            return 0;
        });
        (new RecordSend($record, $record->account, $record->setting, false))->handle();
        $this->assertSame('1', $a->fresh()->status);
        $this->assertSame('0', $b->fresh()->status);
    }

    public function test_event_cannot_be_used_after_the_record_changes_tenant(): void
    {
        [$record, $a] = $this->events();
        $record->forceFill(['account_id' => 99])->save();
        $this->expectException(\InvalidArgumentException::class);
        RecordSyncContext::run(fn () => RecordSyncContext::record((int) $record->id), $a);
    }

    public function test_partial_source_updates_keep_lists_whole_and_do_not_change_old_payload(): void
    {
        [$record, $a, $b] = $this->events();
        $this->assertSame('A', $a->fresh()->payload['data']['comment']);
        $this->assertSame('B', $b->source_snapshot['comment']);
        $this->assertSame([['title' => 'One']], $b->source_snapshot['services']);
        $this->assertSame('111', $b->source_snapshot['client']['phone']);
        $this->assertSame('Client B', $b->source_snapshot['client']['name']);
    }

    public function test_event_arriving_during_processing_stays_pending(): void
    {
        [$record, $a, $b] = $this->events();
        $c = null;
        Artisan::shouldReceive('call')->twice()->andReturnUsing(function ($command) use ($record, &$c): int {
            if ($command === 'yc:send-record') {
                $latest = $record->fresh();
                $latest->update(['comment' => 'C']);
                $c = RecordEventQueue::append($latest, $latest->scopedClient(), ['data' => ['comment' => 'C']], false);
                $this->assertSame('A', RecordSyncContext::record((int) $record->id)->comment);
            }
            return 0;
        });
        $this->job($a)->handle();
        $this->assertSame('1', $a->fresh()->status);
        $this->assertSame('0', $b->fresh()->status);
        $this->assertSame('0', $c->fresh()->status);
        $this->assertSame('C', $record->fresh()->comment);
        $this->assertSame('0', $record->fresh()->status);
    }

    public function test_future_head_waits_and_a_stale_failure_cannot_fail_the_next_event(): void
    {
        [$record, $a, $b] = $this->events();
        $this->freezeTime();
        $a->forceFill(['available_at' => now()->addSeconds(90)])->save();
        $queue = $this->createMock(Job::class);
        $queue->expects($this->once())->method('release')->with(90);
        $job = $this->job($a);
        $job->setJob($queue);
        Artisan::shouldReceive('call')->twice()->andReturn(0);
        $job->handle();
        $this->assertSame('0', $a->fresh()->status);
        $this->travel(91)->seconds();
        $this->job($a)->handle();
        $this->job($a)->failed(new \RuntimeException('Late failure'));
        $this->assertSame('1', $a->fresh()->status);
        $this->assertSame('0', $b->fresh()->status);
        $this->assertNull($record->fresh()->error_message);
    }

    public function test_failed_dispatch_retains_the_event_and_clears_its_lease(): void
    {
        [$record, $a] = $this->events();
        Bus::shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('Redis unavailable'));
        RecordEventQueue::dispatchHead((int) $record->id);
        $this->assertSame('0', $a->fresh()->status);
        $this->assertNull($a->fresh()->dispatched_at);
        $this->assertSame('A', $a->fresh()->payload['data']['comment']);
    }

    public function test_direct_command_cannot_bypass_pending_events(): void
    {
        [$record] = $this->events();
        $this->expectException(\App\Services\YClients\RequestDeferredException::class);
        RecordSyncContext::record((int) $record->id);
    }

    public function test_another_appointment_continues_when_one_has_failed(): void
    {
        [$record, $a] = $this->events();
        RecordEventQueue::finish($a, Record::STATUS_FAILED, 'Invalid fields');
        $other = $record->replicate();
        $other->record_id = 200;
        $other->save();
        $event = RecordEventQueue::append($other, $other->scopedClient(), ['data' => []], false);
        Artisan::shouldReceive('call')->twice()->andReturn(0);
        $this->job($event)->handle();
        $this->assertSame('1', $other->fresh()->status);
        $this->assertSame('failed', $record->fresh()->status);
    }

    public function test_outbox_limit_is_not_consumed_by_events_blocked_behind_failed_heads(): void
    {
        [$record, $a] = $this->events();
        RecordEventQueue::finish($a, Record::STATUS_FAILED, 'Invalid fields');
        $other = $record->replicate();
        $other->record_id = 200;
        $other->save();
        $event = RecordEventQueue::append($other, $other->scopedClient(), ['data' => []], false);
        $this->assertSame(0, Artisan::call('yc:dispatch-record-events', ['--limit' => 1]));
        Queue::assertPushed(RecordSend::class, 1);
        Queue::assertPushed(RecordSend::class, fn ($job) => $job->eventId === $event->id);
    }

    public function test_explicit_legacy_reexport_after_completion_uses_latest_state(): void
    {
        [$record, $a, $b] = $this->events();
        RecordEventQueue::finish($a, Record::STATUS_SUCCESS);
        RecordEventQueue::finish($b, Record::STATUS_SUCCESS);
        $record->refresh()->update(['status' => Record::STATUS_PENDING]);
        Artisan::shouldReceive('call')->twice()->andReturnUsing(function ($command, $args): int {
            $this->assertSame('B', RecordSyncContext::record($args['record_id'])->comment);
            return 0;
        });
        (new RecordSend($record, $record->account, $record->setting, false))->handle();
        $this->assertSame('1', $record->fresh()->status);
    }

    private function events(): array
    {
        $record = Record::create(['user_id' => 1, 'account_id' => 1, 'setting_id' => 1,
            'company_id' => 10, 'record_id' => 100, 'client_id' => 500, 'attendance' => 0, 'comment' => 'A']);
        $client = Client::create(['user_id' => 1, 'account_id' => 1, 'setting_id' => 1,
            'company_id' => 10, 'client_id' => 500, 'name' => 'Client A', 'phone' => '111']);
        $a = RecordEventQueue::append($record, $client, ['data' => ['comment' => 'A', 'services' => [['title' => 'One'], ['title' => 'Two']],
            'client' => ['id' => 500, 'name' => 'Client A', 'phone' => '111']]], false);
        $record->update(['attendance' => 1, 'comment' => 'B']);
        $client->update(['name' => 'Client B']);
        $b = RecordEventQueue::append($record, $client, ['data' => ['comment' => 'B', 'services' => [['title' => 'One']],
            'client' => ['id' => 500, 'name' => 'Client B']]], false);
        return [$record, $a, $b];
    }

    private function job(RecordEvent $event): RecordSend
    {
        $record = $event->record;
        return new RecordSend($record, $record->account, $record->setting, false, (int) $event->id);
    }
}
