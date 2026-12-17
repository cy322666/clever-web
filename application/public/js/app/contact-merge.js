const labels = {
    analyzed: 'Найдены дубли', queued: 'В очереди', verifying: 'Проверяем склейку',
    merged: 'Объединено', undo_queued: 'Ожидает отмены', undo_verifying: 'Проверяем отмену',
    undone: 'Отменено', skipped: 'Пропущено', failed: 'Ошибка', review: 'Требует проверки',
    stopped: 'Остановлено', running: 'В работе', completed: 'Завершено', pending: 'Ожидает', cancelled: 'Остановлено',
    indexing: 'Индексирование', matching: 'Поиск дублей', scanning: 'Чтение базы'
};
const sources = {base: 'Обработка базы', scan: 'Обработка базы', webhook: 'Вебхук'};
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

    return {field, section, button};
}

function input(type, value = '') {
    const control = el('input');
    control.type = type;
    control.className = type === 'checkbox' ? 'fi-checkbox-input' : 'fi-input';
    control.value = value;
    return control;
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

function hookStatus(config) {
    if (config.can_edit === false || !config.account) { return 'Недоступно для этого подключения.'; }
    if (!config.active) { return 'Обработка выключена.'; }
    if (!config.settings.auto_enabled) { return 'Автоматическая склейка выключена.'; }
    return config.connected_at ? 'Регистрация подтверждена ' + displayDate(config.connected_at) + '.'
        : 'Ожидает подтверждения регистрации в amoCRM.';
}

function markTab(tab, rules, content, nav, historyAction) {
    rules.hidden = tab !== 'rules';
    content.hidden = tab === 'rules';
    historyAction?.setAttribute('aria-current', tab === 'history' ? 'page' : 'false');
    for (const control of nav.querySelectorAll('[data-tab]')) {
        const active = control.dataset.tab === tab;
        control.setAttribute('aria-current', active ? 'page' : 'false');
        control.classList.toggle('fi-active', active);
    }
}

function mountPanel(root, request) {
    const ui = panelControls(root);
    const {field, section, button} = ui;
    const page = root.closest('.fi-page') || root;
    const content = root.querySelector('[data-cm-content]');
    const nav = root.querySelector('[data-cm-tabs]');
    const message = root.querySelector('[data-cm-message]');
    const rules = root.querySelector('[data-cm-rules]');
    const feedback = root.querySelector('[data-cm-auth-feedback]');
    if (!content || !rules || !nav || !message) { return; }
    let pane;
    let tab = 'rules';
    let openTab;
    let settings;
    let disposed = false;
    let filter = {contact_id: '', from: '', to: '', page: 1};
    let catalog = {...standardFields};
    let statusRequest = 0;

    function notice(text, failed = false) {
        message.textContent = text;
        message.classList.toggle('cm-error', failed);
    }

    function showSettings(config) {
        settings = Object.assign(settings || {}, config);
        if (config.fields) {
            catalog = {...standardFields};
            for (const info of config.fields) { catalog['cf:' + info.id] = info.name; }
        }
        const domainLabel = root.querySelector('[data-cm-account]');
        const stateLabel = root.querySelector('[data-cm-status]');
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
        const hooks = root.querySelector('[data-cm-hook-status]');
        if (hooks) { hooks.textContent = hookStatus(settings); }
    }
    async function refreshSettings() {
        const sequence = ++statusRequest;
        const fresh = await request('settings');
        if (!disposed && sequence === statusRequest) { showSettings(fresh); }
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
        launch.disabled = !settings?.write_enabled;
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
            check.disabled = !item.can_undo || !settings?.write_enabled;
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

    openTab = async name => {
        tab = name;
        markTab(tab, rules, content, nav, page.querySelector('[data-cm-history]'));
        const target = tab === 'rules' ? rules : el('div');
        pane = target;
        if (tab === 'rules') {
            content.replaceChildren();
            notice('');
            return;
        }
        target.dataset.section = tab;
        content.replaceChildren(target);
        notice('Загрузка…');
        try {
            if (!settings) { await refreshSettings(); }
            if (disposed || pane !== target) { return; }
            if (tab === 'history') {
                const summary = el('div', 'Загрузка…');
                target.append(section('Статистика за всё время', summary, button('Обновить', () => openTab('history'))));
                await Promise.all([historyStatistics(summary), history(target)]);
            } else if (tab === 'scan') {
                const stats = await request('statistics');
                target.append(section('Последний запуск', scanStatus(stats.scan), button('Обновить', () => openTab('scan'))),
                    section('Обработать все контакты', el('p', 'Анализ запишет найденные пары в историю. При объединении изменятся карточки в amoCRM.'),
                        runScan('analyze'), runScan('merge')));
            }
            if (!disposed && target === pane) { notice(''); }
        } catch (error) {
            if (!disposed && target === pane) {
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
                await refreshSettings();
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
                if (!disposed) { location.reload(); }
            } else {
                const enable = control.dataset.cmToggle === 'on';
                const result = await request('settings', 'PUT', {active: enable});
                if (disposed) { return; }
                ++statusRequest;
                if (!settings) { await refreshSettings(); }
                else {
                    showSettings({...settings, ...result, write_enabled: result.active && settings.can_edit !== false});
                }
                if (tab !== 'rules') { await openTab(tab); }
                notice(result.active ? 'Обработка включена.' : 'Обработка выключена.');
            }
        } catch (error) {
            if (!disposed) { notice(error.message || 'Не удалось сохранить изменения.', true); }
        } finally {
            if (!control.hasAttribute('data-cm-toggle') || settings?.can_edit !== false) { control.disabled = false; }
        }
    }
    const component = root.closest('[wire\\:id]') || page;
    const refreshStatus = () => refreshSettings().catch(error => {
        if (!disposed) { notice(error.message || 'Не удалось обновить статус подключения.', true); }
    });
    let stopMorph;
    function watchMorph() {
        stopMorph = window.Livewire?.hook('morphed', ({el}) => {
            if (!disposed && el === component) {
                markTab(tab, rules, content, nav, page.querySelector('[data-cm-history]'));
                if (settings) { showSettings(settings); }
            }
        });
    }
    if (window.Livewire) { watchMorph(); }
    else { document.addEventListener('livewire:init', watchMorph, {once: true}); }
    page.addEventListener('click', headerClick);
    component.addEventListener('contact-merge-rules-saved', refreshStatus);
    openTab('rules');
    refreshStatus();
    return () => {
        disposed = true;
        stopMorph?.();
        document.removeEventListener('livewire:init', watchMorph);
        component.removeEventListener('contact-merge-rules-saved', refreshStatus);
        page.removeEventListener('click', headerClick);
        nav.removeEventListener('click', navigate);
    };
}

class ContactMergePanel extends HTMLElement {
    connectedCallback() {
        queueMicrotask(() => {
            if (this.isConnected && !this.cleanup) {
                this.cleanup = mountPanel(this, (path, method, data) => this.request(path, method, data));
            }
        });
    }

    disconnectedCallback() {
        this.cleanup?.();
        this.cleanup = null;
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
