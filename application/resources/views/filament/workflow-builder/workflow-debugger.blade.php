<aside class="workflow-debug-side workflow-debug-ui" x-bind:hidden="!$wire.debugOpen" hidden aria-label="Отладка ноды">
    @unless($isReadOnly)
    <header class="workflow-debug-history">
        @include('filament.workflow-builder.workflow-history-picker')
        <div class="workflow-debug-history__navigation">
            <button type="button" x-show="!debugHistoryView()" x-cloak x-on:click="moveDebugNode(-1)" :disabled="!canMoveDebugNode(-1)" aria-label="Предыдущая нода" title="Предыдущая нода"><x-filament::icon icon="heroicon-o-chevron-left" class="h-4 w-4"/></button>
            <button type="button" x-show="!debugHistoryView()" x-cloak x-on:click="moveDebugNode(1)" :disabled="!canMoveDebugNode(1)" aria-label="Следующая нода" title="Следующая нода"><x-filament::icon icon="heroicon-o-chevron-right" class="h-4 w-4"/></button>
            <button type="button" x-on:click="closeDebug()" :disabled="busy || playing" aria-label="Закрыть отладку" title="Закрыть отладку"><x-filament::icon icon="heroicon-o-x-mark" class="h-4 w-4"/></button>
        </div>
    </header>
    @endunless
    <nav class="workflow-debug-tabs" role="tablist" aria-label="Данные ноды" x-show="debugConfigured() || selectedDebugId">
        @foreach(['settings' => 'Настройки', 'input' => 'Вход', 'output' => 'Выход'] as $tab => $label)
            <button type="button" role="tab" id="debug-{{ $tab }}-{{ $this->getId() }}" aria-controls="{{ $tab === 'settings' ? 'workflow-debug-settings-' : 'debug-data-' }}{{ $this->getId() }}"
                @if($tab === 'input') x-show="!debugHistoryView()" x-cloak @endif
                :aria-selected="debugTab === @js($tab)" :tabindex="debugTab === @js($tab) ? 0 : -1" x-on:click="setDebugTab(@js($tab))" x-on:keydown.arrow-right.prevent="nextDebugTab(1)" x-on:keydown.arrow-left.prevent="nextDebugTab(-1)">{{ $label }}</button>
        @endforeach
    </nav>
    <div class="workflow-debug-side__body">
        @unless($isReadOnly)
        <section x-show="!debugConfigured() && !selectedDebugId" class="workflow-debug-start">
            <p>Выберите прошлый запуск в истории или подготовьте новые входные данные.</p>
            <fieldset x-bind:disabled="busy">
                @include('filament.workflow-builder.workflow-debug-input')
                <label class="workflow-debug-check"><input type="checkbox" :checked="$wire.debugReal" x-on:change="$wire.$set('debugReal',$event.target.checked,false)"> Реальные действия</label>
                <label x-show="$wire.debugReal" class="workflow-debug-check"><input type="checkbox" wire:model="debugRealConfirmed"> Подтверждаю изменения и отправку сообщений</label>
                <p class="workflow-debug-hint" x-text="$wire.debugReal ? 'Запуск изменяет данные и отправляет сообщения.' : 'Изменения отключены. Запросы могут читать amoCRM и внешние сервисы.'"></p>
            </fieldset>
        </section>
        @endunless
        <section id="workflow-debug-settings-{{ $this->getId() }}" role="tabpanel" aria-labelledby="debug-settings-{{ $this->getId() }}" :aria-owns="debugTab === 'settings' && debugSettingsAvailable() ? 'workflow-node-inspector-{{ $this->getId() }}' : null" class="workflow-debug-settings" x-show="debugTab === 'settings' && selectedDebugId" aria-label="Настройки выбранной ноды">
            @if($this->replayRecordedOnly ?? false)
            <p>Исходные настройки ноды не сохранены. Записанные данные доступны во вкладке «Выход».</p>
            @elseif($isReplay)
            <p x-show="!Object.keys(debugHistoricalSettings()).length">У этой ноды нет сохранённых параметров.</p>
            <div x-show="Object.keys(debugHistoricalSettings()).length">
                @include('filament.workflow-builder.workflow-json-tree', ['expression' => 'debugHistoricalSettings()', 'framed' => true, 'copyWhen' => 'false'])
            </div>
            @else
            <p x-show="!debugSettingsAvailable()" x-text="debugHistoryView() ? 'Откройте сохранённый запуск из списка истории, чтобы посмотреть настройки.' : 'У этой ноды нет параметров. Выберите «Вход» или «Выход», чтобы посмотреть данные.'"></p>
            @endif
        </section>
        {{-- Livewire updates the state, Alpine owns the JSON rows and record selection. --}}
        <section wire:ignore id="debug-data-{{ $this->getId() }}" role="tabpanel" :aria-labelledby="'debug-' + debugTab + '-{{ $this->getId() }}'" class="workflow-debug-data" x-show="debugTab !== 'settings' && (debugConfigured() || selectedDebugId)">
            @unless($isReadOnly)
            <div class="workflow-debug-records" x-show="!debugHistoryView()" x-cloak>
                <button type="button" aria-label="Предыдущая запись" x-on:click="moveDebugOccurrence(-1)" :disabled="debugOccurrencePosition() <= 0"><x-filament::icon icon="heroicon-o-chevron-left" class="h-4 w-4"/></button>
                <button type="button" aria-label="Следующая запись" x-on:click="moveDebugOccurrence(1)" :disabled="debugOccurrencePosition() >= debugOccurrences().length - 1"><x-filament::icon icon="heroicon-o-chevron-right" class="h-4 w-4"/></button>
            </div>
            @endunless
            <div class="workflow-debug-records" x-show="debugHistoryView() && debugOccurrences().length > 1" x-cloak>
                <select aria-label="Запись выполнения" x-on:change="selectDebugResult($event.target.value)">
                    <template x-for="(record, index) in debugOccurrences()" :key="record.index">
                        <option :value="record.index" :selected="record.index === selectedIndex" x-text="debugOccurrenceLabel(record, index)"></option>
                    </template>
                </select>
            </div>
            <p class="workflow-debug-error workflow-debug-error--inline" x-show="debugCurrent().error" role="alert"><x-filament::icon icon="heroicon-o-exclamation-circle" class="h-5 w-5"/><span x-text="debugCurrent().error"></span></p>
            <div class="workflow-debug-empty" x-show="!selectedDebugId"><strong>Выберите ноду на схеме</strong><p x-text="debugHistoryView() ? 'Здесь появятся выходные данные выбранной записи.' : 'Здесь появятся входные и выходные данные выбранной записи.'"></p></div>
            <div class="workflow-debug-empty" x-show="selectedDebugId && selectedIndex < 0 && !debugSelectedTrigger()"><strong>Нода не выполнялась</strong><p x-show="!debugHistoryView()">Нажмите значок запуска над нодой, чтобы проверить её на текущих данных.</p></div>
            <div class="workflow-debug-json" x-show="selectedIndex >= 0 || debugSelectedTrigger()">
                @include('filament.workflow-builder.workflow-json-tree', ['expression' => "debugTab === 'input' ? debugInputValue() : debugOutputValue()", 'framed' => true, 'copyWhen' => $isReadOnly ? 'false' : '!debugHistoryView()'])
            </div>
        </section>
        <p class="workflow-debug-error" x-show="debugError || historyError" x-text="debugError || historyError" role="alert"></p>
    </div>
</aside>
