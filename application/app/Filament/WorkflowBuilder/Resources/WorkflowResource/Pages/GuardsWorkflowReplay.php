<?php

namespace App\Filament\WorkflowBuilder\Resources\WorkflowResource\Pages;

trait GuardsWorkflowReplay
{
    // Livewire calls this hook before invoking any action inherited from the editor.
    public function callGuardsWorkflowReplay(string $methodName, ...$context): void
    {
        abort_unless(in_array($methodName, ['recentDebugRuns', 'inspectWorkflowDebugRun'], true), 403);
    }

    public function updating(string $property): void
    {
        abort_unless(in_array($property, ['debugOpen', 'debugSelectedResultIndex'], true), 403);
    }
}
