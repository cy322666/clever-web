<?php

namespace App\Http\Controllers;

use App\Filament\WorkflowBuilder\Resources\WorkflowResource;
use App\Filament\WorkflowBuilder\Resources\WorkflowResource\Pages\CreateWorkflow;
use App\Services\Workflows\WorkflowEditorAssets;
use App\Workflows\Actions\WorkflowTriggerConditionVariableCatalog;
use Illuminate\Http\JsonResponse;

final class WorkflowEditorAssetsController
{
    public function __invoke(string $scope): JsonResponse
    {
        $expected = WorkflowEditorAssets::scope();
        abort_unless($expected !== null && WorkflowResource::canViewAny(), 403);
        abort_unless(hash_equals($expected, $scope), 409);

        // Resolve field options in the same Filament context as a blank editor.
        // The reference dictionary lives for this request only.
        $page = new CreateWorkflow();
        $page->bootHasWorkflowDraftReferences();
        $catalog = WorkflowEditorAssets::catalog();

        return response()->json([
            'catalog' => $catalog,
            'inspector' => WorkflowEditorAssets::inspector($page, $catalog),
            'templates' => view('filament.workflow-builder.workflow-draft-templates', ['draftCatalog' => $catalog])->render(),
            'library' => view('filament.workflow-builder.workflow-node-catalog', [
                'actions' => $catalog['actions'],
                'triggers' => $catalog['triggers'],
                'maskGroups' => WorkflowTriggerConditionVariableCatalog::groupedConditionPickerOptions(false),
                'systemIdGroups' => WorkflowTriggerConditionVariableCatalog::systemIdGroups(),
                'triggerDefinition' => [],
            ])->render(),
        ], 200, ['Cache-Control' => 'private, no-store'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
