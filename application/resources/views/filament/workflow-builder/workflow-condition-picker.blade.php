<template data-local-inspector-template="condition-button">
    <x-filament::input.wrapper x-show.important="choosingCondition">
        <button type="button" class="fi-input workflow-condition-choice" x-ref="choiceToggle"
                :aria-expanded="choice.open" :aria-label="choice.summary" :title="choice.summary"
                x-on:click="choice.open ? choice.close() : choice.open = true">
            <span x-text="choice.summary" :class="{'is-placeholder':!choice.chips.length}"></span>
            <x-filament::icon icon="heroicon-o-chevron-down" class="h-4 w-4"/>
        </button>
    </x-filament::input.wrapper>
</template>
<template data-local-inspector-template="condition-menu">
    <div class="workflow-condition-menu" x-show="choice.kind || choice.needsField || choice.missingDirectory"
         x-on:click.outside="if (!$refs.choiceToggle.contains($event.target)) choice.close()">
        <button type="button" class="workflow-condition-menu__action" x-show="choice.needsField"
                x-on:click.stop="$el.closest('.fi-fo-repeater-item').querySelector('[data-workflow-compact-field-toggle]')?.click()">
            Выбрать поле для списка
        </button>
        <small x-show="choice.missingDirectory">Справочник amoCRM пуст. Введите ID вручную</small>
        <button type="button" class="workflow-condition-menu__action" x-show="choice.kind && !choosingCondition && !pickedExpression"
                x-on:click="mode = 'value'; choice.manual = false; choice.open = true">
            <x-filament::icon icon="heroicon-o-list-bullet" class="h-4 w-4"/>
            <span x-text="choice.actionLabel"></span>
            <span x-show="choice.offerList" x-text="'→ «' + choice.listLabel + '»'"></span>
        </button>
        <template x-if="choosingCondition && choice.open">
            <div class="workflow-condition-menu__panel" x-on:keydown.escape.stop.prevent="choice.close(); $refs.choiceToggle.focus()"
                 x-effect="choice.chips.length; choice.rows.length; $nextTick(() => choice.reveal($el))">
                <template x-if="choice.kind === 'stage'">
                    <x-filament::input.wrapper>
                        <select class="fi-input workflow-value-field__select" aria-label="Воронка"
                                x-on:change="choice.setPipeline($event.target.value)">
                            <option value="" disabled :selected="!choice.pipeline">Выберите воронку</option>
                            <template x-for="pipeline in choice.pipelines" :key="pipeline.id">
                                <option :value="pipeline.id" x-text="pipeline.name" :selected="String(pipeline.id) === choice.pipeline"></option>
                            </template>
                        </select>
                    </x-filament::input.wrapper>
                </template>
                <div class="workflow-condition-menu__line" x-show="choice.kind === 'owner' && choice.sampleName">
                    <span x-text="choice.sampleName"></span>
                    <button type="button" x-show="choice.sampleGroup && !choice.groups.includes(choice.sampleGroup)"
                            x-on:click="choice.toggle({id:choice.sampleGroup, department:true})">+ Весь отдел</button>
                </div>
                <div class="workflow-value-field__selected" x-show="choice.chips.length">
                    <template x-for="item in choice.chips" :key="(item.department ? 'g' : 'i') + item.id">
                        <span class="workflow-value-field__selected-value">
                            <span x-text="item.name"></span>
                            <button type="button" x-on:click="choice.toggle(item)" :aria-label="'Убрать ' + item.name">
                                <x-filament::icon icon="heroicon-o-x-mark" class="h-3 w-3"/>
                            </button>
                        </span>
                    </template>
                </div>
                <x-filament::input.wrapper x-show.important="choice.rows.length">
                    <input class="fi-input" type="search" autocomplete="off" x-model="choice.query"
                           x-on:keydown.enter.prevent.stop aria-label="Поиск по справочнику"
                           :placeholder="choice.kind === 'owner' ? 'Имя, отдел или ID' : 'Название или ID'"/>
                </x-filament::input.wrapper>
                <div class="workflow-condition-menu__options" x-show="choice.rows.length">
                    <template x-for="row in choice.filtered" :key="(row.department ? 'g' : 'i') + row.id">
                        <label :class="{'is-group':row.department,'is-staff':row.group}">
                            <input type="checkbox" :checked="choice.checked(row)"
                                   :disabled="choice.groups.includes(row.group)" x-on:change="choice.toggle(row)"/>
                            <span x-text="row.name"></span>
                            <small x-text="row.department ? 'Весь отдел' : row.id"></small>
                        </label>
                    </template>
                    <span x-show="!choice.filtered.length">Ничего не найдено</span>
                </div>
                <div class="workflow-condition-menu__line">
                    <button type="button" x-show="!choice.groups.length" x-on:click="choice.close(); choice.manual = true; $nextTick(() => $refs.value?.focus())">Ввести ID</button>
                    <button type="button" x-on:click="choice.finish()"
                            x-text="choice.offerList && choice.selected.length ? 'Применить «' + choice.listLabel + '»' : 'Готово'"></button>
                </div>
            </div>
        </template>
    </div>
</template>
