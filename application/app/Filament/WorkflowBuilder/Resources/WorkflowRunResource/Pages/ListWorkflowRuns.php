<?php

namespace App\Filament\WorkflowBuilder\Resources\WorkflowRunResource\Pages;

use App\Filament\WorkflowBuilder\Resources\WorkflowRunResource;
use App\Models\Workflows\WorkflowRun;
use App\Services\Workflows\WorkflowSidebar;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Leek\FilamentWorkflows\Enums\RunStatus;
use Livewire\Attributes\Url;

class ListWorkflowRuns extends ListRecords
{
    #[\Livewire\Attributes\Url(as: 'run')]
    public ?int $historyRunId = null;

    #[\Livewire\Attributes\Url(as: 'errors')]
    public bool $historyErrorsOnly = false;

    #[Url(as: 'workflow_id')]
    public ?int $historyWorkflowId = null;

    #[Url(as: 'launch')]
    public ?string $workflowLaunchFilter = null;

    protected static string $resource = WorkflowRunResource::class;

    protected static ?string $title = 'История';

    protected ?string $subheading = null;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected string $view = 'filament.workflow-builder.workflow-account-history-page';

    public function mount(): void
    {
        parent::mount();
        // Translate existing history links into the visible filters before Filament
        // restores a previous visit. Livewire polling does not carry GET parameters.
        if ($this->historyWorkflowId > 0) {
            $this->tableFilters['workflow_id']['value'] = (string) $this->historyWorkflowId;
        }
        if ($this->historyErrorsOnly) {
            $this->tableFilters['status']['values'] = [RunStatus::FAILED->value];
        }
        $this->redirectSelectedRun();
    }

    public function updatedHistoryErrorsOnly(): void
    {
        $this->tableFilters['status']['values'] = $this->historyErrorsOnly ? [RunStatus::FAILED->value] : [];
        $this->resetPage();
    }

    protected function handleTableFilterUpdates(): void
    {
        if ($this->historyWorkflowId !== null) {
            $this->historyWorkflowId = (int) ($this->tableFilters['workflow_id']['value'] ?? 0) ?: null;
        }
        if ($this->historyErrorsOnly) {
            $this->historyErrorsOnly = ($this->tableFilters['status']['values'] ?? []) === [RunStatus::FAILED->value];
        }
        parent::handleTableFilterUpdates();
    }

    public function updatedHistoryRunId(): void
    {
        $this->redirectSelectedRun();
    }

    private function redirectSelectedRun(): void
    {
        if ($run = $this->getSelectedRun()) {
            $this->redirect(WorkflowRunResource::debugUrl($run) ?? $this->getHistoryIndexUrl());
        }
    }

    public function getHeading(): string|Htmlable|null
    {
        return 'История';
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    protected function getHeaderActions(): array
    {
        return [];
    }

    protected function getTableQuery(): Builder
    {
        return WorkflowRunResource::getEloquentQuery()
            ->when($this->workflowLaunchFilter !== null, function (Builder $query): Builder {
                $types = WorkflowSidebar::launchTypeGroups()[$this->workflowLaunchFilter]['types'] ?? [];
                if ($types === []) {
                    return $query->whereRaw('1 = 0');
                }

                return $query->whereHas('workflow', function (Builder $workflowQuery) use ($types): void {
                    $workflowQuery->where(function (Builder $workflowQuery) use ($types): void {
                        foreach ($types as $type) {
                            $workflowQuery->orWhere(fn (Builder $query): Builder => $query->withStartType($type));
                        }
                    });
                });
            });
    }

    public function selectLaunchType(string $key): void
    {
        abort_unless(array_key_exists($key, WorkflowSidebar::launchTypeGroups()), 404);

        $this->workflowLaunchFilter = $key;
        $this->resetPage();
    }

    public function launchTypeOverview(): array
    {
        return WorkflowSidebar::launchTypeOverview();
    }

    public function getSelectedRun(): ?WorkflowRun
    {
        $selectedId = $this->historyRunId ?? request()->integer('run');
        if ($selectedId <= 0) {
            return null;
        }

        return WorkflowRunResource::getEloquentQuery()
            ->when($this->historyWorkflowId > 0, fn (Builder $query) => $query->where('workflow_id', $this->historyWorkflowId))
            ->whereKey($selectedId)->firstOrFail();
    }

    public function getHistoryIndexUrl(): string
    {
        return WorkflowRunResource::getUrl('index', $this->historyUrlParameters());
    }

    public function getHistoryRunUrl(WorkflowRun $run): ?string
    {
        return WorkflowRunResource::debugUrl($run);
    }

    private function historyUrlParameters(): array
    {
        $parameters = [];
        if ($this->historyErrorsOnly) {
            $parameters['errors'] = 1;
        }
        if ($this->workflowLaunchFilter !== null) {
            $parameters['launch'] = $this->workflowLaunchFilter;
        }
        $workflowId = (int) ($this->tableFilters['workflow_id']['value'] ?? $this->historyWorkflowId);

        if ($workflowId > 0) {
            $parameters['workflow_id'] = $workflowId;
        }

        return $parameters;
    }

}
