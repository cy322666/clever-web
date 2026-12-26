<div class="workflow-trigger-reference" x-show="local?.triggerReference()" x-data="{collapsed:{}, activeId:null, activeType:null}"
    x-id="['trigger-body']"
    x-on:keydown.escape="if (triggerFullHeight && !$event.defaultPrevented) { $event.preventDefault(); $refs.triggerResize.focus({preventScroll:true}); toggleTriggerHeight() }"
    x-effect="if (activeId !== local?.id || activeType !== local?.type) { activeId=local?.id; activeType=local?.type; collapsed={}; triggerFullHeight=false; }">
    <div class="workflow-trigger-reference__label" x-show="!triggerFullHeight || embedded || !placement">Событие
        <button type="button" class="workflow-trigger-reference__event"
            x-on:click="workflowEditorCall($wire, 'beginTriggerReplace', local.id)" aria-label="Сменить тип события">
            <span x-text="local?.triggerReference()?.label || local?.node()?.name || 'Данные запуска'"></span>
            <x-filament::icon icon="heroicon-o-chevron-down" class="h-4 w-4"/>
        </button>
    </div>
    <div class="workflow-trigger-reference__label workflow-trigger-reference__heading">
        Структура тела события
        <button type="button" class="workflow-trigger-reference__resize" x-ref="triggerResize"
            x-on:click="$el.focus({preventScroll:true}); toggleTriggerHeight()"
            :aria-expanded="triggerFullHeight" :aria-controls="$id('trigger-body')"
            :title="triggerFullHeight ? 'Вернуть обычную высоту' : 'Развернуть на всю высоту'">
            <span x-text="triggerFullHeight ? 'Свернуть' : 'Развернуть'"></span>
            <x-filament::icon x-show="!triggerFullHeight" icon="heroicon-o-arrows-pointing-out" class="h-4 w-4"/>
            <x-filament::icon x-show="triggerFullHeight" icon="heroicon-o-arrows-pointing-in" class="h-4 w-4"/>
        </button>
    </div>
    <ul class="workflow-trigger-reference__body" :id="$id('trigger-body')" aria-label="Структура тела события">
        <template x-for="row in (local?.triggerReferenceRows(collapsed) || [])" :key="row.key">
            <li :style="{paddingInlineStart: (row.depth * 15) + 'px'}">
                <template x-if="row.branch">
                    <button type="button" :aria-expanded="row.expanded" x-on:click="collapsed={...collapsed,[row.key]:row.expanded}">
                        <span aria-hidden="true" x-text="row.expanded ? '⌄' : '›'"></span><code x-text="row.label"></code>
                    </button>
                </template>
                <template x-if="!row.branch"><code class="workflow-trigger-reference__leaf" x-text="row.label"></code></template>
                <span class="workflow-trigger-reference__annotation" x-show="row.annotation" x-text="row.annotation"></span>
            </li>
        </template>
    </ul>
</div>
