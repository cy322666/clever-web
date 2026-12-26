<?php

namespace App\Filament\WorkflowBuilder\Resources\WorkflowResource\Pages\Concerns;

use App\Models\Workflows\WorkflowRun;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Leek\FilamentWorkflows\Enums\RunStatus;
use Livewire\Attributes\Locked;

trait HasWorkflowDebugInput
{
    public string $debugInputMode = 'json';
    public ?int $debugRunId = null;
    #[Locked] public string $debugInputSource = '';

    public function updatedDebugStartNodeId(): void
    {
        $this->editWorkflowDebugInput();
        $this->debugInput = '{}';
    }

    public function updatedDebugInputMode(): void
    {
        $this->debugInputSource = '';
        $this->resetValidation('debugInput');
    }

    #[\Livewire\Attributes\Renderless]
    public function recentDebugRuns(bool $includeDetails = false, ?string $status = null, ?string $date = null): array
    {
        $record = method_exists($this, 'getRecord') ? $this->getRecord() : null;
        if (!$record?->exists || !auth()->id()) return [];

        $columns = ['id', 'status', 'started_at', 'created_at'];
        if ($includeDetails) $columns[] = 'completed_at';

        Validator::make(['status' => $status, 'date' => $date], [
            'status' => 'nullable|in:failed,completed',
            'date' => 'nullable|date_format:Y-m-d',
        ])->validate();

        $query = WorkflowRun::query()->where('user_id', auth()->id())->where('workflow_id', $record->getKey());
        if ($status) $query->where('status', $status);
        if ($date) {
            $day = Carbon::createFromFormat('!Y-m-d', $date, 'Europe/Moscow');
            $from = $day->copy()->timezone(config('app.timezone'));
            $until = $day->copy()->addDay()->timezone(config('app.timezone'));
            $query->where(fn ($runs) => $runs
                ->where(fn ($run) => $run->where('started_at', '>=', $from)->where('started_at', '<', $until))
                ->orWhere(fn ($run) => $run->whereNull('started_at')->where('created_at', '>=', $from)->where('created_at', '<', $until)));
        }

        return $query
            ->latest('id')->limit(25)->get($columns)->mapWithKeys(function (WorkflowRun $run) use ($includeDetails): array {
                $label = ($run->started_at ?? $run->created_at)?->timezone('Europe/Moscow')->format('d.m.Y H:i:s')
                    .' · '.($run->status?->getLabel() ?? 'Запуск');

                return [$run->id => $includeDetails ? [
                    'label' => $label,
                    'failed' => $run->status === RunStatus::FAILED,
                    'duration' => $this->debugHistoryDuration($run),
                ] : $label];
            })->all();
    }

    private function debugHistoryDuration(WorkflowRun $run): ?string
    {
        $start = $run->started_at;
        $end = $run->completed_at;
        if ($start === null || $end === null || $end->lessThan($start)) return null;

        $seconds = $start->diffInSeconds($end);
        if ($start->micro === 0 || $end->micro === 0) {
            return $seconds < 1 ? 'менее 1 с' : '≈ '.round($seconds).' с';
        }

        return number_format($seconds, 1, ',', '').' с';
    }

    protected function prepareWorkflowDebugInput(): void
    {
        $this->resetValidation('debugInput');
        if ($this->debugInputMode === 'json') return;
        if ($this->debugInputMode !== 'history') {
            throw ValidationException::withMessages(['debugInput' => 'Выберите JSON или прошлый запуск.']);
        }
        $record = method_exists($this, 'getRecord') ? $this->getRecord() : null;
        if (!$record?->exists || !auth()->id() || !$this->debugRunId) throw ValidationException::withMessages(['debugInput' => 'Выберите прошлый запуск этого сценария.']);
        $run = WorkflowRun::query()->where('user_id', auth()->id())->where('workflow_id', $record->getKey())->find($this->debugRunId);
        $data = data_get($run?->context_data, 'trigger_data');
        if (!is_array($data)) throw ValidationException::withMessages(['debugInput' => 'Запуск недоступен или его входные данные не сохранены.']);
        unset($data['_workflow_start_node_id']);
        $this->debugInputSource = 'Данные прошлого запуска #'.$run->id.'. Выполнение пойдёт по текущей схеме.';
        $this->debugInput = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    }

    public function previewDebugInput(): void
    {
        $this->prepareWorkflowDebugInput();
    }
}
