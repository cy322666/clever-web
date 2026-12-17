const scanStatuses = {
    failed: 'Ошибка', stopped: 'Остановлено', running: 'В работе', completed: 'Завершено', pending: 'Ожидает', cancelled: 'Остановлено',
    indexing: 'Индексирование', matching: 'Поиск дублей', scanning: 'Чтение базы'
};
const displayDate = value => value ? new Date(value).toLocaleString('ru-RU') : '';

function el(tag, ...children) {
    const result = document.createElement(tag);
    result.append(...children);
    return result;
}
function panelControls(root) {
    const clone = name => root.querySelector('template[data-cm-template="' + name + '"]')?.content.firstElementChild?.cloneNode(true);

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

    return {section, button};
}

function hookStatus(config) {
    if (config.can_edit === false || !config.account) { return 'Недоступно для этого подключения.'; }
    if (!config.active) { return 'Обработка выключена.'; }
    if (!config.settings.auto_enabled) { return 'Автоматическая склейка выключена.'; }
    return config.connected_at ? 'Регистрация подтверждена ' + displayDate(config.connected_at) + '.'
        : 'Ожидает подтверждения регистрации в amoCRM.';
}

function markTab(tab, rules, content, nav) {
    rules.hidden = tab !== 'rules';
    content.hidden = tab === 'rules';
    for (const control of nav.querySelectorAll('[data-tab]')) {
        const active = control.dataset.tab === tab;
        control.setAttribute('aria-current', active ? 'page' : 'false');
        control.classList.toggle('fi-active', active);
    }
}

function mountPanel(root, request) {
    const {section, button} = panelControls(root);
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
    let statusRequest = 0;

    function notice(text, failed = false) {
        message.textContent = text;
        message.classList.toggle('cm-error', failed);
    }

    function showSettings(config) {
        settings = Object.assign(settings || {}, config);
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
        const detail = [title, scanStatuses[scan.status] || scan.status];
        if (scan.processed != null) { detail.push('Обработано контактов: ' + scan.processed); }
        if (scan.created_at) { detail.push(displayDate(scan.created_at)); }
        return el('p', detail.filter(Boolean).join(' · '));
    }
    openTab = async name => {
        tab = name;
        markTab(tab, rules, content, nav);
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
            const stats = await request('statistics');
            if (disposed || pane !== target) { return; }
            target.append(section('Последний запуск', scanStatus(stats.scan), button('Обновить', () => openTab('scan'))),
                section('Обработать все контакты', el('p', 'Анализ запишет найденные пары в историю. При объединении изменятся карточки в amoCRM.'),
                    runScan('analyze'), runScan('merge')));
            notice('');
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
                markTab(tab, rules, content, nav);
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
