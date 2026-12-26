{{-- Keep the same controls and order for the canvas and the floating editor. --}}
<button type="button" class="workflow-inspector__action" aria-label="Тест"
    @if($toolbarMode === 'inspector')
        x-on:click.stop="toggleTestMenu()" x-ref="testButton" aria-controls="workflow-test-options-{{ $this->getId() }}"
        x-bind:aria-expanded="testMenu" x-bind:disabled="!testAvailable() || runningTest !== null || workflowNodeIsRunning($wire)"
        x-bind:title="currentId?.startsWith('trigger') ? 'Тест доступен для действий' : inspectorNodeDisabled() ? 'Сначала включите ноду' : 'Тест'"
    @elseif($toolbarMode === 'action')
        x-on:click.stop="$dispatch('workflow-inspector-open', { componentId: $wire.$id, nodeId: 'action:' + @js($actionId), name: nodeName, testMenu: true })"
        x-bind:disabled="!!canvasAction(@js($actionId))?.disabled || workflowNodeIsRunning($wire) || $wire.debugOpen"
        x-bind:title="canvasAction(@js($actionId))?.disabled ? 'Сначала включите ноду' : 'Тест'"
    @else
        disabled title="Тест доступен для действий"
    @endif
>
    <x-filament::icon icon="heroicon-o-play" class="h-4 w-4"/>
</button>
<button type="button" class="workflow-inspector__action" title="Скопировать ноду"
    @if($toolbarMode === 'inspector')
        x-on:click.stop="copyInspectorNode()" aria-label="Скопировать ноду"
    @elseif($toolbarMode === 'action')
        x-on:click.stop="copyCanvasNode('action:' + @js($actionId))" aria-label="Скопировать ноду: {{ $actionName }}" x-bind:aria-label="'Скопировать ноду: ' + nodeName"
    @else
        x-on:click.stop="copyCanvasNode(@js($nodeId))" aria-label="Скопировать запуск"
    @endif
>
    <x-filament::icon icon="heroicon-o-document-duplicate" class="h-4 w-4"/>
</button>
<button type="button" class="workflow-inspector__action"
    @if($toolbarMode === 'inspector')
        x-on:click.stop="toggleInspectorNode()" x-bind:aria-pressed="inspectorNodeDisabled()"
        x-bind:title="inspectorNodeDisabled() ? 'Включить ноду' : 'Выключить ноду'"
        x-bind:aria-label="(inspectorNodeDisabled() ? 'Включить ноду: ' : 'Выключить ноду: ') + title"
        x-bind:disabled="deleting || runningTest !== null || workflowNodeIsRunning($wire)"
    @elseif($toolbarMode === 'action')
        x-on:click.stop="toggleCanvasAction(@js($actionId))" x-bind:aria-pressed="!!canvasAction(@js($actionId))?.disabled"
        x-bind:title="canvasAction(@js($actionId))?.disabled ? 'Включить ноду' : 'Выключить ноду'"
        x-bind:aria-label="(canvasAction(@js($actionId))?.disabled ? 'Включить ноду: ' : 'Выключить ноду: ') + nodeName"
    @else
        x-on:click.stop="toggleCanvasTrigger(@js($nodeId))" x-bind:aria-pressed="!!canvasTrigger(@js($nodeId))?.disabled"
        x-bind:title="canvasTrigger(@js($nodeId))?.disabled ? 'Включить ноду' : 'Выключить ноду'"
        x-bind:aria-label="(canvasTrigger(@js($nodeId))?.disabled ? 'Включить ноду: ' : 'Выключить ноду: ') + nodeName"
    @endif
>
    <x-filament::icon icon="heroicon-o-power" class="h-4 w-4"/>
</button>
<button type="button" class="workflow-inspector__action" title="Удалить ноду"
    @if($toolbarMode === 'inspector')
        x-on:click.stop="deleteInspectorNode()" aria-label="Удалить ноду"
        x-bind:disabled="deleting || runningTest !== null || workflowNodeIsRunning($wire)"
    @elseif($toolbarMode === 'action')
        x-on:click.stop="removeCanvasAction(@js($actionId))" aria-label="Удалить ноду: {{ $actionName }}" x-bind:aria-label="'Удалить ноду: ' + nodeName"
    @else
        x-on:click.stop="workflowEditorCall($wire, 'removeTriggerNode', @js($nodeId))" aria-label="Удалить запуск"
    @endif
>
    <x-filament::icon icon="heroicon-o-trash" class="h-4 w-4"/>
</button>
