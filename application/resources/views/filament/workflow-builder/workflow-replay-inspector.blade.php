<aside class="workflow-inspector workflow-node-settings workflow-replay-inspector" x-ref="replayInspector" wire:ignore
    aria-label="Выполнение ноды" x-bind:aria-label="'Выполнение: ' + debugNodeName(selectedDebugId)"
    x-bind:hidden="!replaySettingsOpen" x-bind:style="replaySettingsPosition" x-bind:data-placement="replaySettingsPlacement"
    x-on:resize.window="queueReplaySettingsPosition()" x-on:scroll.window.capture="queueReplaySettingsPosition()"
    x-on:pointerdown.window.capture="dismissReplaySettings($event)" x-on:keydown.escape.window="closeReplaySettings()" hidden>
    <div class="workflow-inspector__fields workflow-inspector__pane workflow-node-settings__parameters">
        <template x-if="replayShowsWebhookBody()">
            <section aria-label="Тело события">
                <h3 class="workflow-replay-inspector__body-title">Тело события</h3>
                <template x-if="replayWebhookBody() !== null">
                    @include('filament.workflow-builder.workflow-json-tree', ['expression' => 'replayWebhookBody()', 'copyWhen' => 'false'])
                </template>
                <p class="workflow-replay-inspector__empty" x-show="replayWebhookBody() === null"
                    x-text="replayActiveStart() ? 'Тело события не сохранено.' : 'Этот запуск начался от другого триггера.'"></p>
            </section>
        </template>
        <nav class="workflow-replay-inspector__tabs" x-show="!replayShowsWebhookBody()" aria-label="Данные ноды">
            <button type="button" :aria-pressed="replayTab === 'settings'" x-on:click="setReplayTab('settings')">Настройки</button>
            <button type="button" :aria-pressed="replayTab === 'result'" x-on:click="setReplayTab('result')">Результат</button>
        </nav>
        <div class="workflow-debug-records" x-show="debugOccurrences().length > 1" x-cloak>
            <select aria-label="Запись выполнения" x-on:change="selectDebugResult($event.target.value)">
                <template x-for="(record, index) in debugOccurrences()" :key="record.index">
                    <option :value="record.index" :selected="record.index === selectedIndex" x-text="debugOccurrenceLabel(record, index)"></option>
                </template>
            </select>
        </div>
        <section x-show="!replayShowsWebhookBody() && replayTab === 'settings'" aria-label="Настройки ноды">
            @if($this->replayRecordedOnly)
                <p class="workflow-replay-inspector__empty">Исходные настройки ноды не сохранены.</p>
            @else
                <script type="application/json" data-workflow-replay-schemas>{!! json_encode($this->getReplayInspectorSchemas(), JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR) !!}</script>
                <fieldset disabled aria-label="Сохранённые настройки ноды" data-local-inspector-fields></fieldset>
            @endif
        </section>
        <section x-show="!replayShowsWebhookBody() && replayTab === 'result'" x-cloak aria-label="Результат ноды">
            <template x-if="debugCurrent().replay_summary">
                <div class="workflow-replay-inspector__summary" :data-tone="debugCurrent().replay_summary.tone">
                    <strong x-text="debugCurrent().replay_summary.title"></strong>
                    <p x-show="debugCurrent().replay_summary.note" x-text="debugCurrent().replay_summary.note"></p>
                    <dl x-show="debugCurrent().replay_summary.chat || debugCurrent().replay_summary.time">
                        <div x-show="debugCurrent().replay_summary.chat"><dt>Чат</dt><dd x-text="debugCurrent().replay_summary.chat"></dd></div>
                        <div x-show="debugCurrent().replay_summary.time"><dt>Время</dt><dd x-text="debugCurrent().replay_summary.time"></dd></div>
                    </dl>
                    <p class="workflow-replay-inspector__message" x-show="debugCurrent().replay_summary.text" x-text="debugCurrent().replay_summary.text"></p>
                </div>
            </template>
            <template x-if="!debugCurrent().replay_summary">
                <div>
                    <p class="workflow-debug-error workflow-debug-error--inline" x-show="debugCurrent().error" x-text="debugCurrent().error"></p>
                    <p class="workflow-replay-inspector__empty" x-show="selectedIndex < 0 && !debugSelectedTrigger()">Нода не выполнялась.</p>
                    <div x-show="selectedIndex >= 0 || debugSelectedTrigger()">
                        @include('filament.workflow-builder.workflow-json-tree', ['expression' => 'debugOutputValue()', 'copyWhen' => 'false'])
                    </div>
                </div>
            </template>
        </section>
    </div>
</aside>
