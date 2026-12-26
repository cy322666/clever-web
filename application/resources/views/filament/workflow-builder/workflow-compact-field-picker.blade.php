<div x-data="workflowCompactFieldPicker()" x-id="['picker-source']" x-on:workflow-compact-picker-open.window="if ($el.closest('.workflow-inspector')?.contains($event.detail.anchor)) openCompactPicker($event.detail)"
    x-on:workflow-compact-picker-position.window="if (pickerOpen && $el.closest('.workflow-inspector') === $event.target) positionCompactPicker()"
    x-on:workflow-compact-picker-dismiss.window="if (pickerOpen && $el.closest('.workflow-inspector') === $event.target) closeCompactPicker()"
    x-on:workflow-inspector-state.window="if (pickerOpen) closeCompactPicker()">
    <template x-teleport="body">
        <section x-ref="compactPicker" class="workflow-compact-picker" role="dialog" tabindex="-1" :aria-label="'Данные для поля '+(pickerTarget.label || 'значение')"
            x-show="pickerOpen" x-cloak :style="pickerPosition" x-on:keydown="compactPickerKey($event)">
            <ul class="workflow-compact-picker__scroll" x-show="pickerGroups.length" aria-label="Предыдущие ноды">
                <template x-for="source in pickerGroups" :key="source.id">
                    <li class="workflow-compact-picker__source">
                        <button type="button" class="workflow-compact-picker__source-toggle" data-workflow-picker-source
                            :aria-expanded="source.id === pickerSourceId" :aria-controls="$id('picker-source', source.id)" x-on:click="togglePickerSource(source.id)">
                            <x-filament::icon icon="heroicon-m-chevron-right" class="workflow-compact-picker__chevron h-4 w-4"/>
                            <template x-if="source.id === '$vars'">
                                <x-filament::icon icon="heroicon-o-variable" class="workflow-compact-picker__source-icon"/>
                            </template>
                            <template x-if="source.id !== '$vars'">
                                <span class="workflow-compact-picker__source-icon" :data-workflow-picker-node-icon="source.id" aria-hidden="true"></span>
                            </template>
                            <span class="workflow-compact-picker__source-name" x-text="source.name" :title="source.name"></span>
                        </button>
                        <template x-if="source.id === pickerSourceId">
                            <ul :id="$id('picker-source', source.id)" class="workflow-compact-picker__fields" :aria-label="source.name">
                                <template x-for="row in pickerRows" :key="row.id">
                                    <li>
                                        <button type="button" class="workflow-compact-picker__field-select" data-workflow-picker-row
                                            :style="{ '--picker-depth': Math.min(row.depth, 5) }"
                                            :aria-expanded="row.children ? row.expanded : null"
                                            :aria-pressed="row.field ? row.id === pickerSelectedId : null" x-on:click="togglePickerRow(row)">
                                            <x-filament::icon icon="heroicon-m-chevron-right" x-show="row.children" class="workflow-compact-picker__chevron h-4 w-4"/>
                                            <span class="workflow-compact-picker__field-name" x-text="row.label" :title="row.label"></span>
                                            <span class="workflow-compact-picker__sample" x-show="row.field && (row.field.preview !== '' || row.field.detail)"
                                                x-text="row.field?.preview || row.field?.detail" :title="[row.field?.detail, row.field?.preview].filter(Boolean).join(' · ')"></span>
                                        </button>
                                    </li>
                                </template>
                                <li class="workflow-compact-picker__empty" x-show="!source.fields.length"
                                    x-text="source.available ? 'Нет подходящих полей' : 'Нет данных. Протестируйте ноду.'"></li>
                            </ul>
                        </template>
                    </li>
                </template>
            </ul>
            <p class="workflow-compact-picker__empty" x-show="!pickerGroups.length" role="status">Нет предыдущих нод</p>
            <footer class="workflow-compact-picker__footer">
                <button type="button" x-show="Boolean(pickerEditExpression)" x-on:click="editCompactExpression()">Своя формула</button>
                <button type="button" class="workflow-compact-picker__insert" :disabled="!pickerSelectedField"
                    :aria-label="pickerSelectedField ? 'Вставить: '+pickerSelectedField.label : 'Вставить'"
                    x-on:click="chooseCompactField(pickerSelectedField)">Вставить</button>
            </footer>
        </section>
    </template>
</div>
