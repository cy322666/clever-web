<?php

namespace App\Filament\WorkflowBuilder\Resources\WorkflowResource\Pages\Concerns;

trait HasWorkflowDraftReferences
{
    // Keep dictionaries out of Livewire snapshots and request payloads.
    protected array $workflowReferenceCacheRows = [];

    public function bootHasWorkflowDraftReferences(): void
    {
        $draft = new \stdClass;
        $draft->rows =& $this->workflowReferenceCacheRows;
        app()->instance('workflow.editor.reference-draft', $draft);
    }

    public function hydrateHasWorkflowDraftReferences(): void
    {
        $this->workflowReferenceCacheRows = \Illuminate\Support\Facades\Cache::get($this->workflowReferenceCacheKey(), []);
    }

    public function dehydrateHasWorkflowDraftReferences(): void
    {
        \Illuminate\Support\Facades\Cache::put($this->workflowReferenceCacheKey(), $this->workflowReferenceCacheRows, now()->addHour());
    }

    protected function workflowReferenceCacheKey(): string
    {
        return 'workflow-editor-references:'.auth()->id().':'.$this->getId();
    }

    public function callHasWorkflowDraftReferences(string $methodName): void
    {
        if (method_exists($this, 'refreshWorkflowRecordForRuntime') && (
            in_array($methodName, ['runWorkflowCanvasNode', 'runEditingWorkflowNode', 'runWorkflowTest', 'startWorkflowDebug', 'nextWorkflowDebugStep', 'duplicateCurrentWorkflow'], true)
            || ($methodName === 'callMountedAction' && ($this->mountedActions[0]['name'] ?? '') === 'deleteWorkflow')
        )) {
            $this->refreshWorkflowRecordForRuntime();
            // The execution path must not validate API filters against a stale
            // editor dictionary. Preview jobs run in their own fresh process too.
            app()->forgetInstance('workflow.editor.reference-draft');
        }
        if (in_array($methodName, ['refreshWorkflowReference', 'refreshEditingNodeReferences'], true)) {
            $this->workflowReferenceCacheRows = [];
        }
        if (method_exists($this,'workflowInspectorCacheKey') && (
            in_array($methodName,['refreshWorkflowReference','refreshEditingNodeReferences','saveWorkflowCredential','deleteWorkflowCredential'],true)
            || ($methodName==='callMountedAction' && ($this->mountedActions[array_key_last($this->mountedActions)]['name'] ?? '')==='createOption')
        )) {
            \Illuminate\Support\Facades\Cache::forget($this->workflowInspectorCacheKey());
            $this->localInspectorBootstrap=null;
            \App\Services\Workflows\WorkflowEditorAssets::invalidate();
            $this->refreshSharedInspector = true;
        }
    }

    public function workflowEditorFolderOptions(): array
    {
        $key = 'folders:'.auth()->id();
        return $this->workflowReferenceCacheRows[$key] ??= \App\Services\Workflows\WorkflowFolders::options();
    }
}
