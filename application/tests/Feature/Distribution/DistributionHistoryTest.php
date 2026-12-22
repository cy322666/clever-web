<?php

namespace Tests\Feature\Distribution;

use App\Filament\Resources\Integrations\Distribution\TransactionsResource\Pages\ListTransactions;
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
    public function test_history_shows_the_matching_queue_and_a_read_only_status(): void
    {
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
        ] as $migration) {
            (require database_path("migrations/{$migration}.php"))->up();
        }

        $this->actingAs(User::findOrFail(1));
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $setting = Setting::create(['user_id' => 1, 'settings' => json_encode([
            ['queue_uuid' => 'sales', 'name' => 'Продажи'],
            ['queue_uuid' => 'support', 'name' => 'Поддержка'],
            ['queue_uuid' => 'unnamed', 'name' => ''],
            ['name' => 'Архив'],
        ])]);
        $row = ['user_id' => 1, 'distribution_setting_id' => $setting->id, 'type' => Setting::STRATEGY_ROTATION];
        $moved = Transaction::create($row + ['template' => 0, 'queue_uuid' => 'support', 'status' => true]);
        $legacy = Transaction::create($row + ['template' => 0, 'status' => false]);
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
            ->assertTableColumnDoesNotExist('user.email')
            ->assertTableColumnFormattedStateSet('created_at', $moved->created_at->format('d.m H:i'), $moved)
            ->assertTableColumnFormattedStateSet('status', 'Распределена', $moved)
            ->assertTableColumnFormattedStateSet('status', 'Не распределена', $legacy)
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
}
