<?php

namespace App\Filament\WorkflowBuilder\Resources\WorkflowResource\Pages;

use App\Filament\WorkflowBuilder\Resources\WorkflowResource;
use App\Filament\WorkflowBuilder\Resources\WorkflowRunResource;
use App\Models\Workflows\WorkflowRun;
use App\Services\Workflows\Testing\WorkflowReportSanitizer;
use App\Services\Workflows\WorkflowGraph;
use App\Services\Workflows\WorkflowInspectorSchema;
use App\Services\Workflows\WorkflowReplayPresentation;
use App\Services\Workflows\WorkflowRunReplay;
use App\Services\Workflows\WorkflowStartNodes;
use App\Workflows\Triggers\GenericWebhookTrigger;
use App\Workflows\Triggers\ScheduleTrigger;
use Illuminate\Support\Facades\Auth;
use Leek\FilamentWorkflows\Actions\ActionRegistry;
use Livewire\Attributes\Locked;

class ReplayWorkflow extends EditWorkflow
{
    use GuardsWorkflowReplay;

    protected string $view = 'filament.workflow-builder.workflow-replay-page';

    #[Locked]
    public int $replayRunId;

    #[Locked]
    public int $replayWorkflowId;

    #[Locked]
    public ?string $replayStartedAt = null;

    public function mount(int|string|null $run = null): void
    {
        abort_unless(Auth::id(), 403);
        $ownerId = (bool) Auth::user()?->is_root
            ? (int) WorkflowRun::withoutGlobalScope('tenant')->findOrFail((int) $run)->user_id
            : (int) Auth::id();
        $replay = WorkflowRunReplay::load((int) $run, $ownerId, includeSubstitutions: true);

        parent::mount($replay['workflow_id']);
        $this->loadHistoricalRun($replay);
    }

    protected function loadHistoricalRun(array $replay): void
    {
        $this->replayRunId = $replay['run_id'];
        $this->replayWorkflowId = $replay['workflow_id'];
        $this->replayStartedAt = $replay['started_at'];
        $this->replayRecordedOnly = $replay['historical_fallback'] ?? false;
        $this->definition = $replay['definition'];
        $this->loadFromDefinition();
        $this->debugInputMode = 'json';
        $this->debugInput = json_encode($replay['input'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $this->debugStartNodeId = $replay['input']['_workflow_start_node_id'] ?? 'trigger';
        $this->debugOpen = true;
        $this->debugReal = $this->debugRealConfirmed = false;
        $results = array_map(WorkflowReplayPresentation::presentResult(...), $this->explainDebugResults($replay['results']));
        $this->debugState = ['status' => 'historical', 'real' => false, 'run_id' => $replay['run_id'], 'results' => $results,
            'start_node_id' => $this->debugStartNodeId,
            'display_trigger_data' => \App\Services\Workflows\WorkflowOutputView::trigger($replay['input']),
            'replay_webhook_bodies' => WorkflowReplayPresentation::amoWebhookBodies($this->definition, $replay['input'], $this->debugStartNodeId, $this->replayRecordedOnly),
            'next_id' => null, 'error' => null];
        $this->nodeRunResults = collect($results)->keyBy('id')->all();
        $this->nodeRunResults[$this->debugStartNodeId] = ['historical' => true, 'status' => 'completed', 'output' => $replay['input']];
    }

    public function hydrate(): void
    {
        parent::hydrate();
        abort_unless(Auth::id() && WorkflowRunReplay::ownedRuns((int) Auth::id())->whereKey($this->replayRunId)->exists(), 404);
    }

    public function isWorkflowReplay(): bool
    {
        return true;
    }

    protected function refreshWorkflowRecordForSave(): void
    {
        abort(403);
    }

    protected function refreshWorkflowRecordForRuntime(): void
    {
        abort(403);
    }

    public function getTitle(): string
    {
        return 'Просмотр сохранённого запуска';
    }

    public function getReplayBackUrl(): string
    {
        return WorkflowRunResource::getUrl('index', ['workflow_id' => $this->replayWorkflowId]);
    }

    public function getReplayNodeSettings(): array
    {
        if ($this->replayRecordedOnly) return [];

        $settings = [];
        foreach (WorkflowStartNodes::all($this->definition) as $id => $start) {
            if (array_key_exists($id, $this->debugState['replay_webhook_bodies'] ?? [])) continue;

            $settings[$id] = $start['config'] ?? [];
        }
        foreach (WorkflowGraph::nodes($this->definition['actions'] ?? []) as $node) {
            $action = $node['step'];
            $settings[$action['id']] = $action['config'] ?? [];
        }

        return WorkflowReportSanitizer::sanitize($settings);
    }

    public function getReplayInspectorSchemas(): array
    {
        if ($this->replayRecordedOnly) return [];

        $registry = app(ActionRegistry::class);
        $compiler = app(WorkflowInspectorSchema::class);
        $schemas = [];
        foreach (WorkflowGraph::nodes($this->definition['actions'] ?? []) as $node) {
            $type = $node['step']['type'];
            if (!isset($schemas['action:'.$type]) && $registry->has($type)) {
                $schemas['action:'.$type] = $compiler->describe($this, $registry->getConfigSchema($type), $registry->getDefaultConfig($type), includeViews: false);
            }
        }

        foreach (WorkflowStartNodes::all($this->definition) as $start) {
            $type = $start['type'];
            if ($type === 'schedule') {
                $schemas['trigger:schedule'] ??= $compiler->describe($this, ScheduleTrigger::configSchema(), ScheduleTrigger::defaultConfig(), includeViews: false);
            } elseif ($type === 'generic-webhook') {
                $schemas['trigger:generic-webhook'] ??= $compiler->describe($this, GenericWebhookTrigger::configSchema(), ['source' => 'webhook'], includeViews: false);
            }
        }

        return $schemas;
    }

    public function inspectWorkflowDebugRun(int $runId): bool
    {
        WorkflowRunReplay::ownedRuns((int) Auth::id())
            ->where('workflow_id', $this->replayWorkflowId)
            ->findOrFail($runId);
        $this->redirect(WorkflowResource::getUrl('replay', ['run' => $runId]));

        return true;
    }
}
