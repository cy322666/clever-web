<div x-data="workflowCompactFieldPicker()" x-on:workflow-compact-picker-open.window="if ($el.closest('.workflow-inspector')?.contains($event.detail.anchor)) openCompactPicker($event.detail)"
    x-on:workflow-compact-picker-position.window="if (pickerOpen && $el.closest('.workflow-inspector') === $event.target) positionCompactPicker()"
    x-on:workflow-compact-picker-dismiss.window="if (pickerOpen && $el.closest('.workflow-inspector') === $event.target) closeCompactPicker()"
    x-on:workflow-inspector-state.window="if (pickerOpen) closeCompactPicker()">
    <template x-teleport="body">
        <section x-ref="compactPicker" class="workflow-compact-picker" role="dialog" tabindex="-1" :aria-label="'Данные для поля '+(pickerTarget.label || 'значение')"
            x-show="pickerOpen" x-cloak :style="pickerPosition" :class="{'is-above': pickerPosition.top === 'auto'}" x-on:keydown="compactPickerKey($event)">
            <div class="workflow-compact-picker__search">
                <x-filament::icon icon="heroicon-o-magnifying-glass" class="h-4 w-4"/>
                <input x-ref="pickerSearch" type="text" autocomplete="off" spellcheck="false" aria-label="Найти поле во всех нодах"
                    placeholder="Название, ID или ключ поля" :value="pickerQuery" x-on:input="searchPicker($event.target.value)">
                <button type="button" :aria-label="pickerQuery ? 'Очистить поиск' : 'Закрыть'"
                    x-on:click="if (pickerQuery) { searchPicker(''); $refs.pickerSearch.focus() } else closeCompactPicker(true)">
                    <x-filament::icon icon="heroicon-m-x-mark" class="h-4 w-4"/>
                </button>
            </div>
            <div class="workflow-compact-picker__sources" x-show="!pickerSearching && pickerGroups.length" :class="{'is-list': !pickerSource}">
                <template x-for="source in pickerGroups" :key="source.id">
                    <button type="button" class="workflow-compact-picker__source-toggle" data-workflow-picker-source
                        x-show="!pickerSource || source.id === pickerSourceId" :disabled="pickerGroups.length === 1"
                        :aria-expanded="source.id === pickerSourceId" x-on:click="togglePickerSource(source.id)">
                        <template x-if="source.id === '$vars'">
                            <x-filament::icon icon="heroicon-o-variable" class="workflow-compact-picker__source-icon"/>
                        </template>
                        <template x-if="source.id !== '$vars'">
                            <span class="workflow-compact-picker__source-icon" :data-workflow-picker-node-icon="source.id" aria-hidden="true"></span>
                        </template>
                        <span class="workflow-compact-picker__source-name" x-text="source.name" :title="source.name"></span>
                        <span class="workflow-compact-picker__switch" x-show="pickerSource && pickerGroups.length > 1">Сменить</span>
                        <x-filament::icon icon="heroicon-m-chevron-right" x-show="pickerGroups.length > 1" class="workflow-compact-picker__chevron"/>
                    </button>
                </template>
            </div>
            <div class="workflow-compact-picker__tabs" role="group" aria-label="Поля amoCRM" x-show="!pickerSearching && pickerSource?.custom.length">
                <button type="button" :aria-pressed="!pickerCustom" x-on:click="showCustomFields(false)">Стандартные</button>
                <button type="button" :aria-pressed="pickerCustom" x-on:click="showCustomFields(true)">Пользовательские</button>
            </div>
            <ul x-ref="pickerList" class="workflow-compact-picker__scroll" x-show="pickerSearching || pickerSource" aria-label="Поля">
                <template x-for="row in pickerRows.slice(0, pickerLimit)" :key="row.id">
                    <li>
                        <div x-show="row.heading" class="workflow-compact-picker__heading" x-text="row.heading"></div>
                        <button type="button" class="workflow-compact-picker__field-select" data-workflow-picker-row
                            :style="{ '--picker-depth': Math.min(row.depth, 5) }"
                            :aria-expanded="row.children ? row.expanded : null"
                            :aria-pressed="row.field ? row.id === pickerSelectedField?.expression : null"
                            x-on:focus="if (row.field) pickerSelectedField = row.field"
                            x-on:click="togglePickerRow(row)"
                            x-on:dblclick="if (row.field) chooseCompactField(row.field)"
                            x-on:keydown.enter.prevent="row.field ? chooseCompactField(row.field) : togglePickerRow(row)">
                            <x-filament::icon icon="heroicon-m-chevron-right" x-show="row.children" class="workflow-compact-picker__chevron"/>
                            <span class="workflow-compact-picker__field-name" x-text="row.label" :title="row.label"></span>
                            <small x-show="row.field?.customFieldId" x-text="row.field?.customFieldId ? 'ID ' + row.field.customFieldId : ''"></small>
                            <span class="workflow-compact-picker__sample" x-show="row.field && (!row.field.customFieldId || row.field.preview)"
                                x-text="row.field?.preview || row.field?.displayPath" :title="row.field?.preview || row.field?.displayPath"></span>
                        </button>
                    </li>
                </template>
                <li x-show="pickerRows.length > pickerLimit"><button type="button" class="workflow-compact-picker__more" x-on:click="morePickerRows()">Показать ещё</button></li>
                <li class="workflow-compact-picker__empty" x-show="!pickerRows.length" role="status"
                    x-text="pickerSearching ? 'Поля не найдены' : pickerSource?.available ? 'Нет подходящих полей' : 'Нет данных. Протестируйте ноду.'"></li>
            </ul>
            <p class="workflow-compact-picker__empty" x-show="!pickerGroups.length && !pickerSearching" role="status">Нет предыдущих нод</p>
            <div class="workflow-compact-picker__preview" x-show="pickerSearching || pickerSource" aria-live="polite">
                <span x-show="!pickerSelectedField">Выберите поле, чтобы увидеть ссылку</span>
                <code x-show="pickerSelectedField" x-text="pickerSelectedField?.expression"></code>
                <div x-text="[pickerSelectedField?.detail, pickerSelectedField?.preview && 'Значение · ' + pickerSelectedField.preview].filter(Boolean).join(' · ')"></div>
            </div>
            <footer class="workflow-compact-picker__footer">
                <button type="button" x-show="Boolean(pickerEditExpression)" x-on:click="editCompactExpression()">Своя формула</button>
                <button type="button" class="workflow-compact-picker__insert" :disabled="!pickerSelectedField"
                    :aria-label="pickerSelectedField ? 'Вставить: '+pickerSelectedField.label : 'Вставить'"
                    x-on:click="chooseCompactField(pickerSelectedField)">Вставить</button>
            </footer>
        </section>
    </template>
</div>
