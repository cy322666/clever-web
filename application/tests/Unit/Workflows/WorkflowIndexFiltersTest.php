<?php

namespace Tests\Unit\Workflows;

use App\Filament\WorkflowBuilder\Resources\WorkflowResource;
use App\Filament\WorkflowBuilder\Resources\WorkflowResource\Pages\ListWorkflows;
use App\Filament\WorkflowBuilder\Resources\WorkflowRunResource;
use App\Models\User;
use App\Models\Workflows\Workflow;
use App\Models\Workflows\WorkflowRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Support\WorkflowListDatabase;
use Tests\TestCase;

class WorkflowIndexFiltersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        WorkflowListDatabase::prepare();
        Http::preventStrayRequests();
        $this->actingAs(User::findOrFail(1));

        foreach ([[1, 1, true], [2, 1, false], [3, 1, true], [4, 2, false]] as [$id, $owner, $active]) {
            (new Workflow)->forceFill([
                'id' => $id, 'user_id' => $owner, 'name' => 'Сценарий '.$id,
                'group_name' => $id === 2 ? 'Продажи' : null,
                'is_active' => $active, 'trigger_type' => 'manual',
                'definition' => ['trigger' => ['type' => 'manual', 'config' => []], 'actions' => []],
            ])->saveQuietly();
        }

        foreach ([[1, 1, 'failed'], [2, 1, 'completed'], [3, 2, 'failed'], [4, 4, 'failed']] as [$id, $workflow, $status]) {
            DB::table('workflow_runs')->insert([
                'id' => $id, 'workflow_id' => $workflow, 'user_id' => $workflow === 4 ? 2 : 1,
                'status' => $status, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function test_event_types_have_short_labels_in_the_scenario_list_and_run_history(): void
    {
        $flow = Workflow::findOrFail(1);
        $flow->definition = [
            'trigger' => ['type' => 'amocrm-status-lead', 'name' => 'amoCRM: сменился статус'],
            'actions' => [],
        ];
        $flow->saveQuietly();

        Livewire::test(ListWorkflows::class)
            ->assertSee('Сменился статус')
            ->assertDontSee('amoCRM: сменился статус')
            ->assertSee('Ручной запуск');
        $this->assertSame('Сменился статус', WorkflowRunResource::triggerDescription(WorkflowRun::findOrFail(1)));
    }

    public function test_editor_binding_keeps_the_owner_scope_and_omits_list_statistics(): void
    {
        $this->assertNull(WorkflowResource::resolveRecordRouteBinding(4));
        $record = WorkflowResource::resolveRecordRouteBinding(1);
        $this->assertSame('Сценарий 1', $record->name);
        $this->assertFalse($record->relationLoaded('latestRun'));
        $this->assertFalse($record->relationLoaded('owner'));
        $this->assertArrayNotHasKey('runs_count', $record->getAttributes());
        $this->assertArrayNotHasKey('queued_runs_count', $record->getAttributes());
    }

    public function test_background_checks_only_render_changed_rows_or_expired_relative_dates(): void
    {
        $this->freezeTime();
        $page = Livewire::test(ListWorkflows::class)
            ->assertSee('wire:poll.5s="refreshWorkflowList"', false)
            ->call('refreshWorkflowList')->assertRenderSkipped();

        Workflow::whereKey(4)->update(['name' => 'Другой аккаунт']);
        $page->call('refreshWorkflowList')->assertRenderSkipped();

        Workflow::whereKey(1)->update(['name' => 'Сохранённый сценарий']);
        $page->call('refreshWorkflowList')->assertRenderNotSkipped()->assertSee('Сохранённый сценарий')
            ->call('refreshWorkflowList')->assertRenderSkipped();

        DB::table('workflow_runs')->where('workflow_id', 1)->update(['status' => 'pending']);
        $page->call('refreshWorkflowList')->assertRenderNotSkipped()->assertSee('В очереди 2');
        $page->set('tableSearch', 'Сценарий 2')->assertDontSee('Сохранённый сценарий')
            ->call('refreshWorkflowList')->assertRenderSkipped();

        $this->travel(1)->minute();
        $page->call('refreshWorkflowList')->assertRenderNotSkipped()->assertSee('Сценарий 2')
            ->assertDontSee('Сохранённый сценарий');
    }

    public function test_native_search_finds_scenarios_and_preserves_activation(): void
    {
        $page = Livewire::test(ListWorkflows::class)
            ->assertSee('tableSearch', false)
            ->set('tableSearch', 'Сценарий 2')
            ->assertDontSee('Активные фильтры');
        $this->assertEqualsCanonicalizing([2], $page->instance()->getTableRecords()->modelKeys());

        $page->set('tableSearch', '');
        $this->assertEqualsCanonicalizing([1, 2, 3], $page->instance()->getTableRecords()->modelKeys());
        $this->assertSame([], $page->instance()->getTable()->getFilters());
        $this->assertSame([true, false, true, false], array_map('boolval', DB::table('workflows')->orderBy('id')->pluck('is_active')->all()));
        Http::assertNothingSent();
    }

    public function test_removed_filter_state_is_ignored_and_search_respects_account_and_folder(): void
    {
        $page = Livewire::test(ListWorkflows::class)
            ->set('tableFilters', ['is_active' => ['value' => '0'], 'last_run_status' => ['value' => 'failed']]);
        $this->assertEqualsCanonicalizing([1, 2, 3], $page->instance()->getTableRecords()->modelKeys());

        $page->call('selectFolder', 'Продажи');
        $this->assertSame([2], $page->instance()->getTableRecords()->modelKeys());
        $page->set('tableSearch', 'Сценарий 1');
        $this->assertSame([], $page->instance()->getTableRecords()->modelKeys());
        Http::assertNothingSent();
    }
}
