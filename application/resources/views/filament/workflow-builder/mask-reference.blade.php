@php
    $reference = ['Воронки' => [], 'Поля' => [], 'Переменные' => []];
    $fieldMetadata = [];
    $fieldsWithMasks = [];
    foreach (($systemIdGroups['Поля'] ?? []) as $field) {
        $id = (string) ($field['id'] ?? '');
        if ($id === '') continue;
        $entity = (string) ($field['entity'] ?? '');
        $fieldMetadata[$entity.'|'.$id] = $field;
        $fieldMetadata['*|'.$id] ??= $field;
    }
    $maskEntities = ['lead' => 'Сделка', 'contact' => 'Контакт', 'company' => 'Компания', 'customer' => 'Покупатель'];
    foreach ($groups as $group => $items) {
        if (str_contains($group, 'Воронк') && ! str_starts_with($group, 'Событие: ')) continue;
        foreach ($items as $expression => $label) {
            $id = null;
            $options = [];
            if (preg_match('/\.cf\((\d+)\)\}\}$/', $expression, $field)) {
                $id = $field[1];
                $suffix = ' · ID '.$field[1];
                if (str_ends_with($label, $suffix)) $label = substr($label, 0, -strlen($suffix));
                preg_match('/^\{\{([a-z_]+)\.cf\(/', $expression, $mask);
                $entity = $maskEntities[$mask[1] ?? ''] ?? '';
                $metadata = $fieldMetadata[$entity.'|'.$id] ?? $fieldMetadata['*|'.$id] ?? null;
                $options = array_values($metadata['options'] ?? []);
            }
            $category = $id === null ? 'Переменные' : 'Поля';
            $reference[$category][$expression] = ['value' => $expression, 'id' => $id, 'label' => $label, 'group' => $group, 'options' => $options];
            if ($id !== null) $fieldsWithMasks[($metadata['entity'] ?? $entity).'|'.$id] = true;
        }
    }
    foreach ($systemIdGroups ?? [] as $group => $items) {
        foreach ($items as $item) {
            $value = (string) ($item['id'] ?? '');
            if ($value === '') continue;
            if (($item['kind'] ?? '') === 'variable') {
                $reference['Переменные'][$value] ??= ['value' => $value, 'id' => null, 'label' => $item['name'] ?? $value, 'group' => $group, 'options' => []];
                continue;
            }
            $entity = (string) ($item['entity'] ?? '');
            if ($group === 'Поля' && isset($fieldsWithMasks[$entity.'|'.$value])) continue;
            $reference[$group][$entity.'|'.$value] = [
                'value' => '', 'id' => $value, 'label' => $item['name'] ?? $value, 'group' => $entity,
                'options' => array_values($item['options'] ?? []),
            ];
        }
    }
    $reference['Модификаторы'] = [
        ['value' => '{{now:date(d.m.Y)}}', 'id' => null, 'label' => 'Сегодня', 'options' => []],
        ['value' => '{{now:timestamp}}', 'id' => null, 'label' => 'Текущее Unix-время', 'options' => []],
        ['value' => '{{now:add(1 day):timestamp}}', 'id' => null, 'label' => 'Через день', 'options' => []],
        ['value' => '{{lead.name:trim}}', 'id' => null, 'label' => 'Убрать пробелы', 'options' => []],
        ['value' => '{{lead.name:default(Без названия)}}', 'id' => null, 'label' => 'Значение по умолчанию', 'options' => []],
        ['value' => '{{contact.phone:digits}}', 'id' => null, 'label' => 'Только цифры', 'options' => []],
        ['value' => '{{lead.tags:join(, )}}', 'id' => null, 'label' => 'Соединить список', 'options' => []],
    ];
    $reference = array_map('array_values', array_filter($reference));
@endphp
<div class="workflow-variable-browser" wire:key="workflow-reference-{{ sha1(serialize($reference)) }}" x-data="workflowVariableBrowser(@js($reference))">
    <label class="workflow-variable-browser__category">
        <span aria-hidden="true" x-text="type"></span>
        <x-filament::icon icon="heroicon-m-chevron-down" class="h-4 w-4"/>
        <select aria-label="Категории справочника" x-bind:value="type" x-on:change="selectType($event.target.value)">
            @foreach(array_keys($reference) as $category)
                <option value="{{ $category }}">{{ $category }}</option>
            @endforeach
        </select>
    </label>
    <section class="workflow-variable-browser__results" aria-label="Записи справочника">
        <label class="workflow-variable-browser__search">
            <x-filament::icon icon="heroicon-o-magnifying-glass" class="h-4 w-4"/>
            <input data-workflow-reference-search x-model="query" type="search" placeholder="Поиск по названию или ID" aria-label="Поиск по названию или ID" autocomplete="off">
        </label>
        <button type="button" x-show="selected" class="workflow-variable-browser__breadcrumb" x-on:click="showOptions(null)"
                x-bind:aria-label="'Назад к списку: ' + type" x-bind:title="selected?.label">
            <x-filament::icon icon="heroicon-m-chevron-left" class="h-4 w-4"/>
            <span x-text="selected?.label"></span>
        </button>
        <ul class="workflow-variable-browser__items" x-ref="items" x-bind:aria-label="selected ? (type === 'Воронки' ? 'Этапы' : 'Значения поля') : type">
            <template x-for="item in items" :key="JSON.stringify([type, selected?.id, item.group, item.id, item.value])">
                <li class="workflow-variable-browser__row">
                    <div class="workflow-variable-browser__entry">
                        <button x-show="item.options.length" type="button" class="workflow-variable-browser__drill" x-on:click="showOptions(item)">
                            <span x-text="item.label"></span><x-filament::icon icon="heroicon-m-chevron-right" class="h-4 w-4"/>
                        </button>
                        <span x-show="!item.options.length" x-text="item.label"></span>
                        <small x-show="item.group" x-text="item.group"></small>
                        <code x-show="item.value && !item.id" x-text="item.value"></code>
                    </div>
                    <div class="workflow-variable-browser__actions">
                        <button x-show="item.id" type="button" title="Копировать ID" x-bind:aria-label="'Копировать ID: ' + item.label"
                            x-bind:data-copied="copied === 'id:' + item.id" x-on:click="copy(item.id, 'id:' + item.id)">
                            <code x-text="item.id"></code>
                            <x-filament::icon x-show="copied !== 'id:' + item.id" icon="heroicon-o-document-duplicate" class="h-4 w-4"/>
                            <x-filament::icon x-show="copied === 'id:' + item.id" icon="heroicon-m-check" class="h-4 w-4"/>
                        </button>
                        <button x-show="item.value" type="button" title="Копировать переменную" x-bind:aria-label="'Копировать переменную: ' + item.label"
                            x-bind:data-copied="copied === item.value" x-on:click="copy(item.value)">
                            <x-filament::icon x-show="copied !== item.value" icon="heroicon-o-code-bracket" class="h-4 w-4"/>
                            <x-filament::icon x-show="copied === item.value" icon="heroicon-m-check" class="h-4 w-4"/>
                        </button>
                    </div>
                </li>
            </template>
            <li x-show="!items.length" class="workflow-variable-browser__empty">Ничего не найдено</li>
        </ul>
        <span role="status" x-bind:class="copyError ? 'workflow-variable-browser__error' : 'sr-only'"
              x-text="copyError ? 'Не удалось скопировать' : copied ? 'Скопировано' : ''"></span>
    </section>
</div>
