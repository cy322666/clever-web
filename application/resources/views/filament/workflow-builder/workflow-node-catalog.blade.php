@php
    $actions = array_map(function (array $action): array {
        $action['icon'] = \App\Services\Workflows\WorkflowAmoIcons::action($action['type'] ?? '', [], $action['icon'] ?? 'heroicon-o-cog-6-tooth');
        return $action;
    }, $actions);
    $triggers = array_values(array_filter($triggers, fn (array $trigger): bool => \App\Services\Workflows\WorkflowNodeCatalog::includesTrigger($trigger['type'] ?? '')));
    $triggerGroups = [
        'system' => [
            'title' => 'Способ запуска',
            'description' => 'Вручную, из воронки, по расписанию или вебхуком',
            'icon' => 'heroicon-o-play-circle',
            'items' => [],
        ],
        'lead' => [
            'title' => 'Сделка',
            'description' => 'Создание, изменение, статус и примечания',
            'icon' => 'heroicon-o-currency-dollar',
            'items' => [],
        ],
        'contact' => [
            'title' => 'Контакт',
            'description' => 'Создание, изменение и примечания',
            'icon' => 'heroicon-o-user',
            'items' => [],
        ],
        'company' => [
            'title' => 'Компания',
            'description' => 'Создание, изменение и примечания',
            'icon' => 'heroicon-o-building-office',
            'items' => [],
        ],
        'customer' => [
            'title' => 'Покупатель',
            'description' => 'События по покупателям',
            'icon' => 'heroicon-o-users',
            'items' => [],
        ],
        'task' => [
            'title' => 'Задача',
            'description' => 'Создание, изменение и ответственный',
            'icon' => 'heroicon-o-check-circle',
            'items' => [],
        ],
        'communication' => [
            'title' => 'Беседы',
            'description' => 'Чаты и шаблоны сообщений',
            'icon' => 'amocrm-imbox',
            'items' => [],
        ],
        'message' => [
            'title' => 'Сообщения',
            'description' => 'Входящие от клиента и исходящие из amoCRM',
            'icon' => 'heroicon-o-chat-bubble-left-right',
            'items' => [],
        ],
        'unsorted' => [
            'title' => 'Неразобранное',
            'description' => 'Добавление, изменение, принятие и отклонение',
            'icon' => 'heroicon-o-inbox-arrow-down',
            'items' => [],
        ],
        'other' => [
            'title' => 'Другое',
            'description' => 'Остальные события amoCRM',
            'icon' => 'heroicon-o-bolt',
            'items' => [],
        ],
    ];
    $systemTriggerTypes = ['manual', 'amo-button', 'amo-bulk', 'digital-pipeline', 'digital-pipeline-customer', 'schedule', 'generic-webhook'];

    foreach ($triggers as $trigger) {
        $type = (string) ($trigger['type'] ?? '');
        $trigger['icon'] = \App\Services\Workflows\WorkflowAmoIcons::trigger($type, $trigger['icon'] ?? 'heroicon-o-bolt');
        $group = match (true) {
            in_array($type, $systemTriggerTypes, true) => 'system',
            str_contains($type, '-lead') => 'lead',
            str_contains($type, '-contact') => 'contact',
            str_contains($type, '-company') => 'company',
            str_contains($type, '-customer') => 'customer',
            str_contains($type, '-task') => 'task',
            str_ends_with($type, '-message') => 'message',
            str_ends_with($type, '-unsorted') => 'unsorted',
            str_contains($type, '-talk'), str_contains($type, 'chat-template-review') => 'communication',
            default => 'other',
        };

        $trigger['display_name'] = \App\Services\Workflows\WorkflowNodeCatalog::triggerLabel($trigger['name'] ?? 'Событие');
        $trigger['search_text'] = mb_strtolower(implode(' ', [
            $trigger['display_name'],
            strip_tags((string) ($trigger['description'] ?? '')),
            $type,
            $triggerGroups[$group]['title'],
            $group === 'system' ? '' : 'amoCRM',
            $type === 'amo-button' ? 'кнопка кнопкой амо amoCRM сделка' : '',
            $type === 'amo-bulk' ? 'массовое действие список сделки контакты компании амо amoCRM' : '',
        ]));
        $triggerGroups[$group]['items'][] = $trigger;
    }

    $triggerGroups = array_filter($triggerGroups, static fn (array $group): bool => $group['items'] !== []);
    foreach ($triggerGroups as $key => &$group) $group['icon'] = \App\Services\Workflows\WorkflowAmoIcons::entity($key, $group['icon']);
    unset($group);

    $mvpActionTypes = \App\Services\Workflows\WorkflowNodeCatalog::actionTypes();
    $unsupportedActionTypes = \App\Workflows\Actions\WorkflowAmoCrmActionCatalog::unsupportedWorkflowTypes();
    $actionEntities = [
        'lead' => ['title' => 'Сделка', 'icon' => 'heroicon-o-currency-dollar', 'types' => ['amocrm_create_lead', 'amocrm_update_lead_fields', 'amocrm_change_lead_status'], 'items' => []],
        'contact' => ['title' => 'Контакт', 'icon' => 'heroicon-o-user', 'types' => ['amocrm_create_contact', 'amocrm_update_contact_fields'], 'items' => []],
        'company' => ['title' => 'Компания', 'icon' => 'heroicon-o-building-office', 'types' => ['amocrm_create_company', 'amocrm_update_company_fields'], 'items' => []],
        'customer' => ['title' => 'Покупатель', 'icon' => 'heroicon-o-users', 'types' => [], 'items' => []],
        'task' => ['title' => 'Задача', 'icon' => 'heroicon-o-check-circle', 'types' => ['amocrm_create_task'], 'items' => []],
        'common' => ['title' => 'Общие', 'icon' => 'heroicon-o-rectangle-stack', 'types' => ['amocrm_add_note', 'amocrm_change_tags', 'amocrm_link_entity'], 'items' => []],
    ];
    $logicActions = [];
    foreach ($actionEntities as $key => &$group) $group['icon'] = \App\Services\Workflows\WorkflowAmoIcons::entity($key, $group['icon']);
    unset($group);

    foreach ($actions as $action) {
        $type = (string) ($action['type'] ?? '');

        if ($type === ''
            || ! in_array($type, $mvpActionTypes, true)
            || in_array($type, $unsupportedActionTypes, true)
            || (($action['available'] ?? true) === false)) {
            continue;
        }

        $action['display_name'] = \App\Services\Workflows\WorkflowNodeCatalog::actionLabel($type, (string) ($action['name'] ?? ''));
        $action['search_text'] = mb_strtolower(implode(' ', [
            $action['name'] ?? '',
            $action['display_name'],
            strip_tags((string) ($action['description'] ?? '')),
            $type,
            'действие узел',
        ]));

        if ($type === 'workflow_switch') $action['search_text'] .= ' свитч переключатель ветвление развилка';
        if (in_array($type, ['control-condition', 'workflow_switch', 'workflow_loop', 'workflow_set_variable', 'workflow_javascript', 'workflow_delay', 'workflow_error', 'http_request'], true)) {
            $logicActions[] = $action;
            continue;
        }

        foreach ($actionEntities as &$entity) {
            if (in_array($type, $entity['types'], true)) {
                $action['search_text'] .= ' '.mb_strtolower('amoCRM '.$entity['title']);
                $entity['items'][] = $action;
                break;
            }
        }
        unset($entity);
    }

    $readOperations = \App\Services\Workflows\WorkflowNodeCatalog::readOperations();
    $readEntityGroups = ['Сделки' => 'lead', 'Контакты' => 'contact', 'Компании' => 'company', 'Покупатели' => 'customer', 'Задачи' => 'task'];
    foreach ($readOperations as $operation => $item) {
        $key = $readEntityGroups[$item['group']];
        $item['operation'] = $operation;
        $item['search_text'] = mb_strtolower('amoCRM '.$actionEntities[$key]['title'].' '.$item['group'].' '.$item['name'].' '.$item['path'].' '.implode(' ', $item['variants'] ?? []));
        $actionEntities[$key]['read_items'][] = $item;
    }
    $actionEntities = array_filter($actionEntities, static fn (array $entity): bool => $entity['items'] !== [] || ($entity['query_items'] ?? []) !== [] || ($entity['read_items'] ?? []) !== []);
    $entityOrder = array_flip(['lead', 'contact', 'company', 'customer', 'task', 'common']);
    uksort($actionEntities, static fn (string $a, string $b): int => $entityOrder[$a] <=> $entityOrder[$b]);
    foreach ($actionEntities as &$entity) {
        $entity['count'] = count($entity['items']) + count($entity['query_items'] ?? []) + count($entity['read_items'] ?? []);
        $entity['search_texts'] = array_column(array_merge($entity['items'], $entity['query_items'] ?? [], $entity['read_items'] ?? []), 'search_text');
    }
    unset($entity);
    $triggerSearchTexts = array_merge(...array_values(array_map(static fn (array $group): array => array_column($group['items'], 'search_text'), $triggerGroups)));
    $amoSearchTexts = array_merge(...array_column($actionEntities, 'search_texts'));
    $actionSearchTexts = array_merge(array_column($logicActions, 'search_text'), $amoSearchTexts, ['telegram телеграм отправить сообщение']);
@endphp

<div x-show="mode !== 'variables'" class="workflow-node-library__catalog">
    <nav class="workflow-node-library__categories" aria-label="Категории нод">
        <div x-show="mode === 'all'" class="workflow-node-library__category-caption">События</div>
        @foreach($triggerGroups as $groupKey => $group)
            <button x-cloak x-show="mode === 'trigger' || mode === 'all'" type="button"
                    x-on:click="selectCategory(@js('trigger:'.$groupKey))"
                    x-bind:aria-current="view === @js('trigger:'.$groupKey) && query === '' ? 'true' : null"
                    class="workflow-node-library__category">
                <span class="workflow-node-library__category-icon"><x-workflow-icon :icon="$group['icon']" :amo="$groupKey !== 'system'" class="h-4 w-4"/></span>
                <span>{{ $group['title'] }}</span>
                <small>{{ count($group['items']) }}</small>
            </button>
        @endforeach
        <div x-show="mode === 'all'" class="workflow-node-library__category-caption">Действия</div>
        @if($logicActions !== [])
            <button x-cloak x-show="mode !== 'trigger'" type="button" x-on:click="selectCategory('logic')"
                    x-bind:aria-current="view === 'logic' && query === '' ? 'true' : null" class="workflow-node-library__category">
                <span class="workflow-node-library__category-icon"><x-filament::icon icon="heroicon-o-arrows-right-left" class="h-4 w-4"/></span>
                <span>Инструменты</span><small>{{ count($logicActions) }}</small>
            </button>
        @endif
        <button x-cloak x-show="mode !== 'trigger'" type="button" x-on:click="selectCategory('amocrm')"
                x-bind:aria-current="view.startsWith('amocrm') && query === '' ? 'true' : null" class="workflow-node-library__category">
            <span class="workflow-node-library__category-icon"><img src="{{ asset('images/workflows/amocrm.svg') }}" alt="" class="workflow-brand-icon"/></span>
            <span>amoCRM</span><small>{{ array_sum(array_column($actionEntities, 'count')) }}</small>
        </button>
        <button x-cloak x-show="mode !== 'trigger'" type="button" x-on:click="selectCategory('service')"
                x-bind:aria-current="view === 'service' && query === '' ? 'true' : null" class="workflow-node-library__category">
            <span class="workflow-node-library__category-icon"><x-workflow-icon icon="service-telegram" type="telegram_send_message" class="h-4 w-4"/></span>
            <span>Сервисы</span><small>1</small>
        </button>
    </nav>

    <div class="workflow-node-library__results">
        @foreach($triggerGroups as $groupKey => $group)
            <div x-cloak x-show="(mode === 'trigger' || mode === 'all') && (query === '' ? view === @js('trigger:'.$groupKey) : matchesAny(@js(array_column($group['items'], 'search_text'))))"
                 class="workflow-node-library__list">
                @foreach($group['items'] as $trigger)
                    <button x-show="query === '' || matches(@js($trigger['search_text']))" type="button"
                            x-on:click="workflowEditorCall($wire, 'selectTriggerType', @js($trigger['type']), !replaceTrigger)"
                            x-bind:disabled="workflowNodeIsAdding($wire)" wire:loading.attr="disabled" class="workflow-node-library__item">
                        <span class="workflow-node-library__item-icon workflow-node-library__item-icon--trigger"><x-workflow-icon :icon="$trigger['icon']" :amo="str_starts_with($trigger['type'], 'amocrm-') || $trigger['type'] === 'amo-button'" class="h-4 w-4"/></span>
                        <span><strong>{{ $trigger['display_name'] }}</strong></span>
                    </button>
                @endforeach
            </div>
        @endforeach

        <div x-cloak x-show="mode !== 'trigger' && (query === '' ? view === 'logic' : matchesAny(@js(array_column($logicActions, 'search_text'))))" class="workflow-node-library__list">
            @foreach($logicActions as $action)
                <button x-show="query === '' || matches(@js($action['search_text']))" type="button"
                        x-on:click="workflowEditorCall($wire, 'selectActionType', @js($action['type']))"
                        x-bind:disabled="workflowNodeIsAdding($wire)" wire:loading.attr="disabled" class="workflow-node-library__item">
                    <span class="workflow-node-library__item-icon"><x-workflow-icon :icon="$action['icon']" :type="$action['type']" class="h-4 w-4"/></span>
                    <span><strong>{{ $action['name'] }}</strong></span>
                </button>
            @endforeach
        </div>

        <div x-cloak x-show="mode !== 'trigger' && query === '' && view === 'amocrm'" class="workflow-node-library__list">
            @foreach($actionEntities as $key => $entity)
                <button type="button" x-on:click="selectEntity(@js($key))" class="workflow-node-library__item workflow-node-library__entity">
                    <span class="workflow-node-library__item-icon"><x-workflow-icon :icon="$entity['icon']" :amo="true" class="h-4 w-4"/></span>
                    <span><strong>{{ $entity['title'] }}</strong></span>
                    <small>{{ $entity['count'] }}</small>
                    <x-filament::icon icon="heroicon-m-chevron-right" class="workflow-node-library__entity-arrow"/>
                </button>
            @endforeach
        </div>

        @foreach($actionEntities as $key => $entity)
            <div x-cloak x-show="mode !== 'trigger' && (query === '' ? view === @js('amocrm:'.$key) : matchesAny(@js($entity['search_texts'])))" class="workflow-node-library__list">
                <div x-show="query === ''" class="workflow-node-library__result-heading workflow-node-library__entity-heading">
                    <button type="button" x-on:click="selectCategory('amocrm')" class="workflow-node-library__back" aria-label="Назад к сущностям amoCRM"><x-filament::icon icon="heroicon-m-chevron-left" class="h-4 w-4"/>amoCRM</button>
                </div>
                @foreach($entity['items'] as $action)
                    <button x-show="query === '' || matches(@js($action['search_text']))" type="button" aria-label="{{ $action['name'] }}"
                            x-on:click="workflowEditorCall($wire, 'selectActionType', @js($action['type']))"
                            x-bind:disabled="workflowNodeIsAdding($wire)" wire:loading.attr="disabled" class="workflow-node-library__item">
                        <span class="workflow-node-library__item-icon"><x-workflow-icon :icon="$action['icon']" :amo="true" class="h-4 w-4"/></span>
                        <span><strong>{{ $action['display_name'] }}</strong></span>
                    </button>
                @endforeach
                @foreach($entity['read_items'] ?? [] as $item)
                    <button x-show="query === '' || matches(@js($item['search_text']))" type="button"
                            x-on:click="workflowEditorCall($wire, 'selectReadOperation', @js($item['operation']))"
                            x-bind:disabled="workflowNodeIsAdding($wire)" wire:loading.attr="disabled" class="workflow-node-library__item">
                        <span class="workflow-node-library__item-icon"><x-workflow-icon :icon="\App\Services\Workflows\WorkflowAmoIcons::action('amocrm_read', ['operation' => $item['operation']], 'heroicon-o-circle-stack')" :amo="true" class="h-4 w-4"/></span>
                        <span><strong>{{ $item['name'] }}</strong></span>
                    </button>
                @endforeach
            </div>
        @endforeach

        <div x-cloak x-show="mode !== 'trigger' && (query === '' ? view === 'service' : matches('telegram телеграм отправить сообщение'))" class="workflow-node-library__list">
            <button x-show="query === '' || matches('telegram телеграм отправить сообщение')" type="button"
                    x-on:click="workflowEditorCall($wire, 'selectActionType', 'telegram_send_message')"
                    x-bind:disabled="workflowNodeIsAdding($wire)" wire:loading.attr="disabled" class="workflow-node-library__item">
                <span class="workflow-node-library__item-icon"><x-workflow-icon icon="service-telegram" type="telegram_send_message" class="h-4 w-4"/></span>
                <span><strong>Отправить сообщение</strong></span>
            </button>
        </div>
        <p x-cloak x-show="query !== '' && !(mode !== 'trigger' && matchesAny(@js($actionSearchTexts))) && !(mode !== 'action' && matchesAny(@js($triggerSearchTexts)))"
           class="workflow-node-library__no-results">Ничего не найдено. Попробуйте другое название.</p>
    </div>
</div>

<div x-cloak x-show="mode === 'variables'" class="workflow-node-library__variables workflow-node-library__body">
    @include('filament.workflow-builder.mask-reference', [
        'groups' => \App\Services\Workflows\WorkflowTriggerReferenceCatalog::maskGroups($triggerDefinition) + $maskGroups,
        'systemIdGroups' => $systemIdGroups,
    ])
</div>
