const scanStatuses = {
    failed: 'Ошибка', stopped: 'Остановлено', running: 'В работе', completed: 'Завершено', pending: 'Ожидает', cancelled: 'Остановлено',
    indexing: 'Индексирование', matching: 'Поиск дублей', scanning: 'Чтение базы'
};
const displayDate = value => value ? new Date(value).toLocaleString('ru-RU') : '';

function hookStatus(config, trial) {
    if (config.can_edit === false || !config.account) { return 'Недоступно для этого подключения.'; }
    if (!config.active) { return 'Обработка выключена.'; }
    if (!config.settings.auto_enabled) { return 'Автоматическая склейка выключена.'; }
    if (trial?.remaining === 0) { return 'Склейка приостановлена до перехода на платный тариф.'; }
    if (config.webhook_notice) { return config.webhook_notice; }
    return config.connected_at ? 'Регистрация подтверждена ' + displayDate(config.connected_at) + '.'
        : 'Ожидает подтверждения регистрации в amoCRM.';
}

function quotaStatus(trial) {
    if (!trial) { return 'Без ограничений'; }
    return trial.remaining === 0
        ? `Исчерпан (${trial.limit} из ${trial.limit})`
        : `Осталось ${trial.remaining} из ${trial.limit}`;
}

function scanStatus(scan) {
    if (!scan) { return 'Запусков пока нет'; }
    const title = {merge: 'Объединение', analyze: 'Анализ', index: 'Обновление индекса'}[scan.mode] || scan.mode;
    const status = [title, scanStatuses[scan.status] || scan.status].filter(Boolean).join(' · ');
    const progress = scan.processed == null ? status : status + '\nОбработано контактов: ' + scan.processed;
    return scan.merge_limit == null ? progress : progress + '\nОтобрано пар: ' + scan.selected_pairs + ' из ' + scan.merge_limit;
}

function mountPanel(root, request) {
    const page = root.closest('.fi-page') || root;
    const message = root.querySelector('[data-cm-message]');
    const feedback = root.querySelector('[data-cm-auth-feedback]');
    const scan = root.querySelector('#contact-merge-scan');
    const scanActions = scan.querySelector('[data-cm-scan-actions]');
    const scanDetails = scan.querySelector('[data-cm-scan-status]');
    const scanDate = scan.querySelector('[data-cm-scan-date]');
    const scanMessage = scan.querySelector('[data-cm-scan-message]');
    const refresh = scan.querySelector('[data-cm-refresh]');
    const analyze = scan.querySelector('[data-cm-start="analyze"]');
    const openMerge = scan.querySelector('[data-cm-open-merge]');
    const mergeForm = scan.querySelector('[data-cm-merge-form]');
    const limitInput = mergeForm.elements.namedItem('limit');
    const mergeError = mergeForm.querySelector('[data-cm-merge-error]');
    let settings;
    let trial;
    let disposed = false;
    let startingScan = false;
    let statusRequest = 0;
    let scanRequest = 0;

    function notice(text, failed = false) {
        message.textContent = text;
        message.classList.toggle('cm-error', failed);
    }

    function showQuota() {
        const blocked = startingScan || trial === undefined || trial?.remaining === 0 || !settings?.write_enabled;
        for (const button of scan.querySelectorAll('[data-cm-merge]')) {
            button.disabled = blocked;
            button.classList.toggle('fi-disabled', blocked);
            button.setAttribute('aria-disabled', String(blocked));
        }
        scan.querySelector('[data-cm-allowance]').hidden = trial === undefined || !settings?.can_edit;
        scan.querySelector('[data-cm-quota]').textContent = quotaStatus(trial);
        const available = mergeForm.querySelector('[data-cm-merge-available]');
        available.hidden = !trial;
        available.textContent = trial ? quotaStatus(trial) : '';
        limitInput.max = trial ? String(trial.remaining) : '';
        const hooks = root.querySelector('[data-cm-hook-status]');
        if (hooks && settings) { hooks.textContent = hookStatus(settings, trial); }
    }

    function showSettings(config) {
        settings = config;
        root.querySelector('[data-cm-hook-notice]').textContent = config.webhook_notice || '';
        scanActions.disabled = startingScan || !settings.write_enabled;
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
        showQuota();
    }
    async function refreshSettings() {
        const sequence = ++statusRequest;
        const fresh = await request('settings');
        if (!disposed && sequence === statusRequest) { showSettings(fresh); }
    }
    async function refreshScan() {
        const sequence = ++scanRequest;
        refresh.disabled = true;
        scanMessage.textContent = '';
        try {
            const stats = await request('statistics');
            if (!disposed && sequence === scanRequest) {
                scanDetails.textContent = scanStatus(stats.scan);
                const date = stats.scan?.created_at;
                scanDate.textContent = date ? new Date(date).toLocaleString('ru-RU', {dateStyle: 'short', timeStyle: 'short'}) : '';
                scanDate.title = displayDate(date);
                trial = stats.trial ?? null;
                showQuota();
            }
        } catch (error) {
            if (!disposed && sequence === scanRequest) {
                scanDetails.textContent = error.message || 'Не удалось обновить статус обработки.';
                scanDate.textContent = scanDate.title = '';
            }
        } finally {
            if (sequence === scanRequest) { refresh.disabled = false; }
        }
    }

    function updateMergeScope() {
        const limited = mergeForm.elements.namedItem('scope').value === 'limited';
        mergeForm.querySelector('[data-cm-limit-field]').hidden = !limited;
        limitInput.disabled = !limited;
        limitInput.required = limited;
        mergeError.textContent = '';
    }
    function resetMergeForm() {
        mergeForm.reset();
        updateMergeScope();
    }
    function submitMerge(event) {
        event.preventDefault();
        if (!mergeForm.reportValidity()) { return; }
        const scope = mergeForm.elements.namedItem('scope').value;
        const payload = {mode: 'merge', scope};
        if (scope === 'limited') { payload.limit = limitInput.value; }
        startScan(payload);
    }
    function startAnalysis() { startScan({mode: 'analyze'}); }
    async function startScan(payload) {
        const merging = payload.mode === 'merge';
        if (startingScan || !settings?.write_enabled || (merging && (trial === undefined || trial?.remaining === 0))) { return; }
        startingScan = true;
        scanActions.disabled = true;
        showQuota();
        mergeError.textContent = '';
        scanMessage.textContent = '';
        scanMessage.classList.remove('cm-error');
        try {
            await request('scans', 'POST', payload);
            if (disposed) { return; }
            if (merging) { window.dispatchEvent(new CustomEvent('close-modal', {detail: {id: 'contact-merge-confirm'}})); }
            await refreshScan();
            if (!disposed) { scanMessage.textContent = 'Обработка поставлена в очередь.'; }
        } catch (error) {
            if (!disposed && merging) { await refreshScan(); }
            if (disposed) { return; }
            scanMessage.textContent = error.message || 'Не удалось запустить обработку.';
            scanMessage.classList.add('cm-error');
            if (merging) { mergeError.textContent = scanMessage.textContent; }
        } finally {
            startingScan = false;
            scanActions.disabled = !settings.write_enabled;
            showQuota();
        }
    }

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
                refreshScan();
                notice(result.active ? 'Обработка включена.' : 'Обработка выключена.');
            }
        } catch (error) {
            if (!disposed) { notice(error.message || 'Не удалось сохранить изменения.', true); }
        } finally {
            if (!control.hasAttribute('data-cm-toggle') || settings?.can_edit !== false) { control.disabled = false; }
        }
    }
    const component = root.closest('[wire\\:id]') || page;
    function refreshStatus() {
        refreshScan();
        refreshSettings().catch(error => {
            if (!disposed) { notice(error.message || 'Не удалось обновить статус подключения.', true); }
        });
    }
    let stopMorph;
    function watchMorph() {
        stopMorph = window.Livewire?.hook('morphed', ({el}) => {
            if (!disposed && el === component && settings) { showSettings(settings); }
        });
    }
    if (window.Livewire) { watchMorph(); }
    else { document.addEventListener('livewire:init', watchMorph, {once: true}); }
    page.addEventListener('click', headerClick);
    component.addEventListener('contact-merge-rules-saved', refreshStatus);
    analyze.addEventListener('click', startAnalysis);
    openMerge.addEventListener('click', resetMergeForm);
    mergeForm.addEventListener('change', updateMergeScope);
    mergeForm.addEventListener('submit', submitMerge);
    refresh.addEventListener('click', refreshStatus);
    refreshStatus();
    return () => {
        disposed = true;
        stopMorph?.();
        document.removeEventListener('livewire:init', watchMorph);
        component.removeEventListener('contact-merge-rules-saved', refreshStatus);
        page.removeEventListener('click', headerClick);
        analyze.removeEventListener('click', startAnalysis);
        openMerge.removeEventListener('click', resetMergeForm);
        mergeForm.removeEventListener('change', updateMergeScope);
        mergeForm.removeEventListener('submit', submitMerge);
        refresh.removeEventListener('click', refreshStatus);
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
