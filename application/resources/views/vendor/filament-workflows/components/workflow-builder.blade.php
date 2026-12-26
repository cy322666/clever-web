@props([
    'submitLabel' => __('filament-workflows::workflows.actions.save_changes.label'),
    'pageMode' => false,
])

@once
    {{-- Fetch the form widget with the editor, not after a node is opened. --}}
    <link rel="modulepreload" href="{{ \Filament\Support\Facades\FilamentAsset::getAlpineComponentSrc('select', 'filament/forms') }}" />
@endonce

@php
    try {
        $workflowRecord = method_exists($this, 'getRecord') ? $this->getRecord() : null;
    } catch (\Throwable) {
        $workflowRecord = null;
    }

    $isReplay = method_exists($this, 'isWorkflowReplay') && $this->isWorkflowReplay();
    $isRecordedOnly = (bool) ($this->replayRecordedOnly ?? false);
    $isReadOnly = $isReplay || $isRecordedOnly;
    $assetsUrl = $this->workflowEditorAssetsUrl ?? null;
    $sharedLibrary = $assetsUrl && !$this->refreshSharedInspector;
    $recordedNodes = $isReadOnly
        ? array_column(\App\Services\Workflows\WorkflowExecutionGraph::build($this->definition, $this->debugState['results'] ?? [])['nodes'], null, 'id')
        : [];
    $workflowActionItems = collect($this->workflowActions)->values();
    $workflowStarts = \App\Services\Workflows\WorkflowStartNodes::all(array_merge($this->definition, ['trigger' => $this->trigger]));
    $workflowActionsCount = $workflowActionItems->count();
    $workflowTitle = trim((string) ($this->data['name'] ?? $workflowRecord?->name ?? '')) ?: 'Новый процесс';
    $workflowLayoutKey = 'clever.workflow.layout.v2:' . ($workflowRecord?->getKey() ?? ('draft:' . $this->getId()));
    if ($isReplay) $workflowLayoutKey = 'clever.workflow.layout.v2:replay:' . $this->replayRunId;
    $triggerMetadata = $this->trigger
        ? $this->getTriggerMetadata($this->trigger['type'], $this->trigger['config'] ?? [])
        : null;
@endphp

<div
    x-data="workflowWorkbench()"
    x-init="initWorkbench()"
    x-on:resize.window="syncEditorHeight()"
    @class([
        'workflow-workbench',
        'workflow-workbench--page' => $pageMode,
    ])
>
    @unless($isReadOnly)
        @php($draftCatalog = $assetsUrl ? $this->workflowDraftGraph() : $this->workflowDraftCatalog())
        <script type="application/json" data-workflow-draft-catalog data-workflow-assets="{{ $assetsUrl }}">{!! json_encode($draftCatalog, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) !!}</script>
        @unless ($assetsUrl)
            @include('filament.workflow-builder.workflow-draft-templates')
        @endunless
    {{-- Keep the poll directive mounted: Filament may update only the node modal.
         The expression sends no request while there is no active preview. --}}
    <span wire:poll.2s="$wire.nodePreviewTaskId && $wire.pollWorkflowNodePreview()" aria-hidden="true"></span>
    @endunless
    @unless ($isReadOnly)
        <div x-cloak x-show="preparingEditor" role="status" class="workflow-inspector__loading">Загружаем редактор…</div>
        <div x-cloak x-show="editorLoadFailed" role="alert" class="workflow-inspector__error">
            Не удалось загрузить редактор. <button type="button" x-on:click="window.location.reload()">Повторить</button>
        </div>
    @endunless
    <div class="workflow-workbench__shell" x-bind:inert="preparingEditor || editorLoadFailed" x-data="workflowDebugPanel(@if($isReplay) @js($this->getReplayNodeSettings()), true @endif)" x-init="initDebugPanel()"
        x-on:workflow-debug-updated.window="$nextTick(() => updateDebugSelection($event.detail.state))"
        x-on:workflow-debug-select.window="selectDebugNode($event.detail.id)"
        x-on:workflow-debug-settings-dismissed.window="if ($event.detail.componentId === $wire.$id && debugTab === 'settings') setDebugTab('output')"
        x-on:workflow-debug-settings-request.window="if ($event.detail.componentId === $wire.$id) { selectDebugNode($event.detail.nodeId.replace(/^action:/, '')); setDebugTab('settings'); }">
        <div class="workflow-workbench__toolbar">
            <div class="workflow-workbench__toolbar-layout">
                <div class="workflow-workbench__identity">
                    <a href="{{ \App\Filament\WorkflowBuilder\Resources\WorkflowResource::getUrl('index') }}" @if (!$isReadOnly && !($this->workflowAdminAccess ?? false)) x-on:click="returnToWorkflowList($event)" @endif class="workflow-workbench__quick-action" aria-label="Сценарии" title="К списку сценариев"><x-filament::icon icon="heroicon-o-arrow-left" class="h-5 w-5"/></a>
                    @if($isReadOnly)
                        <div class="workflow-debug-history workflow-debug-history--toolbar workflow-debug-ui">
                            @include('filament.workflow-builder.workflow-history-picker')
                        </div>
                        <h1 class="workflow-workbench__identity-title">{{ $workflowTitle }}</h1>
                    @else
                    <div class="workflow-identity-inline" x-data="workflowInlineWorkflowName()" x-id="['workflow-name-error']"
                        x-on:pointerdown.outside.capture="commitRename()"
                        x-on:focusout="if (editing && !$el.contains($event.relatedTarget)) commitRename()"
                        x-on:submit.window.capture="if ($event.target.contains($el)) finishBeforeSave($event)">
                        <h1 class="workflow-workbench__identity-title" x-show="!editing"><button x-ref="title" type="button" title="Переименовать поток" x-text="workflowName" x-on:click="startRename()">{{ $workflowTitle }}</button></h1>
                        <input x-ref="name" x-model="nameDraft" x-show="editing" x-cloak maxlength="255" aria-label="Название потока"
                            x-bind:aria-invalid="!!renameError" x-bind:aria-describedby="renameError ? $id('workflow-name-error') : null"
                            x-on:input="updateRename($event.target.value)"
                            x-on:keydown.enter.stop="if (!$event.isComposing) { $event.preventDefault(); commitRename(); }"
                            x-on:keydown.escape.prevent.stop="cancelRename()" />
                        <small x-show="renameError" x-cloak x-text="renameError" x-bind:id="$id('workflow-name-error')" role="alert"></small>
                        @error('name')<small>{{ $message }}</small>@enderror
                    </div>
                    @endif
                </div>

                <div class="workflow-workbench__quick-actions">
                    @unless($isReadOnly)
                    @if(($this->nodePreviewTaskId ?? null) && empty($this->mountedActions))
                        @include('filament.workflow-builder.workflow-preview-progress', ['progress' => $this->nodePreviewProgress])
                    @endif
                    <button
                        type="submit"
                        aria-label="{{ $submitLabel }}"
                        x-bind:aria-label="workflowIsSaving($wire) ? 'Сохраняю…' : @js($submitLabel)"
                        aria-busy="false"
                        x-bind:aria-busy="workflowIsSaving($wire)"
                        x-bind:disabled="workflowIsSaving($wire)"
                        title="{{ $submitLabel }}"
                        class="workflow-workbench__quick-action workflow-workbench__quick-action--primary workflow-workbench__quick-action--labeled workflow-save-button"
                        x-bind:class="{ 'workflow-save-button--clean': !hasUnsavedChanges }"
                        x-bind:data-unsaved="hasUnsavedChanges ? 'true' : 'false'"
                        wire:loading.attr="disabled"
                        wire:target="save,create"
                    >
                        <span class="workflow-save-button__content">
                            <span class="workflow-save-button__label workflow-save-button__idle">{{ $submitLabel }}</span>
                            <span class="workflow-save-button__label workflow-save-button__progress" role="status" aria-live="polite"><span class="workflow-run-spinner" aria-hidden="true"></span> Сохраняю…</span>
                        </span>
                    </button>

                    <details class="workflow-workbench__more" x-on:click.outside="$el.open = false" x-on:keydown.escape.stop="$el.open = false">
                        <summary class="workflow-workbench__quick-action" aria-label="Действия со сценарием" title="Действия со сценарием">
                            <x-filament::icon icon="heroicon-o-ellipsis-horizontal" class="h-5 w-5"/>
                        </summary>
                        <div class="workflow-workbench__menu" x-on:click="$el.closest('details').open = false">
                            <button type="button" x-on:click="window.dispatchEvent(new CustomEvent('workflow-export'))"><x-filament::icon icon="heroicon-o-arrow-down-tray" class="h-4 w-4"/> Экспорт JSON</button>
                            <button type="button" wire:click="mountAction('importWorkflow')"><x-filament::icon icon="heroicon-o-arrow-up-tray" class="h-4 w-4"/> Импорт JSON</button>
                            @if ($workflowRecord && !$isReplay)
                                <button type="button" wire:click="duplicateCurrentWorkflow" wire:loading.attr="disabled" wire:target="duplicateCurrentWorkflow">
                                    <x-filament::icon icon="heroicon-o-document-duplicate" class="h-4 w-4"/> Дублировать
                                </button>
                                <button type="button" wire:click="mountAction('deleteWorkflow')" class="workflow-workbench__menu-danger">
                                    <x-filament::icon icon="heroicon-o-trash" class="h-4 w-4"/> Удалить сценарий
                                </button>
                            @endif
                        </div>
                    </details>
                    @endunless
                </div>
            </div>
        </div>

        <div class="workflow-workbench__main">
            @unless($isReadOnly)
            {{-- Reserve the left column for the inspector mounted outside the zoomable canvas. --}}
            <div class="workflow-trigger-dock" aria-hidden="true" hidden></div>
            <x-filament-workflows::workflows.node-library
                :shared="$sharedLibrary"
                :triggers="$sharedLibrary ? [] : app(\Leek\FilamentWorkflows\Triggers\TriggerRegistry::class)->getAllWithMetadata()"
                :actions="$sharedLibrary ? [] : $this->getInlineWorkflowActionOptions()"
                :mask-groups="$sharedLibrary ? [] : \App\Workflows\Actions\WorkflowTriggerConditionVariableCatalog::groupedConditionPickerOptions(false)"
                :system-id-groups="$sharedLibrary ? [] : \App\Workflows\Actions\WorkflowTriggerConditionVariableCatalog::systemIdGroups()"
                :trigger-definition="array_merge($this->definition, ['trigger' => $this->trigger, 'actions' => $this->workflowActions])"
            />
            @endunless

            {{-- Keep Alpine directives stable across Livewire morphs. Replacing x-data
                 runs destroy() and disconnects layout observers on the live canvas. --}}
            <section
                wire:key="workflow-canvas-{{ $workflowLayoutKey }}"
                x-data="workflowNodeCanvas(@js($workflowLayoutKey), $wire.definition.canvas_layout ?? null, $wire.definition.canvas_edge_routes ?? null, null, null, @js($isReadOnly))"
                x-init="$nextTick(() => { initializeCanvas(); setExecutionState(debugCanvasState()); if ($wire.debugOpen && selectedDebugId) { selectedNodeIds = [selectedDebugId.startsWith('trigger') ? selectedDebugId : 'action:' + selectedDebugId]; applyNodeSelection(); } }); $watch('selectedDebugId', id => { if ($wire.debugOpen) { selectedNodeIds = id ? [id.startsWith('trigger') ? id : 'action:' + id] : []; applyNodeSelection(); } })"
                x-on:pointermove.window="moveCanvas($event)"
                x-on:pointerup.window="stopCanvasInteraction($event)"
                x-on:pointercancel.window="stopCanvasInteraction($event)"
                x-on:workflow-layout-reset.window="resetNodeLayout()"
                x-on:workflow-debug-updated.window="setExecutionState(debugCanvasState())"
                x-on:workflow-debug-inspection.window="if ($event.detail.componentId === $wire.$id) setExecutionState($event.detail.state)"
                x-on:keydown.escape.window="stopCanvasPan(true); stopAreaDrag(true); cancelConnection(); clearNodeSelection()"
                x-on:blur.window="stopCanvasPan(true)"
                @unless($isReadOnly)
                x-on:keydown.window="undoShortcut($event)"
                x-on:copy.window="copyCanvasSelection($event)"
                x-on:paste.window="pasteCanvasClipboard($event)"
                x-on:submit.window.capture="if ($event.target.contains($el)) saveNodeLayout()"
                x-on:workflow-node-inserted.window="placeInsertedNode($event.detail)"
                x-on:workflow-node-created.window="placeCreatedNode($event.detail)"
                x-on:workflow-node-toggle.window="if ($event.detail.componentId === $wire.$id) { if ($event.detail.nodeId.startsWith('trigger')) toggleCanvasTrigger($event.detail.nodeId); else if ($event.detail.nodeId.startsWith('action:')) toggleCanvasAction($event.detail.nodeId.slice(7)); }"
                x-on:workflow-node-copy.window="if ($event.detail.componentId === $wire.$id) copyCanvasNode($event.detail.nodeId)"
                x-on:workflow-nodes-copied.window="placeCopiedNodes($event.detail)"
                x-on:workflow-canvas-before-update.window="if ($event.detail.componentId === $wire.$id) draftPositions = captureCardPositions()"
                x-on:workflow-canvas-after-update.window="if ($event.detail.componentId === $wire.$id) { applyNodePositions(); restoreCardPositions(draftPositions); draftPositions = null }"
                x-on:workflow-connections-updated.window="scheduleGraphRefresh()"
                x-on:workflow-node-library-closed.window="pendingDropPosition = null; pendingInsertion = null; pendingTriggerPosition = null"
                x-on:workflow-export.window="$wire.exportCurrentWorkflow(positions)"
                @endunless
                class="workflow-node-editor"
                x-bind:data-workflow-debug-open="$wire.debugOpen"
            >
            <div
                x-ref="viewport"
                x-on:pointerdown="startCanvasInteraction($event)"
                x-on:lostpointercapture="stopCanvasPan(true, $event.pointerId)"
                x-on:wheel="onCanvasWheel($event)"
                x-on:click.capture="suppressNodeClick($event)"
                @unless($isReadOnly)
                    x-on:dblclick="openCanvasPalette($event)"
                    x-on:contextmenu="openCanvasPalette($event)"
                @endunless
                x-bind:class="{
                    'is-node-dragging': draggingNodeId !== null,
                    'is-selecting': selectionBox !== null,
                    'has-free-node-layout': true,
                }"
                @class([
                    'workflow-node-editor__viewport',
                    'workflow-node-editor__viewport--replay' => $isReplay,
                ])
            >
                @include('filament.workflow-builder.workflow-canvas-grid', ['gridCrosses' => $isReadOnly])
                <div class="workflow-selection-box" x-show="selectionBox" x-bind:style="selectionStyle()" x-cloak></div>
                <div class="workflow-canvas-note" x-data="{ open: false, note: @js($this->definition['description'] ?? '') }" x-on:pointerdown.stop>
                    <button type="button" x-on:click="open = !open" :aria-expanded="open" aria-label="Описание сценария" title="Описание сценария"><x-filament::icon icon="heroicon-o-document-text" class="h-4 w-4"/></button>
                    <textarea x-show="open" x-cloak x-model="note" @readonly($isReadOnly) @unless($isReadOnly) x-on:change="workflowEditorCall($wire, 'updateWorkflowDescription', note)" @endunless maxlength="10000" aria-label="Описание сценария" placeholder="Описание сценария…"></textarea>
                </div>
                <div class="workflow-canvas-controls" x-on:pointerdown.stop>
                    @unless($isReadOnly)
                    <button type="button" class="workflow-canvas-fit workflow-canvas-add-trigger" x-show="Boolean(editorWire.trigger)" x-cloak
                        x-on:click.stop="pendingDropPosition = null; pendingInsertion = null; workflowEditorCall($wire, 'beginTriggerAdd')"
                        aria-label="Добавить способ запуска" title="Добавить способ запуска">
                        <x-filament::icon icon="heroicon-o-bolt" class="h-4 w-4"/><span class="workflow-canvas-add-trigger__plus" aria-hidden="true">+</span>
                    </button>
                    <button type="button" class="workflow-canvas-fit workflow-canvas-add-node" x-on:click.stop="pendingDropPosition = null; pendingInsertion = null; preparePalette(null, {x: $event.currentTarget.getBoundingClientRect().left - 330, y: $event.currentTarget.getBoundingClientRect().top})" aria-label="Добавить ноду" title="Добавить ноду"><x-filament::icon icon="heroicon-o-plus" class="h-4 w-4"/></button>
                    <button type="button" class="workflow-canvas-fit" x-on:click.stop="addCanvasArea()" x-bind:disabled="canvasAreas().length >= 100" aria-label="Создать область этапа" title="Создать область этапа"><x-filament::icon icon="heroicon-o-rectangle-group" class="h-4 w-4"/></button>
                    @endunless
                    <button type="button" class="workflow-canvas-fit" x-on:click.stop="fitView()" aria-label="Показать весь сценарий" title="Показать весь сценарий"><x-filament::icon icon="heroicon-o-arrows-pointing-in" class="h-4 w-4"/></button>
                </div>
                <div class="workflow-canvas-execution-controls" role="toolbar" aria-label="{{ $isReadOnly ? 'Просмотр запуска' : 'Запуск и отладка' }}" x-on:pointerdown.stop x-on:click.stop>
                    @unless($isReadOnly)
                    <button type="button" class="workflow-canvas-execution-action" data-workflow-reference-toggle x-on:click="window.dispatchEvent(new CustomEvent('workflow-masks-open'))" aria-label="Справочники" title="Справочники и переменные"><x-filament::icon icon="heroicon-o-book-open" class="h-5 w-5"/></button>
                    <button type="button" class="workflow-canvas-run" x-cloak
                        x-on:pointerdown.stop x-on:click.stop="if (playing) playing = false; else if (!$wire.debugOpen) openDebug(); else if ($wire.debugState.status === 'ready') runDebug(); else startDebug(true)"
                        x-bind:disabled="busy && !playing" x-bind:aria-busy="busy"
                        x-bind:title="playing ? 'Остановиться после текущего шага' : ($wire.debugOpen ? 'Запустить отладку' : 'Настроить отладку')" aria-label="Запустить отладку"
                        x-bind:aria-label="playing ? 'Пауза' : 'Запустить отладку'">
                        <x-filament::icon x-show="!playing" icon="heroicon-s-play" class="h-4 w-4"/><x-filament::icon x-show="playing" icon="heroicon-s-pause" class="h-4 w-4"/><span x-text="playing ? 'Пауза' : 'Запустить'">Запустить</span>
                    </button>
                    @endunless
                    @if($workflowRecord && !$isReplay)
                        <button type="button" wire:click="toggleWorkflowActivation" wire:loading.attr="disabled" wire:target="toggleWorkflowActivation" class="workflow-canvas-execution-action workflow-canvas-activation" data-workflow-activation-toggle aria-pressed="{{ $workflowRecord->is_active ? 'true' : 'false' }}" aria-label="{{ $workflowRecord->is_active ? 'Выключить поток' : 'Включить поток' }}" title="{{ $workflowRecord->is_active ? 'Поток включён. Выключить' : 'Поток выключен. Сохранить и включить' }}">
                            <x-filament::icon icon="heroicon-o-power" class="h-5 w-5"/>
                        </button>
                    @endif
                    @if($isReplay)
                        <a href="{{ $this->getReplayBackUrl() }}" class="workflow-canvas-execution-action" aria-label="Вернуться к истории" title="История запусков"><x-filament::icon icon="heroicon-o-clock" class="h-5 w-5"/></a>
                    @else
                        @if($workflowRecord)
                            <a href="{{ \App\Filament\WorkflowBuilder\Resources\WorkflowRunResource::getUrl('index', ['workflow_id' => $workflowRecord->getKey()]) }}" class="workflow-canvas-execution-action" aria-label="История" title="История"><x-filament::icon icon="heroicon-o-clock" class="h-5 w-5"/></a>
                        @endif
                    @endif
                </div>
                @unless($isReadOnly)
                <div class="workflow-connection-hint" x-show="connecting || connectionError" x-cloak x-on:pointerdown.stop>
                    <span x-text="connectionError || 'Выберите другую ноду'"></span><button type="button" x-show="selectedEdge" x-on:click="removeSelectedEdge()">Удалить связь</button><button type="button" x-on:click="cancelConnection()">Закрыть</button>
                </div>
                @endunless
                <div
                    x-ref="stage"
                    wire:ignore.self
                    x-bind:style="stageStyle()"
                    class="workflow-node-editor__stage"
                >
                    @include('filament.workflow-builder.workflow-canvas-areas', ['readOnlyAreas' => $isReadOnly])
                    <svg
                        x-ref="edgeLayer"
                        class="workflow-node-edge-layer"
                        aria-hidden="true"
                        wire:ignore
                    ></svg>

                    <main id="workflow-canvas" class="workflow-builder workflow-node-flow">
                        <div class="workflow-node-starts">
                        @foreach($workflowStarts as $startId => $start)
                        @php($startMetadata = $isRecordedOnly ? ['name' => 'Запуск', 'icon' => 'heroicon-o-play'] : $this->getTriggerMetadata($start['type'], $start['config'] ?? []))
                        <div
                            class="workflow-node-shell workflow-node-shell--trigger"
                            data-workflow-node-id="{{ $startId }}"
                            data-draft-type="{{ $start['type'] ?? '' }}"
                            wire:key="workflow-start-{{ $startId }}"
                        >
                            @if($startMetadata)
                                @if($isReadOnly)<div tabindex="0" x-on:click="inspectReplayNode(@js($startId), $el)" x-on:keydown.enter.prevent="inspectReplayNode(@js($startId), $el)">@endif
                                <x-filament-workflows::workflows.trigger-card
                                    :node-id="$startId"
                                    :node-name="$start['name'] ?? null"
                                    :type="$start['type']"
                                    :config="$start['config'] ?? []"
                                    :disabled="$start['disabled'] ?? false"
                                    :metadata="$startMetadata"
                                    :read-only="$isReadOnly"
                                />
                                @if($isReadOnly)</div>@endif
                            @endif
                        </div>
                        @endforeach
                        @if(!$isReadOnly && $workflowStarts === [])
                        <div class="workflow-node-shell workflow-node-shell--trigger" data-workflow-start-add data-workflow-node-id="trigger">
                            <button
                                type="button"
                                x-on:pointerdown.stop
                                x-on:click="captureTriggerAdd(); workflowEditorCall($wire, 'beginTriggerAdd')"
                                class="workflow-node-empty"
                                data-workflow-empty-start
                                aria-label="Выбрать событие"
                            >
                                <span class="workflow-node-card__icon">
                                    <x-filament::icon icon="heroicon-o-plus" class="h-5 w-5"/>
                                </span>
                                <span class="workflow-node-card__caption">
                                    <strong class="workflow-node-card__title">Выбрать событие</strong>
                                </span>
                            </button>
                        </div>
                        @endif
                        </div>
                        @if($workflowActionItems->isNotEmpty())
                                <x-filament-workflows::workflows.action-list
                                    :actions="$workflowActionItems->all()"
                                    :read-only="$isReadOnly"
                                    :debug-inspection="$isReadOnly"
                                    :execution-nodes="$recordedNodes"
                                />
                        @endif
                    </main>

                    @if($isReadOnly)
                        <div x-ref="edgeControls" hidden>
                            @foreach(\App\Services\Workflows\WorkflowCanvasGraph::edges($workflowActionItems->all(), $this->definition['connections'] ?? null, false, array_keys($workflowStarts)) as $edge)
                                @if(!empty($edge['targetId']))
                                    <span data-workflow-edge-source="{{ $edge['sourceId'] }}" data-workflow-edge-port="{{ $edge['sourcePort'] }}" data-workflow-edge-target="{{ $edge['targetId'] }}" data-workflow-loop-return="{{ !empty($edge['loopReturn']) ? 'true' : 'false' }}" data-workflow-loop-feedback="{{ !empty($edge['loopFeedback']) ? 'true' : 'false' }}"></span>
                                @endif
                            @endforeach
                        </div>
                    @elseif(!$isReplay || $this->trigger || $workflowActionItems->isNotEmpty())
                        <x-filament-workflows::workflows.edge-controls :actions="$workflowActionItems->all()" :connections="$this->definition['connections'] ?? null" :start-ids="array_keys($workflowStarts)"/>
                    @endif
                </div>
            </div>
            </section>
            @unless($isReplay)
                @include('filament.workflow-builder.workflow-debugger')
            @endunless
        </div>
        @if($isReplay)
            @include('filament.workflow-builder.workflow-replay-inspector')
        @endif
    </div>
</div>

