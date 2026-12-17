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
function field(label, control) {
    return el('label', el('span', label), control);
}
function section(title, ...children) {
    return el('fieldset', el('legend', title), ...children);
}
function select(options, value) {
    const control = el('select');
    Object.entries(options).forEach(([key, label]) => control.add(new Option(label, key)));
    control.value = value;
    return control;
}
function input(type, value = '') {
    const control = el('input');
    control.type = type;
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
function lines(values) {
    const control = el('textarea');
    control.rows = 2;
    control.value = values.join('\n');
    return control;
}
function button(label, handler, kind = '') {
    const control = el('button', label);
    control.type = 'button';
    control.className = kind;
    control.onclick = handler;
    return control;
}
function table(headers) {
    const row = el('tr', ...headers.map(text => el('th', text)));
    const body = el('tbody');
    return {node: el('div', el('table', el('thead', row), body)), body};
}

function ruleForm(config, save) {
    const s = config.settings || {};
    const fields = {phone: 'Телефон', email: 'Email', name: 'Полное имя', first_name: 'Имя', last_name: 'Фамилия'};
    (config.fields || []).forEach(f => { fields['cf:' + f.id] = f.name + ' (ID ' + f.id + ')'; });
    const fieldList = Object.assign({}, fields, {custom: 'Указать ID поля…'});

    function fieldPicker(value) {
        const manual = input('number', value && !fields[value] ? value.replace(/^cf:/, '') : '');
        manual.min = '1';
        manual.placeholder = 'ID поля';
        manual.setAttribute('aria-label', 'ID поля');
        const choice = select(fieldList, value && !fields[value] ? 'custom' : value || 'phone');
        choice.setAttribute('aria-label', 'Поле контакта');
        function toggle() {
            manual.hidden = choice.value !== 'custom';
            manual.required = !manual.hidden;
            manual.disabled = manual.hidden;
        }
        choice.onchange = toggle;
        toggle();
        const node = el('div', choice, manual);
        node.className = 'cm-picker';
        return {node, read: () => manual.hidden ? choice.value : 'cf:' + manual.value};
    }

    const form = el('form');
    const active = checked('Обрабатывать контакты', config.active);
    const automatic = checked('Обрабатывать создание и изменение контактов', s.auto_enabled);
    const delay = input('number', s.delay_seconds ?? 0);
    delay.min = '0'; delay.max = '2592000'; delay.required = true;
    const groups = el('div');
    const groupReaders = new Map();

    function addGroup(keys) {
        const group = el('div');
        group.className = 'cm-group';
        const list = el('div');
        const conditions = new Map();
        function addCondition(value) {
            const picker = fieldPicker(value);
            const row = el('div', picker.node, button('Убрать', () => {
                row.remove(); conditions.delete(row);
            }));
            row.className = 'cm-row';
            conditions.set(row, picker.read);
            list.append(row);
        }
        keys.forEach(addCondition);
        group.append(list, button('Добавить условие И', () => addCondition('email')),
            button('Убрать группу', () => { group.remove(); groupReaders.delete(group); }));
        groupReaders.set(group, () => Array.from(conditions.values(), read => read()));
        groups.append(group);
    }
    (s.groups || [['phone'], ['email']]).forEach(addGroup);

    const phones = lines(s.exclude_phones || []);
    const tags = lines(s.exclude_tags || []);
    const primary = select(primaryOptions, s.primary || 'oldest');
    const responsible = select(priorities, s.responsible || 'primary');
    function mapping(items, isPriority) {
        const rows = el('div');
        const readers = new Map();
        function add(key, value) {
            const picker = fieldPicker(key);
            const control = isPriority ? select(priorities, value || 'primary') : lines(value || []);
            control.setAttribute('aria-label', isPriority ? 'Источник значения' : 'Исключённые значения, по одному в строке');
            const row = el('div', picker.node, control, button('Убрать', () => { row.remove(); readers.delete(row); }));
            row.className = 'cm-row';
            rows.append(row);
            readers.set(row, () => [picker.read(), isPriority ? control.value : splitLines(control.value)]);
        }
        Object.entries(items || {}).forEach(([key, value]) => add(key, value));
        return {
            node: el('div', rows, button('Добавить поле', () => add('name'))),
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
    const submit = el('button', 'Сохранить правила');
    submit.className = 'cm-primary';
    submit.type = 'submit';
    form.append(section('Обработка', active.node, automatic.node, field('Задержка перед склейкой, сек.', delay)),
        section('Условия совпадения', el('p', 'Внутри группы должны совпасть все поля. Достаточно совпадения одной группы.'),
            groups, button('Добавить группу ИЛИ', () => addGroup(['phone']))),
        section('Исключения', field('Номера телефонов, по одному в строке', phones),
            field('ID или названия тегов, по одному в строке', tags),
            el('p', 'Значения полей для исключения, по одному в строке'), excludes.node),
        section('Объединение', field('Как выбрать основную карточку', primary), field('Откуда взять ответственного', responsible),
            el('p', 'Приоритет значений отдельных полей'), priority.node),
        submit);
    form.onsubmit = event => {
        event.preventDefault();
        save(submit, () => {
            const conditions = Array.from(groupReaders.values(), read => read());
            if (!conditions.length || conditions.some(group => !group.length)) {
                throw new Error('Добавьте хотя бы одно условие в каждую группу.');
            }
            return {active: active.control.checked, settings: {
                ...s, auto_enabled: automatic.control.checked, delay_seconds: Number(delay.value),
                groups: conditions, primary: primary.value, responsible: responsible.value,
                exclude_phones: splitLines(phones.value), exclude_tags: splitLines(tags.value),
                exclude_fields: excludes.read(), field_priority: priority.read()
            }};
        });
    };
    return form;
}

function mountPanel(root, request) {
    root.classList.add('clever-contact-merge');
    const connection = el('p');
    connection.className = 'cm-connection';
    const nav = el('nav');
    nav.setAttribute('aria-label', 'Разделы виджета');
    const message = el('p');
    message.setAttribute('role', 'status');
    message.className = 'cm-message';
    let pane;
    let openTab;
    let filter = {contact_id: '', from: '', to: '', page: 1};

    function notice(text, failed = false) {
        message.textContent = text;
        message.classList.toggle('cm-error', failed);
    }
    async function action(control, perform, success) {
        const origin = pane;
        control.disabled = true; notice('');
        try {
            const result = await perform();
            if (pane === origin) { await success(result); }
        } catch (error) {
            if (pane === origin) { notice(error.message || 'Не удалось выполнить запрос.', true); }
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
        return button(isMerge ? 'Объединить дубли в базе' : 'Запустить анализ', event => {
            const control = event.currentTarget;
            const submit = () => action(control, () => request('scans', 'POST', {mode}), async () => {
                await openTab('scan');
                notice('Обработка поставлена в очередь.');
            });
            if (isMerge) { ask(control, 'Объединить совпавшие контакты во всей базе по сохранённым правилам?', submit); }
            else { submit(); }
        }, isMerge ? '' : 'cm-primary');
    }
    function scanStatus(scan) {
        if (!scan) { return el('p', 'Обработка базы ещё не запускалась.'); }
        const title = {merge: 'Объединение', analyze: 'Анализ', index: 'Обновление индекса'}[scan.mode] || scan.mode;
        const detail = [title, labels[scan.status] || scan.status];
        if (scan.processed != null) { detail.push('Обработано контактов: ' + scan.processed); }
        if (scan.created_at) { detail.push(displayDate(scan.created_at)); }
        return el('p', detail.filter(Boolean).join(' · '));
    }
    async function history(target) {
        const contact = input('number', filter.contact_id); contact.min = 1;
        const from = input('date', filter.from);
        const to = input('date', filter.to);
        const form = el('form', field('ID контакта', contact), field('С даты', from), field('По дату', to), el('button', 'Найти'));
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
            check.disabled = !item.can_undo;
            check.onchange = () => {
                if (check.checked) { selected.add(item.id); } else { selected.delete(item.id); }
                rollback.disabled = !selected.size;
            };
            const status = [labels[item.status] || item.status, item.detail].filter(Boolean).join('. ');
            grid.body.append(el('tr', ...[check, displayDate(item.created_at), item.primary_id, item.secondary_id,
                sources[item.source] || item.source, (item.reasons || []).map(key => ({phone: 'Телефон', email: 'Email', name: 'Полное имя', first_name: 'Имя', last_name: 'Фамилия'}[key] || String(key).replace(/^cf:/, 'Поле '))).join(', '), status].map(value => el('td', value ?? ''))));
        });
        const pages = el('div');
        for (const [label, number] of [['Назад', page.current_page - 1], ['Вперёд', page.current_page + 1]]) {
            const control = button(label, () => { filter.page = number; openTab('history'); });
            control.disabled = number < 1 || number > page.last_page;
            pages.append(control);
        }
        target.append(grid.node, pages, rollback);
    }

    const tabs = {rules: 'Правила', scan: 'Обработка базы', history: 'История', stats: 'Статистика'};
    openTab = async tab => {
        const previous = pane;
        const target = el('div');
        pane = target;
        if (previous) { previous.replaceWith(target); } else { root.append(target); }
        nav.querySelectorAll('button').forEach(b => b.setAttribute('aria-current', b.dataset.tab === tab ? 'page' : 'false'));
        notice('Загрузка…');
        try {
            if (tab === 'rules') {
                const config = await request('settings');
                if (target !== pane) { return; }
                if (config.account) {
                    const domain = config.account.includes('.') ? config.account : config.account + '.amocrm.ru';
                    const state = config.active === false ? 'Обработка остановлена' :
                        config.write_enabled ? 'Обработка доступна' : 'Проверьте подписку и подключение';
                    connection.textContent = domain + ' · ' + state;
                } else {
                    connection.textContent = 'Подключите аккаунт amoCRM для обработки базы.';
                }
                target.append(ruleForm(config, (control, payload) => action(control,
                    () => request('settings', 'PUT', payload()), async () => {
                        await openTab('rules');
                        notice('Правила сохранены.');
                    })));
            } else if (tab === 'history') {
                await history(target);
            } else {
                const stats = await request('statistics');
                if (tab === 'scan') {
                    target.append(section('Последний запуск', scanStatus(stats.scan), button('Обновить', () => openTab('scan'))),
                        section('Обработать все контакты', el('p', 'Анализ запишет найденные пары в историю. При объединении изменятся карточки в amoCRM.'),
                            runScan('analyze'), runScan('merge')));
                } else {
                    const grid = table(['Результат', 'Пар контактов']);
                    Object.entries(stats.counts || {}).forEach(([key, count]) => grid.body.append(el('tr', el('td', labels[key] || key), el('td', count))));
                    if (stats.indexed_contacts != null) { target.append(el('p', 'Контактов в индексе: ' + stats.indexed_contacts)); }
                    target.append(grid.body.children.length ? grid.node : el('p', 'Статистика появится после первой обработки.'));
                    target.append(button('Обновить', () => openTab('stats')));
                }
            }
            if (target === pane) { notice(''); }
        } catch (error) {
            if (target === pane) {
                notice(error.message || 'Ошибка загрузки.', true);
                target.append(button('Повторить загрузку', () => openTab(tab)));
            }
        }
    };
    Object.entries(tabs).forEach(([key, title]) => {
        const btn = button(title, () => openTab(key)); btn.dataset.tab = key; nav.append(btn);
    });
    root.replaceChildren(connection, nav, message);
    const authStatus = new URLSearchParams(location.search).get('amocrm_auth');
    if (authStatus === 'success' || authStatus === 'error') {
        const feedback = el('p', authStatus === 'success' ? 'Аккаунт amoCRM подключён.' :
            'Не удалось подключить amoCRM. Попробуйте подключение ещё раз.');
        feedback.setAttribute('role', 'status');
        if (authStatus === 'error') { feedback.className = 'cm-error'; }
        root.prepend(feedback);
    }
    if (root.hasAttribute('data-connect-shared')) {
        const connect = button('Использовать подключение платформы', event => {
            action(event.currentTarget, () => request('connect-shared', 'POST', {}), async result => {
                if (result.authorization_url) {
                    const authorization = new URL(result.authorization_url);
                    if (authorization.origin !== 'https://www.amocrm.ru' || authorization.pathname.replace(/\/$/, '') !== '/oauth') {
                        throw new Error('Ссылка авторизации amoCRM недоступна.');
                    }
                    location.assign(authorization.href);
                    return;
                }
                root.removeAttribute('data-connect-shared');
                connect.remove();
                await openTab('rules');
                notice('Подключение платформы привязано.');
            });
        });
        root.insertBefore(connect, nav);
    }
    openTab('rules');
}

class ContactMergePanel extends HTMLElement {
    connectedCallback() {
        mountPanel(this, (path, method, data) => this.request(path, method, data));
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
