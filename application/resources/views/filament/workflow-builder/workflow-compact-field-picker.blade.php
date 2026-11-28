<div x-data="workflowCompactFieldPicker()" x-id="['picker-source']" x-on:workflow-compact-picker-open.window="if ($el.closest('.workflow-inspector')?.contains($event.detail.anchor)) openCompactPicker($event.detail)"
    x-on:workflow-compact-picker-position.window="if (pickerOpen && $el.closest('.workflow-inspector') === $event.target) positionCompactPicker()"
    x-on:workflow-compact-picker-dismiss.window="if (pickerOpen && $el.closest('.workflow-inspector') === $event.target) closeCompactPicker()"
    x-on:workflow-inspector-state.window="if (pickerOpen) closeCompactPicker()">
    <template x-teleport="body">
        <section x-ref="compactPicker" class="workflow-compact-picker" role="dialog" tabindex="-1" :aria-label="'Данные для поля '+(pickerTarget.label || 'значение')"
            x-show="pickerOpen" x-cloak :style="pickerPosition" x-on:keydown="compactPickerKey($event)">
            <div x-show="pickerSource" class="workflow-compact-picker__head">
                <button type="button" class="workflow-compact-picker__source-toggle" x-ref="pickerSourceToggle"
                    :aria-expanded="pickerBrowsingSources" :aria-controls="$id('picker-source')"
                    :disabled="pickerGroups.length < 2" x-on:click="togglePickerSources()">
                    <x-filament::icon icon="heroicon-o-rectangle-group" class="workflow-compact-picker__source-icon h-4 w-4"/>
                    <span class="workflow-compact-picker__source-prefix">Из ноды</span>
                    <span class="workflow-compact-picker__source-name" x-text="pickerSource?.name" :title="pickerSource?.name"></span>
                    <x-filament::icon icon="heroicon-m-chevron-down" class="workflow-compact-picker__chevron h-4 w-4"/>
                </button>
            </div>
            <ul x-show="pickerBrowsingSources" :id="$id('picker-source')" class="workflow-compact-picker__scroll" aria-label="Предыдущие ноды">
                <template x-for="source in pickerGroups" :key="source.id">
                    <li>
                        <button type="button" class="workflow-compact-picker__source-option" data-workflow-picker-source
                            :aria-current="source.id === pickerSourceId ? 'true' : null" x-on:click="selectPickerSource(source.id)">
                            <span x-text="source.name"></span>
                            <x-filament::icon icon="heroicon-m-check" class="workflow-compact-picker__source-check h-4 w-4"/>
                        </button>
                    </li>
                </template>
            </ul>
            <ul x-show="pickerSource && !pickerBrowsingSources" class="workflow-compact-picker__scroll workflow-compact-picker__fields" aria-label="Поля выбранной ноды">
                <template x-for="(item, index) in pickerFields" :key="item.expression">
                    <li class="workflow-compact-picker__field" :class="{ 'is-current': index === pickerIndex }">
                        <button type="button" class="workflow-compact-picker__field-select" :data-workflow-picker-row="index"
                            :aria-pressed="index === pickerIndex" x-on:click="selectPickerField(index)">
                            <span x-text="item.label"></span>
                            <small x-show="index === pickerIndex && pickerFieldDescription(item)" x-text="pickerFieldDescription(item)"></small>
                        </button>
                        <button type="button" class="workflow-compact-picker__insert" x-show="index === pickerIndex"
                            :aria-label="'Вставить: '+item.label" x-on:click="chooseCompactField(item)">Вставить</button>
                    </li>
                </template>
            </ul>
            <div class="workflow-compact-picker__empty" x-show="!pickerSource" role="status">
                <strong x-text="pickerTarget.choices ? 'Нет подходящих полей' : 'Пока нет доступных полей'"></strong>
                <span x-text="pickerTarget.choices ? 'Выберите тип в самом поле или протестируйте предыдущий шаг.' : pickerEmptyHint"></span>
            </div>
            <footer class="workflow-compact-picker__footer" x-show="!pickerBrowsingSources && (pickerHasMore || pickerEditExpression)">
                <button type="button" x-show="pickerHasMore" x-on:click="showAllPickerFields()">Все поля</button>
                <button type="button" class="workflow-compact-picker__edit" x-show="Boolean(pickerEditExpression)" x-on:click="editCompactExpression()">Своя формула</button>
            </footer>
        </section>
    </template>
</div>
