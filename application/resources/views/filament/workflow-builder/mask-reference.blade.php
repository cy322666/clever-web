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
    $categoryIcons = [
        'Воронки' => 'heroicon-o-funnel', 'Поля' => 'heroicon-o-list-bullet', 'Переменные' => 'heroicon-o-code-bracket',
        'Модификаторы' => 'heroicon-o-adjustments-horizontal', 'Ответственные' => 'heroicon-o-user',
        'Группы пользователей' => 'heroicon-o-user-group',
    ];
@endphp
<div class="workflow-variable-browser" wire:key="workflow-reference-{{ sha1(serialize($reference)) }}" x-data="workflowVariableBrowser(@js($reference))">
    <nav class="workflow-variable-browser__categories" aria-label="Категории справочника">
        <p>Категории</p>
        @foreach(array_keys($reference) as $category)
            <button type="button" x-on:click="selectType(@js($category))" x-bind:aria-pressed="type === @js($category)">
                <x-filament::icon :icon="$categoryIcons[$category] ?? 'heroicon-o-rectangle-stack'" class="h-4 w-4"/>
                <span>{{ $category }}</span>
            </button>
        @endforeach
    </nav>
    <section class="workflow-variable-browser__results" aria-label="Записи справочника">
        <label class="workflow-node-library__search">
            <x-filament::icon icon="heroicon-o-magnifying-glass" class="h-4 w-4"/>
            <input data-workflow-reference-search x-model="query" type="search" placeholder="Поиск по названию или ID" aria-label="Поиск по названию или ID" autocomplete="off">
        </label>
        <div x-show="selected" class="workflow-variable-browser__breadcrumb">
            <button type="button" x-on:click="showOptions(null)" x-bind:aria-label="'Назад: ' + type">
                <x-filament::icon icon="heroicon-m-chevron-left" class="h-4 w-4"/><span x-text="type"></span>
            </button>
            <span aria-hidden="true">/</span>
            <span x-text="selected?.label"></span>
        </div>
        <p class="workflow-variable-browser__section-title" x-text="selected ? (type === 'Воронки' ? 'Этапы' : 'Значения поля') : type"></p>
        <ul class="workflow-variable-browser__items" x-ref="items">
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
                    <code x-show="item.id" class="workflow-variable-browser__id" x-text="'ID ' + item.id"></code>
                    <div class="workflow-variable-browser__actions">
                        <button x-show="item.id" type="button" title="Копировать ID" x-bind:aria-label="'Копировать ID: ' + item.label"
                            x-bind:data-copied="copied === 'id:' + item.id" x-on:click="copy(item.id, 'id:' + item.id)">
                            <x-filament::icon icon="heroicon-o-document-duplicate" class="h-4 w-4"/>
                        </button>
                        <button x-show="item.value" type="button" title="Копировать переменную" x-bind:aria-label="'Копировать переменную: ' + item.label"
                            x-bind:data-copied="copied === item.value" x-on:click="copy(item.value)">
                            <x-filament::icon icon="heroicon-o-clipboard-document" class="h-4 w-4"/>
                        </button>
                    </div>
                </li>
            </template>
            <li x-show="!items.length" class="workflow-variable-browser__empty">Ничего не найдено</li>
        </ul>
        <div class="workflow-variable-browser__footer">
            <x-filament::link :href="\App\Services\Workflows\WorkflowDocumentationLinks::BASE_URL.'/data'" target="_blank" rel="noopener noreferrer" size="sm" icon="heroicon-o-question-mark-circle">Переменные и маски</x-filament::link>
            <span role="status" x-text="copyError ? 'Не удалось скопировать' : copied ? 'Скопировано' : ''"></span>
        </div>
    </section>
</div>
