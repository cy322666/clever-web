<?php

namespace Tests\Unit\Workflows;

use App\Filament\WorkflowBuilder\Resources\WorkflowResource\Pages\WorkflowHistory;
use App\Filament\WorkflowBuilder\Resources\WorkflowRunResource;
use App\Filament\WorkflowBuilder\Resources\WorkflowRunResource\Pages\ListWorkflowRuns;
use App\Models\User;
use App\Models\Workflows\Workflow;
use App\Models\Workflows\WorkflowRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Support\WorkflowListDatabase;
use Tests\TestCase;

class WorkflowHistoryFilterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        WorkflowListDatabase::prepare();
        Http::preventStrayRequests();
        Schema::table('workflow_runs', function ($t) {
            $t->string('ulid')->nullable(); $t->json('context_data')->nullable();
            $t->timestamp('started_at')->nullable(); $t->timestamp('completed_at')->nullable();
            $t->integer('triggered_by')->nullable();
            $t->unsignedBigInteger('triggerable_id')->nullable();
        });
        (require database_path('migrations/2026_06_09_160734_create_workflow_run_steps_table.php'))->up();
        $this->actingAs(User::findOrFail(1));
        foreach ([[1, 1], [2, 1], [3, 2]] as [$id, $owner]) {
            $flow = (new Workflow)->forceFill(['id' => $id, 'user_id' => $owner, 'name' => 'Поток '.$id,
                'is_active' => false, 'definition' => ['trigger' => ['type' => $id === 2 ? 'schedule' : 'manual'], 'actions' => []]]);
            $flow->save();
        }
        foreach ([[1, 1, 1, 'failed'], [2, 1, 1, 'completed'], [3, 1, 1, 'running'], [4, 1, 2, 'failed'], [5, 2, 3, 'failed']] as [$id, $owner, $flow, $status]) {
            DB::table('workflow_runs')->insert(['id' => $id, 'user_id' => $owner, 'workflow_id' => $flow,
                'status' => $status, 'created_at' => now()->subMinutes(200 - $id),
                'context_data' => json_encode(['variables' => ['_definition_snapshot' => ['actions' => []]]])]);
        }
    }

    public function test_filter_is_applied_before_the_history_limit_and_keeps_owner_and_workflow_scope(): void
    {
        for ($id = 6; $id <= 125; $id++) {
            DB::table('workflow_runs')->insert(['id' => $id, 'user_id' => 1, 'workflow_id' => 1,
                'status' => 'completed', 'created_at' => now()->subMinutes(200 - $id)]);
        }
        $accountHistory = Livewire::test(ListWorkflowRuns::class);
        $this->assertSame(124, $accountHistory->instance()->getTableRecords()->total());
        $accountHistory->set('historyErrorsOnly', true);
        $this->assertSame(2, $accountHistory->instance()->getTableRecords()->total());
        $filtered = Livewire::withQueryParams(['workflow_id' => 1, 'errors' => 1])->test(ListWorkflowRuns::class);
        $this->assertSame([1], $filtered->instance()->getTableRecords()->pluck('id')->all());

        Http::assertNothingSent();
    }

    public function test_legacy_workflow_history_opens_the_shared_list_with_its_filters(): void
    {
        Livewire::withQueryParams(['errors' => 1])->test(WorkflowHistory::class, ['record' => 1])
            ->assertRedirect(WorkflowRunResource::getUrl('index', ['workflow_id' => 1, 'errors' => 1]));
    }

    public function test_history_link_survives_polling_and_resets_and_changes_like_a_visible_filter(): void
    {
        $page = Livewire::withQueryParams(['workflow_id' => 1])->test(ListWorkflowRuns::class);
        $this->assertSame([3, 2, 1], $page->instance()->getTableRecords()->pluck('id')->all());
        $page->call('$refresh');
        $this->assertSame([3, 2, 1], $page->instance()->getTableRecords()->pluck('id')->all());
        $this->assertSame(1, (int) $page->get('tableFilters.workflow_id.value'));
        $page->set('tableFilters.workflow_id.value', '2');
        $this->assertSame([4], $page->instance()->getTableRecords()->pluck('id')->all());
        $this->assertStringContainsString('workflow_id=2', $page->instance()->getHistoryIndexUrl());
        $page->call('resetTableFiltersForm');
        $this->assertSame(4, $page->instance()->getTableRecords()->total());
        $this->assertStringNotContainsString('workflow_id=', $page->instance()->getHistoryIndexUrl());
    }

    public function test_direct_history_link_is_not_intersected_with_previous_session_filters(): void
    {
        Livewire::test(ListWorkflowRuns::class)->set('tableFilters.workflow_id.value', '2');
        $page = Livewire::withQueryParams(['workflow_id' => 1, 'errors' => 1])->test(ListWorkflowRuns::class);
        $this->assertSame([1], $page->instance()->getTableRecords()->pluck('id')->all());
        $this->assertSame(['failed'], $page->get('tableFilters.status.values'));
        $page->call('resetTableFiltersForm')->assertSet('historyErrorsOnly', false);
        $this->assertSame(4, $page->instance()->getTableRecords()->total());
    }

    public function test_history_offers_each_actual_status_and_a_matching_workflow_title(): void
    {
        $page = Livewire::test(ListWorkflowRuns::class);
        $options = $page->instance()->getTable()->getFilter('status')->getOptions();
        foreach (\Leek\FilamentWorkflows\Enums\RunStatus::cases() as $status) {
            $this->assertSame($status->getLabel(), $options[$status->value] ?? null);
        }
        $this->assertSame('Поток', $page->instance()->getTable()->getColumn('workflow_name')->getLabel());
        $page->set('tableFilters.status.values', ['running']);
        $this->assertSame([3], $page->instance()->getTableRecords()->pluck('id')->all());
    }

    public function test_start_sort_uses_the_same_timestamp_shown_in_the_column(): void
    {
        DB::table('workflow_runs')->where('id', 1)->update(['started_at' => now()->subMinutes(1)]);
        DB::table('workflow_runs')->where('id', 2)->update(['started_at' => now()->subDays(1)]);
        $page = Livewire::test(ListWorkflowRuns::class)->sortTable('started_at', 'asc');
        $this->assertSame([2, 3, 4, 1], $page->instance()->getTableRecords()->pluck('id')->all());
        $page->sortTable('started_at', 'desc');
        $this->assertSame([1, 4, 3, 2], $page->instance()->getTableRecords()->pluck('id')->all());
    }

    public function test_entity_filter_does_not_turn_an_invalid_id_into_another_record(): void
    {
        DB::table('workflow_runs')->where('id', 1)->update(['triggerable_id' => 13]);
        $page = Livewire::test(ListWorkflowRuns::class)->set('tableFilters.entity_id.value', '13');
        $this->assertSame([1], $page->instance()->getTableRecords()->pluck('id')->all());
        foreach (['1e3', '-13', '1.3'] as $value) {
            $page->set('tableFilters.entity_id.value', $value);
            $this->assertSame([], $page->instance()->getTableRecords()->pluck('id')->all());
        }
    }

    public function test_live_filter_has_an_empty_state_and_can_be_cleared(): void
    {
        $page = Livewire::test(ListWorkflowRuns::class)->set('historyErrorsOnly', true);
        $this->assertSame(2, $page->instance()->getTableRecords()->total());
        DB::table('workflow_runs')->where('user_id', 1)->where('status', 'failed')->update(['status' => 'completed']);
        $page->call('$refresh');
        $this->assertSame(0, $page->instance()->getTableRecords()->total());
        $page->set('historyErrorsOnly', false)->assertHasNoErrors();
        $this->assertSame(4, $page->instance()->getTableRecords()->total());
        Http::assertNothingSent();
    }

    public function test_legacy_run_links_open_the_debugger_directly(): void
    {
        $url = WorkflowRunResource::debugUrl(WorkflowRun::findOrFail(1));
        Livewire::withQueryParams(['run' => 1])->test(WorkflowHistory::class, ['record' => 1])->assertRedirect($url);
        Livewire::withQueryParams(['run' => 1])->test(ListWorkflowRuns::class)->assertRedirect($url);
    }

    public function test_account_history_lists_runs_before_opening_any_details(): void
    {
        Livewire::test(ListWorkflowRuns::class)
            ->assertStatus(200)
            ->assertDontSee('Группы сценариев')
            ->assertDontSee('Тип запуска')
            ->assertSee('Поток 1')
            ->assertSee('Поток 2')
            ->assertDontSee('Поток 3')
            ->assertSee('Длительность')
            ->assertDontSee('ID запуска')
            ->assertSee('/history/1/editor', false)
            ->assertDontSee('workflow-execution-viewer', false)
            ->set('historyRunId', 1)
            ->assertRedirect(WorkflowRunResource::debugUrl(WorkflowRun::findOrFail(1)));
    }

    public function test_history_ignores_legacy_folders_and_keeps_start_type_filtering(): void
    {
        $page = Livewire::withQueryParams(['folder' => 'Продажи'])->test(ListWorkflowRuns::class)
            ->assertActionDoesNotExist('createFolder')
            ->assertDontSee('folder=', false)
            ->assertDontSee('workflow-folders', false)
            ->assertDontSee('Группы сценариев');

        $this->assertSame(4, $page->instance()->getTableRecords()->total());
        $this->assertStringEndsWith('/history/4/editor', $page->instance()->getHistoryRunUrl(WorkflowRun::findOrFail(4)));
        $this->assertStringNotContainsString('folder=', $page->instance()->getHistoryIndexUrl());

        $page->call('selectLaunchType', 'schedule')->assertSet('workflowLaunchFilter', 'schedule');
        $this->assertSame([4], $page->instance()->getTableRecords()->pluck('id')->all());

        $page->call('selectLaunchType', 'manual')
            ->assertSet('workflowLaunchFilter', 'manual');
        $this->assertSame(3, $page->instance()->getTableRecords()->total());
        $this->assertStringEndsWith('/history/1/editor', $page->instance()->getHistoryRunUrl(WorkflowRun::findOrFail(1)));

        $page->set('workflowLaunchFilter', 'unknown');
        $this->assertSame(0, $page->instance()->getTableRecords()->total());
        $page->set('workflowLaunchFilter', null);
        $this->assertSame(4, $page->instance()->getTableRecords()->total());
        Http::assertNothingSent();
    }

    public function test_status_filter_applies_without_an_apply_button_and_stays_within_the_account(): void
    {
        $page = Livewire::test(ListWorkflowRuns::class)
            ->set('tableFilters.status.values', ['failed']);

        $this->assertSame([4, 1], $page->instance()->getTableRecords()->getCollection()->modelKeys());
        Http::assertNothingSent();
    }

    public function test_account_history_cannot_open_another_clients_run(): void
    {
        $page = new ListWorkflowRuns;
        $this->assertNull($page->getSelectedRun());
        $page->historyRunId = 1;
        $this->assertSame(1, $page->getSelectedRun()?->getKey());

        $page->historyRunId = 5;
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        $page->getSelectedRun();
    }

    public function test_legacy_link_cannot_open_a_run_from_another_workflow(): void
    {
        Livewire::withQueryParams(['run' => 4])->test(WorkflowHistory::class, ['record' => 1])->assertNotFound();
    }

    public function test_runs_without_a_saved_schema_still_open_the_debugger(): void
    {
        DB::table('workflow_runs')->where('id', 1)->update(['context_data' => null]);
        $url = WorkflowRunResource::debugUrl(WorkflowRun::findOrFail(1));
        $this->assertStringEndsWith('/history/1/editor', $url);
        Livewire::withQueryParams(['run' => 1])->test(WorkflowHistory::class, ['record' => 1])
            ->assertRedirect($url);
        Livewire::withQueryParams(['run' => 1])->test(ListWorkflowRuns::class)
            ->assertRedirect($url);
    }

    public function test_filtered_history_keeps_old_manual_runs_clickable(): void
    {
        Schema::table('workflow_runs', fn ($table) => $table->string('trigger_source')->nullable());
        DB::table('workflow_runs')->where('id', 1)->update(['trigger_source' => 'manual', 'context_data' => null]);
        $page = Livewire::test(ListWorkflowRuns::class)->set('tableFilters.trigger_source.values', ['manual'])
            ->assertSee('/history/1/editor', false);
        $this->assertSame([1], $page->instance()->getTableRecords()->getCollection()->modelKeys());
        Http::assertNothingSent();
    }

    public function test_account_history_does_not_show_false_millisecond_precision(): void
    {
        $started = now()->startOfSecond();
        $run = (new WorkflowRun)->forceFill([
            'status' => 'completed',
            'started_at' => $started,
            'completed_at' => $started->copy()->addMilliseconds(61),
        ]);

        $this->assertSame('менее 1 с', WorkflowRunResource::runDuration($run));
        $run->completed_at = $started->copy()->addSeconds(2);
        $this->assertSame('2 с', WorkflowRunResource::runDuration($run));
    }

    public function test_account_history_shows_hundredths_for_new_runs(): void
    {
        $started = now()->startOfSecond()->addMilliseconds(250);
        $run = WorkflowRun::findOrFail(3);
        $this->travelTo($started, fn () => $run->markRunning());
        $this->travelTo($started->copy()->addMilliseconds(61), fn () => $run->refresh()->markCompleted());

        $run->refresh();
        $this->assertSame('250000', $run->started_at->format('u'), $run->getRawOriginal('started_at'));
        $this->assertSame('311000', $run->completed_at->format('u'), $run->getRawOriginal('completed_at'));
        $this->assertSame('0,06 с', WorkflowRunResource::runDuration($run));
        Livewire::test(ListWorkflowRuns::class)->assertSee('0,06 с');

        $this->travelTo($started->copy()->addMilliseconds(1234), fn () => $run->markCompleted());
        $this->assertSame('1,23 с', WorkflowRunResource::runDuration($run->refresh()));

        $this->travelTo($started->copy()->addMilliseconds(59999), fn () => $run->markCompleted());
        $this->assertSame('1 мин. 0,00 с', WorkflowRunResource::runDuration($run->refresh()));
    }

    public function test_history_links_to_the_initiating_card_and_keeps_entityless_runs_empty(): void
    {
        DB::table('accounts')->insert([
            ['id' => 11, 'user_id' => 1, 'widget' => 'workflows', 'active' => true, 'subdomain' => 'history-owner'],
            ['id' => 22, 'user_id' => 2, 'widget' => 'workflows', 'active' => true, 'subdomain' => 'another-owner'],
        ]);
        foreach ([1 => ['lead', 123], 2 => ['contact', 456], 3 => ['company', 789]] as $id => [$entity, $entityId]) {
            DB::table('workflow_runs')->where('id', $id)->update(['context_data' => json_encode([
                'trigger_data' => ['entity' => $entity, 'item' => ['id' => $entityId], 'account' => ['id' => 11]],
                'variables' => ['_definition_snapshot' => ['actions' => []]],
                'step_outputs' => ['created' => ['entity_type' => 'lead', 'entity_id' => 999]],
            ])]);
        }

        $page = Livewire::test(ListWorkflowRuns::class)
            ->assertSee('Сущность')
            ->assertSee('Сделка #123')
            ->assertSee('Контакт #456')
            ->assertSee('Компания #789')
            ->assertSee('https://history-owner.amocrm.ru/leads/detail/123', false)
            ->assertSee('https://history-owner.amocrm.ru/contacts/detail/456', false)
            ->assertSee('https://history-owner.amocrm.ru/companies/detail/789', false)
            ->assertDontSee('another-owner.amocrm.ru', false)
            ->assertDontSee('Сделка #999');

        $column = $page->instance()->getTable()->getColumn('trigger_entity');
        $column->record($page->instance()->getTableRecords()->firstWhere('id', 4));
        $this->assertNull($column->getState());
        $this->assertNull($column->getUrl());
        $this->assertTrue($column->shouldOpenUrlInNewTab());
        Http::assertNothingSent();
    }

    public function test_entity_links_use_preloaded_accounts_without_queries_per_row(): void
    {
        $owner = User::findOrFail(1);
        $owner->setRelation('accounts', collect([
            (new \App\Models\Core\Account)->forceFill(['id' => 11, 'user_id' => 1, 'widget' => 'workflows', 'active' => true, 'subdomain' => 'current']),
            (new \App\Models\Core\Account)->forceFill(['id' => 12, 'user_id' => 1, 'widget' => 'workflows', 'active' => false, 'subdomain' => 'original']),
        ]));
        DB::enableQueryLog();
        DB::flushQueryLog();

        foreach (range(1, 50) as $id) {
            $run = (new WorkflowRun)->forceFill(['user_id' => 1, 'context_data' => ['trigger_data' => [
                'entity' => 'lead', 'lead' => ['id' => $id], 'account' => ['id' => 12],
            ]]]);
            $run->setRelation('owner', $owner);
            $this->assertSame('https://original.amocrm.ru/leads/detail/'.$id, WorkflowRunResource::triggerEntity($run)['url']);
        }

        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
        Http::assertNothingSent();
    }

    public function test_retained_trigger_index_is_used_without_confusing_changed_entities(): void
    {
        $run = WorkflowRun::findOrFail(1);
        $owner = User::findOrFail(1);
        $owner->setRelation('accounts', collect([
            (new \App\Models\Core\Account)->forceFill(['user_id' => 1, 'widget' => 'workflows', 'subdomain' => 'history-owner']),
        ]));
        $run->setRelation('owner', $owner);
        $run->setRelation('entityLinks', collect([
            (new \App\Models\Workflows\WorkflowRunEntity)->forceFill(['source' => 'step', 'entity_type' => 'lead', 'entity_id' => 999]),
            (new \App\Models\Workflows\WorkflowRunEntity)->forceFill(['source' => 'trigger', 'entity_type' => 'lead', 'entity_id' => 123]),
        ]));

        $this->assertSame(['label' => 'Сделка #123', 'url' => 'https://history-owner.amocrm.ru/leads/detail/123'], WorkflowRunResource::triggerEntity($run));
        $run->setRelation('entityLinks', collect());
        $this->assertNull(WorkflowRunResource::triggerEntity($run));
        Http::assertNothingSent();
    }
}
