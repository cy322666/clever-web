<?php

namespace Tests\Feature\Distribution;

use App\Filament\Resources\Integrations\Distribution\TransactionsResource\Pages\ListTransactions;
use App\Models\Integrations\Distribution\DistributionOutcome;
use App\Models\Integrations\Distribution\Setting;
use App\Models\Integrations\Distribution\Transaction;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Tables\Enums\FiltersLayout;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class DistributionHistoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, active INTEGER)');
        DB::statement('CREATE TABLE accounts (id INTEGER PRIMARY KEY, user_id INTEGER, widget TEXT,
            subdomain TEXT, active INTEGER, client_id TEXT, access_token TEXT, refresh_token TEXT)');
        DB::table('users')->insert([['id' => 1, 'active' => 1], ['id' => 2, 'active' => 1]]);
        foreach ([
            '2023_12_06_093444_create_settings_table',
            '2023_12_07_093339_create_transactions_table',
            '2023_12_30_211104_add_fields_dist_tr',
            '2026_04_05_100000_update_distribution_for_cursor_and_idempotency',
            '2026_12_23_084000_add_outcome_to_distribution_transactions',
        ] as $migration) {
            (require database_path("migrations/{$migration}.php"))->up();
        }

        $this->actingAs(User::findOrFail(1));
        Filament::setCurrentPanel(Filament::getPanel('app'));
    }

    public function test_history_shows_the_matching_queue_and_a_read_only_status(): void
    {
        $setting = Setting::create(['user_id' => 1, 'settings' => json_encode([
            ['queue_uuid' => 'sales', 'name' => 'Продажи'],
            ['queue_uuid' => 'support', 'name' => 'Поддержка'],
            ['queue_uuid' => 'unnamed', 'name' => ''],
            ['name' => 'Архив'],
        ])]);
        $row = ['user_id' => 1, 'distribution_setting_id' => $setting->id, 'type' => Setting::STRATEGY_ROTATION];
        $moved = Transaction::create($row + ['template' => 0, 'queue_uuid' => 'support', 'status' => true]);
        $legacy = Transaction::create($row + ['template' => 0, 'status' => false, 'outcome' => null]);
        $deleted = Transaction::create($row + ['template' => 1, 'queue_uuid' => 'deleted']);
        $unnamed = Transaction::create($row + ['queue_uuid' => 'unnamed']);
        $sales = Transaction::create($row + [
            'template' => 0, 'queue_uuid' => 'sales', 'staff_name' => 'Анна Морозова',
            'staff_amocrm_id' => 1102, 'lead_id' => 28401501, 'contact_id' => 302468,
        ]);
        $archive = Transaction::create($row + ['template' => 3]);
        $other = Setting::create(['user_id' => 2, 'settings' => json_encode([
            ['queue_uuid' => 'private', 'name' => 'Чужой шаблон'],
        ])]);
        Transaction::create([
            'user_id' => 2, 'distribution_setting_id' => $other->id, 'type' => Setting::STRATEGY_ROTATION, 'template' => 0,
        ]);

        $page = Livewire::test(ListTransactions::class)
            ->assertSuccessful()
            ->assertSeeText('История распределений')
            ->assertTableColumnHidden('type')
            ->assertTableColumnDoesNotExist('staff_amocrm_id')
            ->assertTableColumnDoesNotExist('user.email')
            ->assertSeeText('Причина не сохранена')
            ->assertTableColumnFormattedStateSet('created_at', $moved->created_at->format('d.m H:i'), $moved)
            ->assertTableColumnFormattedStateSet('status', 'Распределена', $moved)
            ->assertTableColumnFormattedStateSet('status', 'Не распределена', $legacy)
            ->assertTableColumnFormattedStateSet('status', 'В обработке', $unnamed)
            ->assertTableColumnStateSet('reason', null, $unnamed)
            ->assertTableColumnStateSet('reason', 'Причина не сохранена', $legacy)
            ->assertTableColumnStateSet('template', 'Поддержка', $moved)
            ->assertTableColumnStateSet('template', 'Продажи', $legacy)
            ->assertTableColumnStateSet('template', 'Очередь не найдена', $deleted)
            ->assertTableColumnStateSet('template', 'Очередь #3', $unnamed);

        $this->assertSame(FiltersLayout::Dropdown, $page->instance()->getTable()->getFiltersLayout());
        $page->assertSee('Все шаблоны')
            ->assertDontSee('Чужой шаблон')
            ->assertTableFilterExists('template', fn ($filter): bool => ! isset($filter->getOptions()['private']))
            ->filterTable('template', 'sales')
            ->assertCountTableRecords(2)->assertCanSeeTableRecords([$sales, $legacy])
            ->searchTable('Анна')->assertCountTableRecords(1)->assertCanSeeTableRecords([$sales])
            ->filterTable('template', 'support')
            ->assertCountTableRecords(0)
            ->searchTable('')
            ->assertCountTableRecords(1)->assertCanSeeTableRecords([$moved])
            ->filterTable('template', 'unnamed')
            ->assertCountTableRecords(1)->assertCanSeeTableRecords([$unnamed])
            ->filterTable('template', "legacy:{$setting->id}:3")
            ->assertCountTableRecords(1)->assertCanSeeTableRecords([$archive])
            ->filterTable('template', 'private')->assertCountTableRecords(0)
            ->resetTableFilters()->assertCountTableRecords(6);

        foreach (['staff_amocrm_id', 'lead_id', 'contact_id'] as $column) {
            $page->searchTable((string) $sales->{$column})
                ->assertCountTableRecords(1)->assertCanSeeTableRecords([$sales]);
        }
    }

    public function test_reason_belongs_to_the_attempt_not_the_lead_and_is_hidden_after_success(): void
    {
        $setting = Setting::create(['user_id' => 1, 'settings' => json_encode([
            ['queue_uuid' => 'a', 'name' => 'Тест 1'],
            ['queue_uuid' => 'b', 'name' => 'Тест 2'],
        ])]);
        $row = ['user_id' => 1, 'distribution_setting_id' => $setting->id, 'lead_id' => 52342605,
            'type' => Setting::STRATEGY_ROTATION, 'outcome' => DistributionOutcome::OffShift->value];
        $assigned = Transaction::create($row + ['status' => true, 'queue_uuid' => 'a']);
        $skipped = Transaction::create($row + ['status' => false, 'queue_uuid' => 'b']);

        Livewire::test(ListTransactions::class)
            ->assertSeeInOrder(['Статус', 'Причина', 'Шаблон'])
            ->assertTableColumnFormattedStateSet('status', 'Распределена', $assigned)
            ->assertTableColumnStateSet('reason', null, $assigned)
            ->assertTableColumnFormattedStateSet('status', 'Не распределена', $skipped)
            ->assertTableColumnStateSet('reason', 'Никто не на смене', $skipped)
            ->assertSeeText('Никто не на смене')
            ->filterTable('template', 'a')->assertDontSeeText('Никто не на смене')
            ->filterTable('template', 'b')->assertSeeText('Никто не на смене');
    }

    private function createShiftQueue(): Setting
    {
        DB::statement('CREATE TABLE amocrm_staffs (id INTEGER PRIMARY KEY, staff_id INTEGER, user_id INTEGER,
            active INTEGER DEFAULT 1, distribution_available INTEGER DEFAULT 1)');
        DB::statement('CREATE TABLE distribution_schedulers (id INTEGER PRIMARY KEY, staff_id INTEGER,
            user_id INTEGER, queue_uuid TEXT, settings TEXT, updated_at DATETIME)');
        DB::table('amocrm_staffs')->insert(['id' => 5, 'staff_id' => 51, 'user_id' => 1]);
        $setting = Setting::create(['user_id' => 1, 'active' => true, 'settings' => json_encode([
            ['queue_uuid' => 'shift', 'name' => 'Тест 2', 'staffs' => [51]],
        ])]);
        DB::table('distribution_schedulers')->insert([
            'staff_id' => 5, 'user_id' => 1, 'queue_uuid' => 'shift', 'updated_at' => '2026-12-21 12:00:00',
            'settings' => json_encode(['mode' => 'cycle', 'timezone' => 'Europe/Moscow',
                'cycle' => ['anchor_date' => '2026-12-20', 'work_days' => 2, 'rest_days' => 2,
                    'from' => '09:00', 'to' => '18:00']]),
        ]);
        return $setting;
    }

    public function test_attempt_outside_the_only_shift_records_the_reason_even_if_schedule_later_changes(): void
    {
        config(['backup.notifications.mail.to' => 'qa@example.test']);
        $this->travelTo(now('Europe/Moscow')->setDate(2026, 12, 22)->setTime(16, 51));
        $setting = $this->createShiftQueue();
        DB::table('accounts')->insert(['id' => 1, 'user_id' => 1, 'active' => 1, 'subdomain' => 'test']);
        $record = Transaction::create(['user_id' => 1, 'distribution_setting_id' => $setting->id,
            'queue_uuid' => 'shift', 'type' => Setting::STRATEGY_ROTATION, 'schedule' => true, 'lead_id' => 52342605]);

        $this->artisan('app:distribution-responsible-send', [
            'transaction' => $record->id, 'account' => 1, 'setting' => $setting->id, 'user' => 1,
        ])->assertSuccessful();

        $this->assertSame(DistributionOutcome::OffShift->value, $record->refresh()->outcome);
        $this->assertNull($record->staff_amocrm_id);
        DB::table('distribution_schedulers')->update(['settings' => '{"mode":"always"}']);
        Livewire::test(ListTransactions::class)->assertSeeText('Никто не на смене');
    }

    public function test_legacy_schedule_hint_needs_a_matching_unchanged_schedule(): void
    {
        $setting = $this->createShiftQueue();
        $record = Transaction::create(['user_id' => 1, 'distribution_setting_id' => $setting->id,
            'queue_uuid' => 'shift', 'type' => Setting::STRATEGY_ROTATION, 'schedule' => true, 'outcome' => null]);
        $record->forceFill(['created_at' => '2026-12-22 16:51:00'])->save();
        Livewire::test(ListTransactions::class)->assertSeeText('По текущему графику смены не было');
        DB::table('distribution_schedulers')->update(['updated_at' => '2026-12-23 12:00:00']);
        Livewire::test(ListTransactions::class)->assertSeeText('Причина не сохранена');
        $this->assertNull($record->refresh()->outcome);
    }
}
