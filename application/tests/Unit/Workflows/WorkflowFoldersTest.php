<?php

namespace Tests\Unit\Workflows;

use App\Filament\WorkflowBuilder\Resources\WorkflowResource;
use App\Filament\WorkflowBuilder\Resources\WorkflowResource\Pages\ListWorkflows;
use App\Models\User;
use App\Models\Workflows\Workflow;
use App\Services\Workflows\WorkflowTransfer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\WorkflowListDatabase;
use Tests\TestCase;

class WorkflowFoldersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        WorkflowListDatabase::prepare();
        $this->actingAs(User::findOrFail(1));
    }

    public function test_list_and_import_dialog_have_no_folder_controls_or_actions(): void
    {
        $record = $this->workflow('Входящие заявки');
        $page = Livewire::withQueryParams(['folder' => 'old'])->test(ListWorkflows::class)
            ->assertStatus(200)->assertSee('Входящие заявки')
            ->assertDontSee('workflow-metrics', false)
            ->assertTableActionDoesNotExist('move_workflow')
            ->assertTableActionVisible('rename_workflow', $record)
            ->assertTableActionVisible('workflow_history', $record)
            ->assertTableActionVisible('duplicate_workflow', $record)
            ->assertTableActionVisible('delete', $record)
            ->assertActionDoesNotExist('createFolder')
            ->assertActionDoesNotExist('renameFolder')
            ->assertActionDoesNotExist('deleteFolder')
            ->assertDontSee('folder=', false)
            ->mountAction('importWorkflow')
            ->assertActionMounted('importWorkflow');
        $component = $page->instance();
        $this->assertSame('Импорт потока', $component->getMountedAction()->getModalHeading());
        $schema = $component->getSchema($component->getMountedActionSchemaName());
        $this->assertSame(['file'], array_keys($schema->getFlatFields(withHidden: true)));
        $html = $schema->toHtml();
        $this->assertStringContainsString('JSON-файл', $html);
        $this->assertStringNotContainsString('Папка', $html);
        $this->assertStringNotContainsString('Без папки', $html);
        $this->assertFalse(method_exists($component, 'selectFolder'));

        $json = WorkflowTransfer::encode('Копия из JSON', $record->definition);
        $page->set('mountedActions.0.data.file', [UploadedFile::fake()->createWithContent('scenario.json', $json)])
            ->callMountedAction()
            ->assertHasNoActionErrors();
        $imported = Workflow::where('name', 'Копия из JSON')->sole();
        $this->assertFalse($imported->is_active);
        $this->assertSame(1, $imported->user_id);
        $page->assertRedirect(WorkflowResource::getUrl('edit', ['record' => $imported]));
    }

    public function test_removal_backs_up_memberships_and_preserves_all_workflows_and_runs(): void
    {
        $disk = Storage::fake('local');
        $migration = require database_path('migrations/2026_12_30_111500_remove_workflow_folders.php');
        $migration->down();
        DB::table('workflow_folders')->insert([
            ['user_id' => 1, 'name' => 'Архив'],
            ['user_id' => 2, 'name' => 'Архив'],
        ]);
        $record = $this->workflow('Входящие заявки');
        $other = $this->workflow('Заявки с сайта');
        $foreign = $this->workflow('Чужой сценарий', 2);
        $deleted = $this->workflow('Удалённый сценарий');
        DB::table('workflows')->where('id', $deleted->id)->update(['deleted_at' => now()]);
        DB::table('workflows')->whereIn('id', [$record->id, $foreign->id, $deleted->id])->update(['group_name' => 'Архив']);
        DB::table('workflow_runs')->insert(['user_id' => 1, 'workflow_id' => $record->id, 'status' => 'completed']);
        $before = DB::table('workflows')->orderBy('id')->get()->map(fn ($row) => Arr::except((array) $row, 'group_name'));
        $runs = DB::table('workflow_runs')->get();
        $backup = [
            'folders' => DB::table('workflow_folders')->orderBy('id')->get()->all(),
            'memberships' => DB::table('workflows')->whereNotNull('group_name')->orderBy('id')->get(['id', 'user_id', 'group_name'])->all(),
        ];

        $migration->up();

        $this->assertFalse(Schema::hasTable('workflow_folders'));
        $this->assertFalse(Schema::hasColumn('workflows', 'group_name'));
        $files = $disk->files('private/backups/workflow-folders');
        $this->assertCount(1, $files);
        $this->assertEquals((object) $backup, json_decode($disk->get($files[0]), flags: JSON_THROW_ON_ERROR));
        $this->assertSame($before->all(), DB::table('workflows')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all());
        $this->assertEquals($runs, DB::table('workflow_runs')->get());

        $page = Livewire::withQueryParams(['folder' => 'Архив'])->test(ListWorkflows::class)
            ->assertSee($record->name)->assertSee($other->name)->assertDontSee('Чужой сценарий')
            ->assertDontSee('Архив')->assertDontSee('folder=', false);
        $this->assertEqualsCanonicalizing([$record->id, $other->id], $page->instance()->getTableRecords()->modelKeys());
        $copy = WorkflowResource::duplicateWorkflow($record->refresh());
        $this->assertArrayNotHasKey('group_name', $copy->fresh()->getAttributes());
    }

    public function test_failed_backup_stops_removal_before_schema_changes(): void
    {
        $migration = require database_path('migrations/2026_12_30_111500_remove_workflow_folders.php');
        $migration->down();
        DB::table('workflow_folders')->insert(['user_id' => 1, 'name' => 'Архив']);
        Storage::shouldReceive('disk')->with('local')->once()->andReturnSelf();
        Storage::shouldReceive('put')->once()->andReturnFalse();

        try {
            $migration->up();
            $this->fail('Expected the migration to stop.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Failed to verify workflow folder backup.', $e->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('workflows', 'group_name'));
        $this->assertSame('Архив', DB::table('workflow_folders')->sole()->name);
    }

    public function test_list_has_no_sidebar_and_keeps_legacy_launch_type_filtering(): void
    {
        $manual = $this->workflow('Ручной сценарий');
        $button = $this->workflow('Сценарий кнопки', 1, 'amo-button');
        $webhook = $this->workflow('Сценарий вебхука', 1, 'generic-webhook');
        $this->workflow('Чужой Digital Pipeline', 2, 'digital-pipeline');

        Livewire::test(ListWorkflows::class)
            ->assertStatus(200)
            ->assertDontSee('workflow-folders', false)
            ->assertDontSee('Группы сценариев')
            ->assertSee($manual->name)
            ->assertSee($button->name)
            ->assertSee($webhook->name)
            ->assertDontSee('Digital Pipeline')
            ->assertDontSee('Расписание')
            ->call('selectLaunchType', 'buttons')
            ->assertSet('workflowLaunchFilter', 'buttons')
            ->assertSee($button->name)
            ->assertDontSee($manual->name)
            ->assertDontSee($webhook->name);
    }

    public function test_launch_type_filter_includes_additional_start_nodes(): void
    {
        $workflow = $this->workflow('Несколько запусков');
        $workflow->forceFill(['definition' => array_replace($workflow->definition, [
            'additional_triggers' => [[
                'id' => 'trigger:webhook',
                'type' => 'generic-webhook',
                'config' => [],
            ]],
        ])])->saveQuietly();

        Livewire::test(ListWorkflows::class)
            ->assertDontSee('workflow-folders', false)
            ->call('selectLaunchType', 'webhooks')
            ->assertSee('Несколько запусков');
    }

    public function test_list_shows_only_runs_waiting_for_processing_in_the_queue_badge(): void
    {
        $workflow = $this->workflow('Очередь заявок');
        $this->workflow('Без очереди');

        foreach (['pending', 'pending', 'running', 'completed', 'failed'] as $status) {
            DB::table('workflow_runs')->insert([
                'workflow_id' => $workflow->getKey(),
                'user_id' => 1,
                'status' => $status,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $record = WorkflowResource::getEloquentQuery()->findOrFail($workflow->getKey());

        $this->assertSame(2, $record->queued_runs_count);

        $page = Livewire::withQueryParams(['folder' => 'old'])->test(ListWorkflows::class)
            ->assertStatus(200)
            ->assertSee('В очереди 2')
            ->assertDontSee('Открыть редактор');

        $this->assertSame(1, substr_count($page->html(), 'workflow-queue-inline-badge'));
        $this->assertStringNotContainsString('fi-ta-cell-queued_runs_count', $page->html());
    }

    private function workflow(string $name, int $owner = 1, string $triggerType = 'manual'): Workflow
    {
        $record = (new Workflow)->forceFill([
            'user_id' => $owner, 'name' => $name,
            'is_active' => true, 'trigger_type' => in_array($triggerType, ['generic-webhook', 'digital-pipeline'], true) ? 'webhook' : 'manual',
            'definition' => ['trigger' => ['type' => $triggerType, 'config' => []], 'actions' => [
                ['id' => 'note', 'type' => 'amocrm_add_note', 'config' => ['text' => 'Тест']],
            ]],
        ]);
        $record->saveQuietly();

        return $record;
    }
}
