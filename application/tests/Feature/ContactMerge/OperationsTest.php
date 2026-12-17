<?php

namespace Tests\Feature\ContactMerge;

use App\Models\Integrations\ContactMerge\Operation;
use App\Models\Integrations\ContactMerge\Setting;
use App\Services\ContactMerge\Access;
use App\Services\ContactMerge\Api\AmoContactMergeService;
use App\Services\ContactMerge\Operations;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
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
            'app.key' => 'base64:'.base64_encode(str_repeat('w', 32))]);
        DB::purge('sqlite');
        Schema::create('users', fn (Blueprint $t) => $t->id());
        Schema::create('accounts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('amo_account_id');
        });
        (require database_path('migrations/2026_12_17_120000_create_contact_merge_tables.php'))->up();
        DB::table('users')->insert(['id' => 1]);
        DB::table('accounts')->insert(['id' => 2, 'amo_account_id' => 42]);
        $this->setting = Setting::create(['user_id' => 1, 'account_id' => 2, 'active' => true, 'enabled' => true]);
        $access = Mockery::mock(Access::class);
        $access->shouldReceive('canRun')->andReturnUsing(fn ($setting) => $setting->enabled && $setting->active);
        $this->service = new Operations($access);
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

    private function compareAndSave(bool $timeout = false): void
    {
        $this->api->shouldReceive('compare')->with(101, 202)->once()->andReturn(['NAME' => []]);
        $this->api->shouldReceive('resultElement')->once()->andReturn(['ID' => 101]);
        $save = $this->api->shouldReceive('save')->with(101, 202, ['ID' => 101])->once();
        if ($timeout) {
            $save->andThrow(new \RuntimeException('timeout'));
        } else {
            $save->andReturn(['job_id' => 'receipt']);
        }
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

    public function test_overlapping_pair_is_held_while_post_is_pending(): void
    {
        $op = $this->offer();
        $this->compareAndSave();
        $this->process($op);
        $this->service->candidate($this->setting, $this->a, array_replace($this->b, ['id' => 303]), 'merge', 'scan');
        $other = Operation::latest('id')->first();
        $this->process($other);
        $this->assertSame('queued', $other->fresh()->status);
        $this->assertSame(2, DB::table('contact_merge_claims')->count());
        $this->assertTrue($other->fresh()->due_at->isFuture());
        $this->travel(35)->minutes();
        $this->service->process($op->fresh());
        $this->assertSame('review', $op->fresh()->status);
        $this->assertSame(2, DB::table('contact_merge_claims')->count());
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
        $this->assertSame(0, DB::table('contact_merge_claims')->count());
    }
}
