<?php

namespace Tests\Feature\Distribution;

use App\Models\Integrations\Distribution\DistributionOutcome;
use App\Models\Integrations\Distribution\Setting;
use App\Models\Integrations\Distribution\Transaction;
use App\Models\User;
use App\Services\Distribution\Strategies\PercentageStrategy;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PercentageStrategyTest extends TestCase
{
    private Setting $setting;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY)');
        DB::table('users')->insert(['id' => 1]);
        DB::statement('CREATE TABLE amocrm_staffs (id INTEGER PRIMARY KEY, staff_id INTEGER, user_id INTEGER,
            active INTEGER DEFAULT 1, distribution_available INTEGER DEFAULT 1)');
        foreach ([51, 52, 53, 54, 55] as $id) {
            DB::table('amocrm_staffs')->insert(['user_id' => 1, 'staff_id' => $id]);
        }
        foreach ([
            '2023_12_06_093444_create_settings_table', '2023_12_07_093339_create_transactions_table',
            '2023_12_30_211104_add_fields_dist_tr', '2026_04_05_100000_update_distribution_for_cursor_and_idempotency',
            '2026_12_23_084000_add_outcome_to_distribution_transactions',
        ] as $migration) {
            (require database_path("migrations/{$migration}.php"))->up();
        }
        $this->user = User::findOrFail(1);
        $this->setting = Setting::create(['user_id' => 1, 'active' => true]);
    }

    private function queues(array $shares): void
    {
        $template = ['staffs' => array_keys($shares), 'strategy' => Setting::STRATEGY_PERCENTAGE, 'percentages' => $shares];
        $this->setting->update(['settings' => json_encode([
            ['queue_uuid' => 'sales'] + $template, ['queue_uuid' => 'other'] + $template,
        ])]);
    }

    private function attempt(string $queue = 'sales'): PercentageStrategy
    {
        $transaction = Transaction::create(['user_id' => 1, 'distribution_setting_id' => $this->setting->id,
            'queue_uuid' => $queue, 'type' => Setting::STRATEGY_PERCENTAGE]);

        return $transaction->matchStrategy()->setModels($this->user, $transaction, $this->setting)->sliceSchedule();
    }

    private function assign(string $queue = 'sales'): int
    {
        $strategy = $this->attempt($queue);
        $id = $strategy->getStaffId();
        $strategy->transaction->status = true;
        $strategy->transaction->outcome = null;
        $strategy->saveAssignment();

        return $id;
    }

    public function test_weighted_assignments_exclude_paused_managers_and_rescale_the_others(): void
    {
        $this->queues([51 => 10, 52 => 10, 53 => 10, 54 => 10, 55 => 60]);
        $deals = array_map(fn () => $this->assign(), range(1, 100));
        $this->assertEquals([51 => 10, 52 => 10, 53 => 10, 54 => 10, 55 => 60], array_count_values($deals));
        DB::table('amocrm_staffs')->where('staff_id', 51)->update(['distribution_available' => false]);
        DB::table('amocrm_staffs')->where('staff_id', 52)->update(['active' => false]);
        $deals = array_map(fn () => $this->assign(), range(1, 8));
        $this->assertEquals([53 => 1, 54 => 1, 55 => 6], array_count_values($deals));
    }

    public function test_concurrent_attempts_are_reserved_per_queue_and_failures_do_not_consume_a_share(): void
    {
        $this->queues([51 => 50, 52 => 50]);
        $pending = $this->attempt();
        $this->assertSame(51, $pending->getStaffId());
        $this->assertSame(51, $this->assign('other'));
        $this->assertSame(52, $this->assign());
        $pending->transaction->markUnassigned(DistributionOutcome::MissingLead);
        $this->assertSame(51, $this->assign());
        $this->assertSame(51, $this->assign());
        $this->assertSame(52, $this->assign('other'));
        $this->queues([51 => 90, 52 => 10]);
        $this->assertSame(51, $this->assign());
    }

    public function test_zero_and_invalid_shares_never_trigger_a_fallback_assignment(): void
    {
        $this->queues([51 => 0, 52 => 100]);
        $this->assertSame([52], $this->attempt()->activeStaff);
        DB::table('amocrm_staffs')->where('staff_id', 52)->update(['distribution_available' => false]);
        $strategy = $this->attempt();
        $this->assertNull($strategy->getStaffId());
        $this->assertSame(DistributionOutcome::NoPositiveShares, $strategy->noStaffReason());
        $this->queues([51 => 10, 52 => 10]);
        $strategy = $this->attempt();
        $this->assertSame([], $strategy->activeStaff);
        $this->assertSame(DistributionOutcome::InvalidShares, $strategy->noStaffReason());
    }
}
