const labels = {
    analyzed: 'Найдены дубли', queued: 'В очереди', verifying: 'Проверяем склейку',
    merged: 'Объединено', undo_queued: 'Ожидает отмены', undo_verifying: 'Проверяем отмену',
    undone: 'Отменено', skipped: 'Пропущено', failed: 'Ошибка', review: 'Требует проверки',
    stopped: 'Остановлено', running: 'В работе', completed: 'Завершено', pending: 'Ожидает', cancelled: 'Остановлено',
    indexing: 'Индексирование', matching: 'Поиск дублей', scanning: 'Чтение базы'
};
const sources = {base: 'Обработка базы', scan: 'Обработка базы', webhook: 'Вебхук'};
const primaryOptions = {
    oldest: 'Раньше создана', newest: 'Позже создана',
    with_leads: 'Есть связанные сделки', most_filled: 'Больше заполненных полей'
};
const priorities = {primary: 'Основная карточка', secondary: 'Вторая карточка', oldest: 'Ранняя карточка', newest: 'Поздняя карточка'};
const splitLines = value => value.split(/\r?\n/).map(line => line.trim()).filter(Boolean);
const displayDate = value => value ? new Date(value).toLocaleString('ru-RU') : '';

function el(tag, ...children) {
    const result = document.createElement(tag);
    result.append(...children);
    return result;
}
function panelControls(root) {
    const clone = name => root.querySelector('template[data-cm-template="' + name + '"]')?.content.firstElementChild?.cloneNode(true);

    function wrap(control) {
        const wrapper = clone('field-wrapper');
        if (!wrapper) { return control; }
        if (control.matches('textarea')) { wrapper.classList.add('fi-fo-textarea'); }
        wrapper.querySelector('[data-cm-control]').replaceWith(control);
        return wrapper;
    }

    function field(label, control) {
        const caption = el('span', label);
        caption.className = 'cm-field-label';
        const node = el('label', caption, wrap(control));
        node.className = 'cm-field';
        return node;
    }

    function section(title, ...children) {
        const node = clone('section');
        if (!node) { return el('fieldset', el('legend', title), ...children); }
        node.querySelector('[data-cm-title]').textContent = title;
        node.querySelector('[data-cm-body]').append(...children);
        return node;
    }

    function button(label, handler, kind = '') {
        const node = clone(kind === 'cm-primary' ? 'button-primary' : 'button-gray') || el('button');
        (node.querySelector('[data-cm-label]') || node).textContent = label;
        node.type = 'button';
        if (kind) { node.classList.add(kind); }
        node.onclick = handler;
        return node;
    }

    return {field, section, button, wrap};
}

function select(options, value) {
    const control = el('select');
    control.className = 'fi-select-input';
    Object.entries(options).forEach(([key, label]) => control.add(new Option(label, key)));
    control.value = value;
    return control;
}
function input(type, value = '') {
    const control = el('input');
    control.type = type;
    control.className = type === 'checkbox' ? 'fi-checkbox-input' : 'fi-input';
    control.value = value;
    return control;
}
function checked(label, value) {
    const control = input('checkbox');
    control.checked = !!value;
    const node = el('label', control, label);
    node.className = 'cm-check';
    return {node, control};
}
function tableRow(values) {
    const row = el('tr');
    row.className = 'fi-ta-row';
    for (const value of values) {
        const cell = el('td', value ?? '');
        cell.className = 'fi-ta-cell';
        row.append(cell);
    }
    return row;
}

function table(headers) {
    const row = el('tr');
    for (const text of headers) {
        const cell = el('th', text);
        cell.className = 'fi-ta-header-cell';
        cell.scope = 'col';
        row.append(cell);
    }
    const body = el('tbody');
    const table = el('table', el('thead', row), body);
    table.className = 'fi-ta-table';
    return {node: el('div', table), body};
}

const standardFields = {phone: 'Телефон', email: 'Email', name: 'Полное имя', first_name: 'Имя', last_name: 'Фамилия'};

function fieldCatalog(config) {
    const names = {...standardFields};
    const details = new Map();
    for (const info of config.fields || []) {
        const key = 'cf:' + info.id;
        names[key] = info.name;
        details.set(key, info);
    }
    const used = config.settings || {};
    const saved = [...(used.groups || []).flat(), ...Object.keys(used.exclude_fields || {}), ...Object.keys(used.field_priority || {})];
    for (const key of saved) {
        if (!names[key] && /^cf:\d+$/.test(key)) { names[key] = 'Сохранённое поле №' + key.slice(3); }
    }
    return {names, details};
}

let nextListId = 0;

function searchableField(ui, control) {
    if (control.options.length < 12) { return ui.wrap(control); }
    const datalist = el('datalist');
    datalist.id = 'cm-field-options-' + ++nextListId;
    const search = input('search');
    search.setAttribute('aria-label', 'Поиск поля контакта');
    search.setAttribute('list', datalist.id);
    search.placeholder = 'Найти поле контакта';
    search.required = true;
    const byLabel = new Map();
    const counts = new Map();
    for (const option of control.options) { counts.set(option.text, (counts.get(option.text) || 0) + 1); }
    for (const option of control.options) {
        // Account administrators can create multiple fields with the same name.
        const name = counts.get(option.text) > 1 && option.value.startsWith('cf:')
            ? option.text + ' (№' + option.value.slice(3) + ')' : option.text;
        byLabel.set(name, option.value);
        datalist.append(new Option(name, name));
        if (option.selected) { search.value = name; }
    }
    search.oninput = () => {
        const key = byLabel.get(search.value);
        search.setCustomValidity(key ? '' : 'Выберите поле из списка.');
        if (key && key !== control.value) {
            control.value = key;
            control.dispatchEvent(new Event('change'));
        }
    };
    return el('div', ui.wrap(search), datalist);
}

function fieldPicker(ui, value, catalog, onChange) {
    const options = {...catalog.names};
    // Preserve installed rules even if their field is missing from the current account catalog.
    for (const [key, info] of catalog.details) {
        if (['PHONE', 'EMAIL'].includes(info.code) && key !== value) { delete options[key]; }
    }
    const manualMode = !catalog.details.size;
    if (manualMode) { options.custom = 'Другое поле по ID'; }
    const control = select(options, value || 'phone');
    control.setAttribute('aria-label', 'Поле контакта');
    const manual = input('number');
    manual.min = 1; manual.placeholder = 'ID поля'; manual.setAttribute('aria-label', 'ID поля');
    const manualNode = ui.wrap(manual);
    manual.disabled = manualNode.hidden = true;
    function read() { return control.value === 'custom' ? 'cf:' + manual.value : control.value; }
    control.onchange = () => {
        manual.disabled = manualNode.hidden = control.value !== 'custom';
        manual.required = !manual.disabled;
        onChange?.(read());
    };
    manual.onchange = () => onChange?.(read());
    const node = el('div', searchableField(ui, control));
    if (manualMode) { node.append(manualNode); }
    node.className = 'cm-picker';
    return {node, read};
}

// Suggested entries are stored using the API value; the visible label can be a tag name.
function valueList(ui, values, choices, {label, addLabel, placeholder}) {
    const selected = new Map(values.map(value => [String(value), value]));
    const labels = new Map(choices.map(item => [String(item.value), item.label]));
    const selectedList = el('ul');
    selectedList.className = 'cm-selected-values';
    const text = el('textarea');
    text.rows = 1;
    text.placeholder = placeholder;
    text.setAttribute('aria-label', label);

    const picker = select({}, '');
    picker.setAttribute('aria-label', label);
    picker.add(new Option(placeholder, ''));
    choices.forEach(({label, value}, index) => picker.add(new Option(label, String(index))));
    picker.add(new Option('Ввести другое значение', 'manual'));
    const withChoices = choices.length > 0;
    const textNode = ui.wrap(text);
    function toggle() { text.disabled = textNode.hidden = withChoices && picker.value !== 'manual'; }
    picker.onchange = toggle;
    toggle();

    function pending() {
        if (!withChoices || picker.value === 'manual') { return splitLines(text.value); }
        return picker.value === '' ? [] : [choices[Number(picker.value)].value];
    }
    function render() {
        selectedList.replaceChildren();
        for (const [key, value] of selected) {
            const name = labels.get(key) || String(value);
            const remove = ui.button('Убрать', () => { selected.delete(key); render(); });
            remove.setAttribute('aria-label', 'Убрать: ' + name);
            const item = el('li', el('span', name), remove);
            item.className = 'cm-value-row';
            selectedList.append(item);
        }
        selectedList.hidden = selected.size === 0;
        for (let i = 0; i < choices.length; i++) {
            picker.options[i + 1].disabled = selected.has(String(choices[i].value));
        }
    }
    function add() {
        for (const value of pending()) { selected.set(String(value), value); }
        text.value = ''; picker.value = ''; toggle(); render();
        (withChoices ? picker : text).focus();
    }
    text.onkeydown = event => {
        if (event.key === 'Enter' && !event.shiftKey) { event.preventDefault(); add(); }
    };
    const entry = el('div', ...(withChoices ? [ui.wrap(picker)] : []), textNode, ui.button(addLabel, add));
    entry.className = 'cm-row';
    const node = el('div', selectedList, entry);
    node.className = 'cm-values';
    render();
    return {node, read() {
        const result = new Map(selected);
        for (const value of pending()) { result.set(String(value), value); }
        return Array.from(result.values());
    }};
}

function exclusionChoices(info) {
    if (info?.type === 'checkbox') {
        return [{value: '1', label: 'Да'}, {value: '0', label: 'Нет'}];
    }
    if (!['select', 'multiselect', 'radiobutton'].includes(info?.type)) { return []; }
    return (info.enums || []).map(item => ({label: String(item.value), value: String(item.value)}));
}

function ruleForm(config, save, ui) {
    const {field, section, button} = ui;
    const s = config.settings || {};
    const catalog = fieldCatalog(config);
    const form = el('form');
    const automatic = checked('Склеивать дубли при создании и изменении контакта', s.auto_enabled);
    const delay = input('number', s.delay_seconds ?? 0);
    delay.min = '0'; delay.max = '2592000'; delay.required = true;
    const groups = el('div');
    groups.className = 'cm-rule-groups';
    const groupReaders = new Map();

    function logic(text) {
        const node = el('span', text);
        node.className = 'cm-logic';
        return node;
    }
    function addGroup(keys) {
        const group = el('div');
        group.className = 'cm-group';
        const list = el('div');
        list.className = 'cm-rule-fields';
        const conditions = new Map();
        function updateRemoveButtons() {
            for (const control of list.querySelectorAll('[data-remove-condition]')) { control.hidden = conditions.size < 2; }
        }
        function addCondition(key) {
            const picker = fieldPicker(ui, key, catalog);
            const remove = button('Убрать условие', () => {
                conditions.delete(row); row.remove(); updateRemoveButtons();
            });
            remove.setAttribute('data-remove-condition', '');
            const row = el('div', logic('И'), picker.node, remove);
            row.className = 'cm-row';
            conditions.set(row, picker.read);
            list.append(row);
            updateRemoveButtons();
        }
        keys.forEach(addCondition);
        group.append(logic('ИЛИ'), list, button('Добавить условие', () => addCondition('email')),
            button('Удалить группу', () => { group.remove(); groupReaders.delete(group); }));
        groupReaders.set(group, () => Array.from(conditions.values(), read => read()));
        groups.append(group);
    }
    (s.groups || [['phone'], ['email']]).forEach(addGroup);

    const phones = valueList(ui, s.exclude_phones || [], [], {
        label: 'Исключаемый телефон', addLabel: 'Добавить телефон', placeholder: '+7 999 123-45-67'
    });
    const tags = valueList(ui, s.exclude_tags || [], (config.tags || []).map(tag => ({label: tag.name, value: tag.id})), {
        label: 'Исключаемый тег', addLabel: 'Добавить тег', placeholder: config.tags?.length ? 'Выберите тег' : 'Название тега'
    });
    const primary = select(primaryOptions, s.primary || 'oldest');
    const responsible = select(priorities, s.responsible || 'primary');
    function mapping(items, isPriority) {
        const rows = el('div');
        const readers = new Map();
        function add(key, value) {
            let editor;
            const container = el('div');
            function setEditor(key, initial = []) {
                editor = valueList(ui, initial, exclusionChoices(catalog.details.get(key)), {
                    label: 'Исключаемое значение', addLabel: 'Добавить значение', placeholder: 'Значение поля'
                });
                container.replaceChildren(editor.node);
            }
            const picker = fieldPicker(ui, key, catalog, isPriority ? undefined : selected => setEditor(selected));
            let priority;
            if (isPriority) {
                priority = select(priorities, value || 'primary');
                priority.setAttribute('aria-label', 'Источник значения');
                container.append(ui.wrap(priority));
            } else { setEditor(key, value); }
            const row = el('div', picker.node, container, button('Убрать поле', () => { row.remove(); readers.delete(row); }));
            row.className = 'cm-row';
            rows.append(row);
            readers.set(row, () => [picker.read(), isPriority ? priority.value : editor.read()]);
        }
        Object.entries(items || {}).forEach(([key, value]) => add(key, value));
        return {
            node: el('div', rows, button('Добавить поле контакта', () => add('name'))),
            read() {
                const result = {};
                for (const get of readers.values()) {
                    const [key, value] = get();
                    if (Object.hasOwn(result, key)) { throw new Error('Поле указано дважды.'); }
                    if (!isPriority && !value.length) { throw new Error('Введите значение исключения.'); }
                    result[key] = value;
                }
                return result;
            }
        };
    }
    const excludes = mapping(s.exclude_fields, false);
    const priority = mapping(s.field_priority, true);
    const submit = button('Сохранить правила', null, 'cm-primary');
    submit.type = 'submit';
    const webhookState = el('p', hookStatus(config));
    webhookState.className = 'cm-help';
    webhookState.setAttribute('data-cm-hook-status', '');
    webhookState.hidden = !automatic.control.checked;
    automatic.control.setAttribute('data-cm-automatic', '');
    automatic.control.onchange = () => {
        const changed = automatic.control.checked !== Boolean(config.settings.auto_enabled);
        webhookState.hidden = !automatic.control.checked && !changed;
        webhookState.textContent = changed ? 'Изменение вступит в силу после сохранения правил.' : hookStatus(config);
    };
    form.append(section('Обработка', automatic.node, webhookState, field('Задержка перед склейкой, сек.', delay)),
        section('Условия совпадения', el('p', 'Внутри группы должны совпасть все поля. Достаточно совпадения одной группы.'),
            groups, button('Добавить группу', () => addGroup(['phone']))),
        section('Исключения', el('h4', 'Телефоны'), phones.node, el('h4', 'Теги'), tags.node,
            el('h4', 'Значения полей'), excludes.node),
        section('Объединение', field('Как выбрать основную карточку', primary), field('Откуда взять ответственного', responsible),
            el('h4', 'Приоритет значений полей'), priority.node), submit);
    if (config.can_edit === false) {
        for (const control of form.elements) { control.disabled = true; }
    }
    form.onsubmit = event => {
        event.preventDefault();
        save(submit, () => {
            const conditions = Array.from(groupReaders.values(), read => read());
            if (!conditions.length || conditions.some(group => !group.length)) {
                throw new Error('Добавьте хотя бы одно условие в каждую группу.');
            }
            return {settings: {
                ...s, auto_enabled: automatic.control.checked, delay_seconds: Number(delay.value),
                groups: conditions, primary: primary.value, responsible: responsible.value,
                exclude_phones: phones.read(), exclude_tags: tags.read(),
                exclude_fields: excludes.read(), field_priority: priority.read()
            }};
        });
    };
    return form;
}

function hookStatus(config) {
    if (config.can_edit === false || !config.account) { return 'Недоступно для этого подключения.'; }
    if (!config.active) { return 'Обработка выключена.'; }
    if (!config.settings.auto_enabled) { return 'Автоматическая склейка выключена.'; }
    return config.connected_at ? 'Регистрация подтверждена ' + displayDate(config.connected_at) + '.'
        : 'Ожидает подтверждения регистрации в amoCRM.';
}

function mountPanel(root, request) {
    const ui = panelControls(root);
    const {field, section, button} = ui;
    const page = root.closest('.fi-page') || root;
    const content = root.querySelector('[data-cm-content]');
    const nav = root.querySelector('[data-cm-tabs]');
    const message = root.querySelector('[data-cm-message]');
    const domainLabel = root.querySelector('[data-cm-account]');
    const stateLabel = root.querySelector('[data-cm-status]');
    const feedback = root.querySelector('[data-cm-auth-feedback]');
    if (!content || !nav || !message) { return; }
    let pane;
    let openTab;
    let settings;
    let disposed = false;
    let filter = {contact_id: '', from: '', to: '', page: 1};
    let catalog = {...standardFields};

    function notice(text, failed = false) {
        message.textContent = text;
        message.classList.toggle('cm-error', failed);
    }

    function showSettings(config) {
        settings = Object.assign(settings || {}, config);
        catalog = fieldCatalog(config).names;
        if (domainLabel) {
            domainLabel.textContent = config.account
                ? (config.account.includes('.') ? config.account : config.account + '.amocrm.ru')
                : 'Аккаунт не подключён';
        }
        if (stateLabel) {
            stateLabel.textContent = !config.account ? 'Требуется подключение'
                : config.can_edit === false ? 'Доступ к обработке закрыт'
                : config.active ? 'Обработка включена' : 'Обработка выключена';
        }
        const accountAction = page.querySelector('[data-cm-account-action]');
        if (accountAction) { accountAction.hidden = root.hasAttribute('data-connect-shared') || !config.account; }
        for (const toggle of page.querySelectorAll('[data-cm-toggle]')) {
            toggle.hidden = (toggle.dataset.cmToggle === 'on') === config.active;
            toggle.disabled = !(config.can_edit ?? (root.dataset.canConfigure === '1'));
        }
        for (const hooks of root.querySelectorAll('[data-cm-hook-status]')) {
            const automatic = hooks.closest('form')?.querySelector('[data-cm-automatic]');
            const changed = automatic && automatic.checked !== Boolean(config.settings.auto_enabled);
            hooks.hidden = Boolean(automatic && !automatic.checked && !changed);
            hooks.textContent = changed ? 'Изменение вступит в силу после сохранения правил.' : hookStatus(config);
        }
    }
    async function action(control, perform, success) {
        const origin = pane;
        control.disabled = true; notice('');
        try {
            const result = await perform();
            if (!disposed && pane === origin) { await success(result); }
        } catch (error) {
            if (!disposed && pane === origin) { notice(error.message || 'Не удалось выполнить запрос.', true); }
        } finally {
            control.disabled = false;
        }
    }
    function ask(control, text, proceed) {
        control.disabled = true;
        const confirm = button('Подтвердить', () => {
            prompt.remove(); control.disabled = false; proceed();
        }, 'cm-primary');
        const cancel = button('Отмена', () => {
            prompt.remove(); control.disabled = false; control.focus();
        });
        const prompt = section(text, confirm, cancel);
        control.after(prompt);
        cancel.focus();
    }
    function runScan(mode) {
        const isMerge = mode === 'merge';
        const launch = button(isMerge ? 'Объединить дубли в базе' : 'Запустить анализ', event => {
            const control = event.currentTarget;
            const submit = () => action(control, () => request('scans', 'POST', {mode}), async () => {
                await openTab('scan');
                notice('Обработка поставлена в очередь.');
            });
            if (isMerge) { ask(control, 'Объединить совпавшие контакты во всей базе по сохранённым правилам?', submit); }
            else { submit(); }
        }, isMerge ? '' : 'cm-primary');
        launch.disabled = settings?.write_enabled === false;
        return launch;
    }
    function scanStatus(scan) {
        if (!scan) { return el('p', 'Обработка базы ещё не запускалась.'); }
        const title = {merge: 'Объединение', analyze: 'Анализ', index: 'Обновление индекса'}[scan.mode] || scan.mode;
        const detail = [title, labels[scan.status] || scan.status];
        if (scan.processed != null) { detail.push('Обработано контактов: ' + scan.processed); }
        if (scan.created_at) { detail.push(displayDate(scan.created_at)); }
        return el('p', detail.filter(Boolean).join(' · '));
    }
    async function historyStatistics(summary) {
        try {
            const stats = await request('statistics');
            const metrics = el('dl');
            metrics.className = 'cm-access cm-history-stats';
            if (stats.indexed_contacts != null) {
                metrics.append(el('div', el('dt', 'Контактов в индексе'), el('dd', stats.indexed_contacts)));
            }
            const counts = Object.entries(stats.counts || {});
            for (const [status, count] of counts) {
                metrics.append(el('div', el('dt', labels[status] || status), el('dd', count)));
            }
            summary.replaceChildren(metrics);
            if (!counts.length) { summary.append(el('p', 'Статистика появится после первой обработки.')); }
        } catch {
            summary.textContent = 'Не удалось загрузить статистику.';
        }
    }

    async function history(target) {
        const contact = input('number', filter.contact_id); contact.min = 1;
        const from = input('date', filter.from);
        const to = input('date', filter.to);
        const search = button('Найти', null);
        search.type = 'submit';
        const form = el('form', field('ID контакта', contact), field('С даты', from), field('По дату', to), search);
        form.className = 'cm-filters';
        form.onsubmit = event => {
            event.preventDefault();
            filter = {contact_id: contact.value, from: from.value, to: to.value, page: 1};
            openTab('history');
        };
        const query = new URLSearchParams(Object.entries(filter).filter(([, value]) => value !== ''));
        const page = await request('history?' + query.toString());
        target.append(form);
        if (!page.data.length) { target.append(el('p', 'Записей не найдено.')); return; }
        const grid = table(['Отмена', 'Дата', 'Основной ID', 'Второй ID', 'Источник', 'Причина', 'Результат']);
        const selected = new Set();
        const rollback = button('Отменить выбранные склейки', event => {
            if (!selected.size) { return; }
            const control = event.currentTarget;
            const ids = Array.from(selected);
            ask(control, 'Отменить выбранные склейки (' + ids.length + ')?', () => action(control,
                () => request('undo', 'POST', {ids}), async result => {
                    await openTab('history');
                    notice('Поставлено в очередь на отмену: ' + result.queued + '.');
                }));
        });
        rollback.disabled = true;
        page.data.forEach(item => {
            const check = input('checkbox');
            check.setAttribute('aria-label', 'Выбрать склейку ' + item.id);
            check.disabled = !item.can_undo || settings?.write_enabled === false;
            check.onchange = () => {
                if (check.checked) { selected.add(item.id); } else { selected.delete(item.id); }
                rollback.disabled = !selected.size;
            };
            const status = [labels[item.status] || item.status, item.detail].filter(Boolean).join('. ');
            grid.body.append(tableRow([check, displayDate(item.created_at), item.primary_id, item.secondary_id,
                sources[item.source] || item.source, (item.reasons || []).map(key => catalog[key] || String(key).replace(/^cf:/, 'Поле №')).join(', '), status]));
        });
        const pages = el('div');
        for (const [label, number] of [['Назад', page.current_page - 1], ['Вперёд', page.current_page + 1]]) {
            const control = button(label, () => { filter.page = number; openTab('history'); });
            control.disabled = number < 1 || number > page.last_page;
            pages.append(control);
        }
        target.append(grid.node, pages, rollback);
    }

    openTab = async tab => {
        const target = el('div');
        target.dataset.section = tab;
        pane = target;
        content.replaceChildren(target);
        page.querySelector('[data-cm-history]')?.setAttribute('aria-current', tab === 'history' ? 'page' : 'false');
        nav.querySelectorAll('[data-tab]').forEach(control => {
            const active = control.dataset.tab === tab;
            control.setAttribute('aria-current', active ? 'page' : 'false');
            control.classList.toggle('fi-active', active);
        });
        notice('Загрузка…');
        try {
            if (tab === 'rules') {
                const config = await request('settings');
                if (disposed || target !== pane) { return; }
                showSettings(config);
                target.append(ruleForm(settings, (control, payload) => action(control,
                    () => request('settings', 'PUT', payload()), async () => {
                        await openTab('rules');
                        notice('Правила сохранены.');
                    }), ui));
            } else if (tab === 'history') {
                const summary = el('div', 'Загрузка…');
                target.append(section('Статистика за всё время', summary, button('Обновить', () => openTab('history'))));
                await Promise.all([historyStatistics(summary), history(target)]);
            } else if (tab === 'scan') {
                const stats = await request('statistics');
                target.append(section('Последний запуск', scanStatus(stats.scan), button('Обновить', () => openTab('scan'))),
                    section('Обработать все контакты', el('p', 'Анализ запишет найденные пары в историю. При объединении изменятся карточки в amoCRM.'),
                        runScan('analyze'), runScan('merge')));
            }
            if (target === pane) { notice(''); }
        } catch (error) {
            if (target === pane) {
                notice(error.message || 'Ошибка загрузки.', true);
                target.append(button('Повторить загрузку', () => openTab(tab)));
            }
        }
    };
    function navigate(event) {
        const control = event.target.closest('[data-tab]');
        if (control && nav.contains(control)) { openTab(control.dataset.tab); }
    }
    nav.addEventListener('click', navigate);
    const authStatus = new URLSearchParams(location.search).get('amocrm_auth');
    if (feedback && (authStatus === 'success' || authStatus === 'error')) {
        feedback.textContent = authStatus === 'success' ? 'Аккаунт amoCRM подключён.' : 'Не удалось подключить amoCRM. Повторите подключение.';
        feedback.classList.toggle('cm-error', authStatus === 'error');
        feedback.hidden = false;
    }
    let refreshingAccount = false;
    async function headerClick(event) {
        if (event.target.closest('[data-cm-history]')) {
            await openTab('history');
            return;
        }
        if (event.target.closest('[data-cm-account-action]')) {
            if (refreshingAccount) { return; }
            refreshingAccount = true;
            try {
                const fresh = await request('settings');
                if (!disposed) { showSettings(fresh); }
            } catch (error) {
                if (!disposed) { notice(error.message || 'Не удалось обновить статус подключения.', true); }
            } finally { refreshingAccount = false; }
            return;
        }
        const control = event.target.closest('[data-cm-connect], [data-cm-toggle]');
        if (!control || control.disabled || control.hidden) { return; }
        event.preventDefault();
        control.disabled = true;
        notice('');
        try {
            if (control.hasAttribute('data-cm-connect')) {
                const result = await request('connect-shared', 'POST', {});
                if (result.authorization_url) {
                    const url = new URL(result.authorization_url);
                    if (url.origin !== 'https://www.amocrm.ru' || url.pathname.replace(/\/$/, '') !== '/oauth') {
                        throw new Error('Ссылка авторизации amoCRM недоступна.');
                    }
                    location.assign(url.href);
                    return;
                }
                root.removeAttribute('data-connect-shared');
                control.hidden = true;
                await openTab('rules');
                notice('Подключение платформы привязано.');
            } else {
                const enable = control.dataset.cmToggle === 'on';
                const result = await request('settings', 'PUT', {active: enable});
                if (!settings) { showSettings(await request('settings')); }
                else {
                    // Preserve the open form and unsaved field edits; refresh only its persisted access state.
                    Object.assign(settings, result, {write_enabled: result.active && settings.can_edit !== false});
                    showSettings(settings);
                }
                const tab = pane?.dataset.section;
                if (tab && tab !== 'rules') { await openTab(tab); }
                notice(result.active ? 'Обработка включена.' : 'Обработка выключена.');
            }
        } catch (error) {
            if (!disposed) { notice(error.message || 'Не удалось сохранить изменения.', true); }
        } finally {
            if (!control.hasAttribute('data-cm-toggle') || settings?.can_edit !== false) { control.disabled = false; }
        }
    }
    page.addEventListener('click', headerClick);
    openTab('rules');
    return () => {
        disposed = true;
        page.removeEventListener('click', headerClick);
        nav.removeEventListener('click', navigate);
    };
}

class ContactMergePanel extends HTMLElement {
    connectedCallback() {
        this.cleanup?.();
        this.cleanup = mountPanel(this, (path, method, data) => this.request(path, method, data));
    }

    disconnectedCallback() {
        this.cleanup?.();
    }

    async request(path, method = 'GET', data) {
        const response = await fetch(this.dataset.api + '/' + path, {
            method,
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': this.dataset.csrf
            },
            body: data === undefined ? undefined : JSON.stringify(data)
        });
        const body = await response.json().catch(() => ({}));
        if (!response.ok) {
            const errors = Object.values(body.errors || {}).flat().join(' ');
            throw new Error(errors || body.message || 'Ошибка запроса ' + response.status);
        }
        return body;
    }
}

if (!customElements.get('clever-contact-merge-panel')) {
    customElements.define('clever-contact-merge-panel', ContactMergePanel);
}
