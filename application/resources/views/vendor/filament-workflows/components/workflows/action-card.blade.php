@props([
    'action',
    'index' => 0,
    'total' => 1,
    'metadata' => [],
    'readOnly' => false,
    'debugInspection' => false,
    'executionCount' => null,
])

@php
    $actionId = (string) ($action['id'] ?? '');
    $actionType = $action['type'] ?? '';
    $isCondition = in_array($actionType, ['condition', 'control-condition'], true);
    $isLoop = $actionType === 'workflow_loop';
    $isSwitch = $actionType === 'workflow_switch';
    $switchLabels = $isSwitch ? \App\Workflows\Actions\WorkflowSwitchAction::labels($action['config'] ?? []) : [];
    $isTerminal = \App\Services\Workflows\WorkflowGraph::terminal($action);
    $branchPorts = $isLoop ? ['done' => 'Готово', 'each' => 'Каждый элемент'] : ['yes' => 'Да', 'no' => 'Нет'];
    $disabled = (bool) ($action['disabled'] ?? false);
    $actionName = trim((string) ($action['name'] ?? '')) ?: ($isCondition ? 'Условие' : ($metadata['name'] ?? 'Действие'));
    $icon = $metadata['icon'] ?? ($isCondition ? 'heroicon-o-arrows-right-left' : 'heroicon-o-cog-6-tooth');
    $config = $action['config'] ?? [];
    $icon = \App\Services\Workflows\WorkflowAmoIcons::action($actionType, $config, $icon);
    $appearance = \App\Services\Workflows\WorkflowNodeAppearance::action($actionType, $config, $icon);
    $entity = $config['target_entity'] ?? $config['entity'] ?? (str_contains($actionType, 'lead') ? 'lead' : '');
    $entityLabel = ['lead' => 'Сделка', 'contact' => 'Контакт', 'company' => 'Компания', 'customer' => 'Покупатель', 'task' => 'Задача'][$entity] ?? null;
    $subtitle = $isCondition ? 'Если / иначе' : ($entityLabel ? 'amoCRM · ' . $entityLabel : ($metadata['category'] ?? 'Действие'));
    $enabledSubtitle = $subtitle;
    if ($disabled) {
        $subtitle = $isCondition ? 'Выключено → «Да»' : 'Выключено';
    }
@endphp

<div
    data-workflow-node-card
    data-node-family="{{ $appearance['family'] }}"
    data-node-tone="{{ $appearance['tone'] }}"
    data-workflow-node-disabled="{{ $disabled ? 'true' : 'false' }}"
    @if($readOnly && $executionCount !== null)
        @if($debugInspection)
        x-bind:class="{ 'workflow-node-card--selected': selectedDebugId === @js($actionId) }"
        @else
        x-bind:class="{ 'workflow-node-card--selected': selectedNodeId() === 'action:' + @js($actionId) }"
        @endif
    @endif
    @unless($readOnly)
        @if($isSwitch)
            x-bind:style="canvasAction(@js($actionId)) ? {'--switch-count': switchOutputs(canvasAction(@js($actionId))).length} : 'visibility: hidden; pointer-events: none'"
        @else
            x-bind:style="canvasAction(@js($actionId)) ? '' : 'visibility: hidden; pointer-events: none'"
        @endif
        x-bind:data-workflow-node-disabled="canvasAction(@js($actionId))?.disabled ? 'true' : 'false'"
        x-bind:class="{ 'workflow-node-card--disabled': !!canvasAction(@js($actionId))?.disabled }"
        x-bind:data-node-running="workflowNodeIsRunning($wire, @js($actionId))"
        x-bind:data-debug-selected="$wire.debugOpen && selectedDebugId === @js($actionId)"
        x-bind:data-connection-target="connectionTargetId === 'action:' + @js($actionId)"
        x-bind:aria-busy="workflowNodeIsRunning($wire, @js($actionId))"
        x-on:pointerup.capture="if (connecting && !$event.target.closest('.workflow-node-port')) finishConnection('action:' + @js($actionId), $event)"
        x-on:click.capture="if (connecting && !$event.target.closest('.workflow-node-port')) { $event.stopImmediatePropagation(); completeConnection('action:' + @js($actionId)); }"
        x-data="workflowInlineNodeName(@js($actionId), @js($actionName))"
        x-on:click="if ($wire.debugOpen) selectDebugNode(@js($actionId)); else if (!renaming) window.dispatchEvent(new CustomEvent('workflow-inspector-open', {detail: {componentId: $wire.$id, nodeId: 'action:' + @js($actionId), name: nodeName}}))"
        tabindex="0"
        x-on:keydown.enter.self.prevent="$el.click()"
        aria-label="Настроить: {{ $actionName }}" x-bind:aria-label="'Настроить: ' + nodeName"
    @endunless
    @if($readOnly && $isSwitch) style="--switch-count: {{ count($switchLabels) }}" @endif
    {{ $attributes->class([
        'workflow-card workflow-node-card workflow-node-card--compact',
        'workflow-action-card' => ! $isCondition,
        'workflow-condition-node workflow-node-card--condition' => $isCondition,
        'workflow-node-card--loop' => $isLoop,
        'workflow-node-card--switch' => $isSwitch,
        'workflow-node-card--disabled' => $readOnly && $disabled,
    ]) }}
>
    @if($readOnly)
        <span class="workflow-node-port workflow-node-port--input" aria-hidden="true"></span>
        @if($isSwitch)
            @foreach($switchLabels as $port => $label)
                <span class="workflow-node-port workflow-node-port--output" data-switch-port="{{ $port }}"
                      style="--switch-index: {{ $loop->index }}" title="{{ $label }}">
                    <span class="workflow-node-port__label">{{ $label }}</span>
                </span>
            @endforeach
        @elseif($isCondition || $isLoop)
            @foreach($branchPorts as $port => $label)
                <span class="workflow-node-port workflow-node-port--output workflow-node-port--output-{{ $port }}" aria-hidden="true"><span class="workflow-node-port__label">{{ $label }}</span></span>
            @endforeach
        @elseif(!$isTerminal)
            <span class="workflow-node-port workflow-node-port--output" aria-hidden="true"></span>
        @endif
    @else
    <button type="button" class="workflow-node-port workflow-node-port--input" x-on:pointerdown.stop="startIncomingConnection('action:' + @js($actionId), $event)" x-on:pointerup.stop="if (connecting?.replaceTarget !== 'action:' + @js($actionId)) finishConnection('action:' + @js($actionId), $event)" x-on:click.stop="if (connecting?.replaceTarget !== 'action:' + @js($actionId)) completeConnection('action:' + @js($actionId))" aria-label="Вход: {{ $actionName }}" x-bind:aria-label="'Вход: ' + nodeName"></button>
    @if($isSwitch)
        <template x-for="(branch, index) in switchOutputs(canvasAction(@js($actionId)))" :key="branch.id">
            <button type="button" class="workflow-node-port workflow-node-port--output"
                    x-bind:data-switch-port="branch.id" x-bind:style="{'--switch-index': index}"
                    x-on:pointerdown.stop="startConnection(branch.sourceId, branch.id, $event)" x-on:click.stop
                    x-bind:data-connection-source="connecting?.sourceId === branch.sourceId && connecting?.sourcePort === branch.id"
                    x-bind:aria-label="'Выход ' + branch.label + ': ' + nodeName" x-bind:title="branch.label">
                <span class="workflow-node-port__label" x-text="branch.label"></span>
            </button>
        </template>
    @elseif($isCondition || $isLoop)
        @foreach($branchPorts as $port => $label)
            <button type="button" class="workflow-node-port workflow-node-port--output workflow-node-port--output-{{ $port }}" @unless($readOnly) x-on:pointerdown.stop="startConnection('action:' + @js($actionId), @js($port), $event)" x-bind:data-connection-source="connecting?.sourceId === 'action:' + @js($actionId) && connecting?.sourcePort === @js($port)" x-on:click.stop @endunless aria-label="Выход {{ $label }}: {{ $actionName }}" x-bind:aria-label="@js('Выход '.$label.': ') + nodeName"><span class="workflow-node-port__label">{{ $label }}</span></button>
        @endforeach
    @elseif(!$isTerminal)
        <button type="button" class="workflow-node-port workflow-node-port--output" @unless($readOnly) x-on:pointerdown.stop="startConnection('action:' + @js($actionId), 'output', $event)" x-bind:data-connection-source="connecting?.sourceId === 'action:' + @js($actionId) && connecting?.sourcePort === 'output'" x-on:click.stop @endunless aria-label="Выход: {{ $actionName }}" x-bind:aria-label="'Выход: ' + nodeName"></button>
    @endif
    @endif

    @if($isLoop)
        @if($readOnly)
            <span class="workflow-node-port workflow-node-port--input workflow-node-port--loop-return" aria-hidden="true"></span>
        @else
            <button type="button" class="workflow-node-port workflow-node-port--input workflow-node-port--loop-return"
                x-on:pointerdown.stop="startIncomingConnection('action:' + @js($actionId), $event, true)"
                x-on:pointerup.stop="if (connecting?.replaceTarget !== 'action:' + @js($actionId)) finishConnection('action:' + @js($actionId), $event)"
                x-on:click.stop="if (connecting?.replaceTarget !== 'action:' + @js($actionId)) completeConnection('action:' + @js($actionId))"
                aria-label="Возврат цикла: {{ $actionName }}" x-bind:aria-label="'Возврат цикла: ' + nodeName"></button>
        @endif
    @endif

    <span class="workflow-node-card__icon">
        <x-workflow-node-icon :appearance="$appearance"/>
    </span>
    <span class="workflow-node-result" data-workflow-node-result hidden></span>
    @include('filament.workflow-builder.workflow-node-status')
    @if($readOnly && !$debugInspection && $executionCount !== null)
        <span class="workflow-execution-order" title="{{ $isLoop ? 'Итераций цикла' : 'Сущностей' }}">{{ $executionCount }}</span>
    @endif
    <div class="workflow-node-card__body workflow-node-card__caption">
        @if($readOnly)
            <h4 class="workflow-node-card__title" title="{{ $actionName }}">{{ $actionName }}</h4>
        @else
            @include('filament.workflow-builder.workflow-inline-node-name')
        @endif
    </div>

    @unless($readOnly)
        <div class="workflow-node-card__tools" role="toolbar" aria-label="Действия ноды" x-on:click.stop x-on:pointerdown.stop x-on:keydown.stop>
            @include('filament.workflow-builder.workflow-node-tools', ['toolbarMode' => 'action'])
        </div>
    @endunless
</div>
