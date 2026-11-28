<details x-ref="debugHistory" x-on:toggle="if ($el.open) loadDebugHistory()" x-on:click.outside="$el.open = false" x-on:keydown.escape.stop="$el.open = false">
    <summary><x-filament::icon icon="heroicon-o-clock" class="h-5 w-5"/><span x-text="debugHistoryLabel()">История</span><x-filament::icon icon="heroicon-o-chevron-down" class="h-4 w-4"/></summary>
    <div class="workflow-debug-history__menu">
        <div class="workflow-debug-history__search"><input type="search" x-model="historyQuery" placeholder="Найти запуск…" aria-label="Найти запуск"/><button type="button" x-on:click="loadDebugHistory(true)" :disabled="historyLoading || busy" aria-label="Обновить историю" title="Обновить историю"><x-filament::icon icon="heroicon-o-arrow-path" class="h-4 w-4"/></button></div>
        <p x-show="historyLoading" role="status">Загружаем историю…</p>
        <p x-show="historyError" x-text="historyError" role="alert"></p>
        <p x-show="!historyLoading && !historyError && !filteredDebugHistory().length">Запуски не найдены.</p>
        <template x-for="run in filteredDebugHistory()" :key="run.id">
            <button type="button" class="workflow-debug-history__run" x-on:click="inspectDebugRun(run.id)" :disabled="busy || playing" :aria-current="Number($wire.debugState.run_id) === Number(run.id) ? 'true' : null"><strong x-text="'#' + run.id"></strong><span x-text="run.label"></span><x-filament::icon x-show="Number($wire.debugState.run_id) === Number(run.id)" icon="heroicon-o-check" class="h-4 w-4"/></button>
        </template>
    </div>
</details>
