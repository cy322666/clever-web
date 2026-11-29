<aside class="workflow-inspector workflow-node-settings workflow-replay-inspector" x-ref="replayInspector" wire:ignore
    aria-label="Выполнение ноды" x-bind:aria-label="'Выполнение: ' + debugNodeName(selectedDebugId)"
    data-replay-value-panel="workflow-replay-value-{{ $this->getId() }}"
    x-bind:hidden="!replaySettingsOpen" x-bind:style="replaySettingsPosition" x-bind:data-placement="replaySettingsPlacement"
    x-on:resize.window="queueReplaySettingsPosition()" x-on:scroll.window.capture="queueReplaySettingsPosition()"
    x-on:pointerdown.window.capture="dismissReplaySettings($event)" x-on:keydown.escape.window="escapeReplaySettings()" hidden>
    <div class="workflow-inspector__fields workflow-inspector__pane workflow-node-settings__parameters">
        <template x-if="replayShowsWebhookBody()">
            <section aria-label="Тело события">
                <h3 class="workflow-replay-inspector__body-title">Тело события</h3>
                <template x-if="replayWebhookBody() !== null">
                    @include('filament.workflow-builder.workflow-json-tree', ['expression' => 'replayWebhookBody()', 'copyWhen' => 'false', 'expandedByDefault' => true])
                </template>
                <p class="workflow-replay-inspector__empty" x-show="replayWebhookBody() === null"
                    x-text="replayActiveStart() ? 'Тело события не сохранено.' : 'Этот запуск начался от другого триггера.'"></p>
            </section>
        </template>
        <div class="workflow-debug-records" x-show="debugOccurrences().length > 1" x-cloak>
            <select aria-label="Запись выполнения" x-on:change="selectDebugResult($event.target.value)">
                <template x-for="(record, index) in debugOccurrences()" :key="record.index">
                    <option :value="record.index" :selected="record.index === selectedIndex" x-text="debugOccurrenceLabel(record, index)"></option>
                </template>
            </select>
        </div>
        <section x-show="!replayShowsWebhookBody()" aria-label="Настройки ноды">
            @if($this->replayRecordedOnly)
                <p class="workflow-replay-inspector__empty">Исходные настройки ноды не сохранены.</p>
            @else
                <script type="application/json" data-workflow-replay-schemas>{!! json_encode($this->getReplayInspectorSchemas(), JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR) !!}</script>
                <fieldset aria-label="Сохранённые настройки ноды" data-local-inspector-fields></fieldset>
            @endif
        </section>
    </div>
</aside>
<aside class="workflow-inspector workflow-replay-value" id="workflow-replay-value-{{ $this->getId() }}" x-ref="replayValuePanel" wire:ignore
    role="dialog" aria-label="Подставленное значение" x-bind:hidden="!replayValue" x-bind:style="replayValuePosition" hidden>
    <header class="workflow-inspector__header">
        <div class="workflow-replay-value__heading">
            <strong>Подставленное значение</strong>
            <span x-text="replayValue?.label"></span>
        </div>
        <button type="button" x-on:click="closeReplayValue(true)" aria-label="Закрыть значение">
            <x-filament::icon icon="heroicon-o-x-mark" class="h-4 w-4"/>
        </button>
    </header>
    <template x-for="preview in replayValue ? [replayValue] : []" :key="preview.path">
        <div class="workflow-replay-value__content" tabindex="0" role="region" aria-label="Значение поля">
            <p class="workflow-replay-inspector__empty" x-show="!preview.recorded">Подстановка не записана.</p>
            <template x-if="preview.recorded && preview.value !== null && typeof preview.value === 'object'">
                @include('filament.workflow-builder.workflow-json-tree', ['expression' => 'preview.value', 'copyWhen' => 'false'])
            </template>
            <p class="workflow-replay-value__text" x-show="preview.recorded && (preview.value === null || typeof preview.value !== 'object')"
                x-text="preview.value === '' ? 'Пустая строка' : (preview.value === null || typeof preview.value !== 'object' ? String(preview.value) : '')"></p>
        </div>
    </template>
</aside>
