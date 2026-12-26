<div class="workflow-trigger-reference" x-show="local?.triggerReference()"
    x-data="{ ...workflowValueClipboard(), collapsed:{}, activeId:null, activeType:null, lastExpression:'' }"
    x-id="['trigger-body']"
    x-on:keydown.escape="if (embedded && triggerFullHeight && !$event.defaultPrevented) { $event.preventDefault(); $refs.triggerResize.focus({preventScroll:true}); toggleTriggerHeight() }"
    x-effect="if (activeId !== local?.id || activeType !== local?.type) {
        activeId=local?.id; activeType=local?.type; collapsed={}; triggerFullHeight=false;
        clearCopyFeedback(); copyError=''; lastExpression='';
    }">
    <div class="workflow-trigger-reference__label">
        <div class="workflow-trigger-reference__heading">
            Событие
            <button type="button" class="workflow-trigger-reference__close" x-show="!embedded"
                x-on:click="hideInspector()" title="Закрыть" aria-label="Закрыть панель события">
                <x-filament::icon icon="heroicon-o-x-mark" class="h-4 w-4"/>
            </button>
        </div>
        <button type="button" class="workflow-trigger-reference__event"
            x-on:click="workflowEditorCall($wire, 'beginTriggerReplace', local.id)" aria-label="Сменить тип события">
            <span x-text="local?.triggerReference()?.label || local?.node()?.name || 'Данные запуска'"></span>
            <x-filament::icon icon="heroicon-o-chevron-down" class="h-4 w-4"/>
        </button>
    </div>
    <div class="workflow-trigger-reference__label workflow-trigger-reference__heading">
        <span x-text="local?.triggerReference()?.body?.leads && local?.type !== 'amocrm-note-lead' ? 'Поля сделки' : 'Структура тела события'"></span>
        <button type="button" class="workflow-trigger-reference__resize" x-ref="triggerResize" x-show="embedded"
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
                    <button type="button" class="workflow-trigger-reference__toggle" :aria-expanded="row.expanded"
                        :aria-label="(row.expanded ? 'Свернуть ' : 'Развернуть ') + row.label"
                        x-on:click="collapsed={...collapsed,[row.key]:row.expanded}">
                        <span class="workflow-trigger-reference__arrow" aria-hidden="true" x-text="row.expanded ? '⌄' : '›'"></span>
                        <code x-show="!row.expression" x-text="row.label"></code>
                        <span class="workflow-trigger-reference__annotation" x-show="!row.expression && row.annotation" x-text="row.annotation"></span>
                    </button>
                </template>
                <template x-if="row.expression">
                    <button type="button" class="workflow-trigger-reference__variable"
                        :title="'Скопировать ' + row.expression"
                        :aria-label="'Скопировать ' + row.label + (row.annotation ? ' · ' + row.annotation : '')"
                        x-on:click="lastExpression=row.expression; copyValue(row.expression, row.key, $event.currentTarget)">
                        <code :class="{'workflow-trigger-reference__leaf': !row.branch}" x-text="row.label"></code>
                        <span class="workflow-trigger-reference__annotation" x-show="row.annotation" x-text="row.annotation"></span>
                    </button>
                </template>
            </li>
        </template>
    </ul>
    <small role="status" x-show="copyError" x-cloak>
        Не удалось скопировать. Скопируйте вручную <code class="select-all break-all" x-text="lastExpression"></code>
    </small>
    @include('filament.workflow-builder.workflow-copy-feedback')
</div>
