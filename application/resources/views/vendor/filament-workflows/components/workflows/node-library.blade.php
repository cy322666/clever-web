@props([
    'triggers' => [],
    'actions' => [],
    'shared' => false,
    'maskGroups' => [],
    'systemIdGroups' => [],
    'triggerDefinition' => [],
])

<aside
    x-data="workflowNodeLibrary()"
    @if ($shared) data-workflow-masks="{{ json_encode(\App\Services\Workflows\WorkflowTriggerReferenceCatalog::maskGroups($triggerDefinition), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) }}" @endif
    x-on:workflow-node-library-open.window="openFor($event.detail)"
    x-on:workflow-masks-open.window="open && mode === 'variables' ? closeLibrary() : openFor({ mode: 'variables' })"
    x-on:workflow-node-created.window="open = false; anchor = null"
    x-on:workflow-node-inserted.window="open = false; anchor = null"
    x-on:workflow-node-replaced.window="open = false; anchor = null"
    x-on:keydown.escape.window="if (open) closeLibrary()"
    x-on:pointerdown.window.capture="dismissLibrary($event)"
    x-on:resize.window="viewport = { width: window.innerWidth, height: window.innerHeight }"
    class="workflow-node-library workflow-node-library--floating is-contextual"
>
    <div x-ref="panel" x-cloak x-show="open" x-bind:style="floatingStyle()"
         x-on:resize.window.debounce.100ms="positionReference()"
         x-bind:data-workflow-reference-panel="mode === 'variables' ? '' : null"
         class="workflow-node-library__panel" role="dialog"
         x-bind:aria-busy="workflowNodeIsAdding($wire)"
         x-bind:aria-label="mode === 'variables' ? 'Справочники' : mode === 'trigger' ? 'Выбрать событие' : 'Добавить ноду'">
        <header x-cloak x-show="mode === 'variables'" class="workflow-variable-browser__tools">
            <a href="{{ \App\Services\Workflows\WorkflowDocumentationLinks::BASE_URL.'/data' }}" target="_blank" rel="noopener noreferrer"
               class="workflow-node-library__close" aria-label="Переменные и маски" title="Переменные и маски">
                <x-filament::icon icon="heroicon-o-question-mark-circle" class="h-4 w-4"/>
            </a>
            <button type="button" wire:click="refreshWorkflowReference" wire:loading.attr="disabled" wire:target="refreshWorkflowReference"
                    class="workflow-node-library__close workflow-node-library__refresh" aria-label="Обновить справочники" title="Обновить справочники">
                <x-filament::icon icon="heroicon-o-arrow-path" class="h-4 w-4"/>
            </button>
            <button type="button" x-on:click="closeLibrary()" class="workflow-node-library__close" aria-label="Закрыть каталог" title="Закрыть">
                <x-filament::icon icon="heroicon-m-x-mark" class="h-4 w-4"/>
            </button>
        </header>
        <div x-show="mode !== 'variables'" class="workflow-node-library__search-wrap">
            <label class="workflow-node-library__search">
                <x-filament::icon icon="heroicon-o-magnifying-glass" class="h-4 w-4"/>
                <input x-ref="search" x-model.debounce.100ms="query" type="search" autocomplete="off"
                       x-bind:placeholder="mode === 'trigger' ? 'Найти событие…' : 'Найти действие или сервис…'"
                       aria-label="Поиск нод"/>
                <button x-cloak x-show="query !== ''" type="button"
                        x-on:click="query = ''; $nextTick(() => $refs.search?.focus())" aria-label="Очистить поиск">
                    <x-filament::icon icon="heroicon-m-x-mark" class="h-4 w-4"/>
                </button>
            </label>
        </div>
        <div x-cloak x-show="workflowNodeIsAdding($wire)" class="workflow-node-library__pending" role="status" aria-live="polite"><span class="workflow-run-spinner" aria-hidden="true"></span>Добавляю…</div>
        @if ($shared)
            <div wire:ignore x-ref="sharedLibrary" style="display: contents"></div>
        @else
            @include('filament.workflow-builder.workflow-node-catalog')
        @endif
    </div>
</aside>
