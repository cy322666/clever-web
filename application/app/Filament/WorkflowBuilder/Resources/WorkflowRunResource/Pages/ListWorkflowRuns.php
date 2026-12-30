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
        $this->redirectSelectedRun();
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
            ->when($this->historyErrorsOnly, fn (Builder $query): Builder => $query->where('status', RunStatus::FAILED))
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

        return WorkflowRunResource::getEloquentQuery()->whereKey($selectedId)->firstOrFail();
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
        $workflowId = request()->integer('workflow_id');

        if ($workflowId > 0) {
            $parameters['workflow_id'] = $workflowId;
        }

        return $parameters;
    }

}
