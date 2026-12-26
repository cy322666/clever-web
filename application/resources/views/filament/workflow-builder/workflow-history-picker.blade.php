<details x-ref="debugHistory" x-on:toggle="if ($el.open) loadDebugHistory(false, true)" x-on:click.outside="$el.open = false" x-on:keydown.escape.stop="$el.open = false">
    <summary><x-filament::icon icon="heroicon-o-clock" class="h-5 w-5"/><span x-text="debugHistoryLabel()">История</span><x-filament::icon icon="heroicon-o-chevron-down" class="h-4 w-4"/></summary>
    <div class="workflow-debug-history__menu">
        <div class="workflow-debug-history__actions">
            <label>Статус
                <select :value="historyStatus" x-on:change="historyStatus = $event.target.value; loadDebugHistory(true, true)" :disabled="historyLoading || busy">
                    <option value="">Все</option>
                    <option value="failed">С ошибкой</option>
                    <option value="completed">Успешные</option>
                </select>
            </label>
            <label>Дата (МСК)
                <input type="date" :value="historyDate" x-on:change="historyDate = $event.target.value; loadDebugHistory(true, true)" :disabled="historyLoading || busy"/>
            </label>
            <button type="button" x-on:click="loadDebugHistory(true, true)" :disabled="historyLoading || busy" aria-label="Обновить историю" title="Обновить историю"><x-filament::icon icon="heroicon-o-arrow-path" class="h-4 w-4"/></button>
            <button type="button" class="workflow-debug-history__reset" x-show="historyStatus || historyDate" x-cloak
                x-on:click="historyStatus = ''; historyDate = ''; loadDebugHistory(true, true)" :disabled="historyLoading || busy">Сбросить фильтры</button>
        </div>
        <p x-show="historyLoading" role="status">Загружаем историю…</p>
        <p x-show="historyError" x-text="historyError" role="alert"></p>
        <p x-show="!historyLoading && !historyError && !historyMenuRuns().length">Запуски не найдены.</p>
        <template x-for="run in historyMenuRuns()" :key="run.id">
            <button type="button" class="workflow-debug-history__run" :class="{'is-failed': run.failed}" x-on:click="inspectDebugRun(run.id)" :disabled="busy || playing || historyLoading" :aria-current="Number($wire.debugState.run_id) === run.id ? 'true' : null">
                <strong x-text="'#' + run.id"></strong>
                <span x-text="run.duration ? run.label + ' · ' + run.duration : run.label"></span>
                <x-filament::icon x-show="Number($wire.debugState.run_id) === run.id" icon="heroicon-o-check" class="h-4 w-4"/>
            </button>
        </template>
    </div>
</details>
