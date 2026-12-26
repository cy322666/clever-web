<?php

namespace Tests\Unit\Workflows;

use App\Filament\WorkflowBuilder\Resources\WorkflowResource\Pages\ListWorkflows;
use App\Models\User;
use App\Models\Workflows\Workflow;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Support\WorkflowListDatabase;
use Tests\TestCase;

class WorkflowLatestRunTest extends TestCase
{
    public function test_the_list_links_to_the_latest_run_and_handles_never_started_workflows(): void
    {
        WorkflowListDatabase::prepare();
        Schema::table('workflow_runs', function (Blueprint $table): void {
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->json('context_data')->nullable();
        });
        $this->actingAs(User::findOrFail(1));
        foreach (['С запуском', 'Без запусков'] as $name) {
            $flow = (new Workflow)->forceFill(['name' => $name, 'user_id' => 1, 'is_active' => false, 'trigger_type' => 'manual', 'definition' => ['trigger' => ['type' => 'manual'], 'actions' => []]]);
            $flow->saveQuietly();
        }
        $id = Workflow::where('name', 'С запуском')->value('id');
        $snapshot = json_encode(['variables' => ['_definition_snapshot' => ['actions' => []]]]);
        DB::table('workflow_runs')->insert([
            ['id' => 10, 'user_id' => 1, 'workflow_id' => $id, 'status' => 'completed', 'created_at' => now(), 'started_at' => now(), 'completed_at' => now(), 'context_data' => $snapshot],
            ['id' => 11, 'user_id' => 1, 'workflow_id' => $id, 'status' => 'failed', 'created_at' => '2026-12-25 13:35:00', 'started_at' => '2026-12-25 13:36:00', 'completed_at' => '2026-12-25 13:36:02', 'context_data' => $snapshot],
        ]);
        $page = Livewire::test(ListWorkflows::class)->assertStatus(200)->assertSee('Последний запуск')->assertSee('Не запускался');
        $page->assertSee('/history/11/editor', false)->assertDontSee('/history/10/editor', false);
        $this->assertSame(11, $page->instance()->getTableRecords()->firstWhere('id', $id)->latestRun->id);
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">'.$page->html());
        $xpath = new \DOMXPath($document);
        $runCell = '//td[contains(@class, "fi-ta-cell-latest-run")]';
        $runLink = $runCell.'//a[contains(@href, "/history/11/editor")]';
        $this->assertSame('25.12 13:36', $xpath->evaluate('normalize-space('.$runLink.')'));
        $this->assertSame(1, $xpath->query($runLink.'//svg[contains(@class, "fi-color-danger")]')->length);
        $this->assertSame(0, $xpath->query($runLink.'//*[contains(@class, "fi-badge")]')->length);
        $this->assertSame(1, $xpath->query($runCell.'[contains(., "Не запускался") and not(.//svg)]')->length);
        $this->assertSame(0, $xpath->query('//td[contains(@class, "fi-ta-cell-name")]//*[contains(@class, "fi-ta-text-description")]')->length);
        $this->assertSame(2, $xpath->query('//td[contains(@class, "fi-ta-cell-trigger-type") and contains(., "Ручной запуск")]')->length);
        $this->assertSame(2, $xpath->query('//td[contains(@class, "fi-ta-cell-updated-at") and contains(., "назад")]')->length);
        $this->assertSame(1, $xpath->query('//th[contains(@class, "fi-ta-header-cell-trigger-type") and contains(., "Тип запуска")]')->length);
        $this->assertSame(1, $xpath->query('//th[contains(@class, "fi-ta-header-cell-updated-at") and contains(., "Изменён")]')->length);
    }
}
