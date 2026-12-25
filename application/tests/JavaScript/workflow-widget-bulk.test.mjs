import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import test from 'node:test';

const source = readFileSync(new URL('../../public/amocrm/workflows/manual-buttons/script.js', import.meta.url), 'utf8');
const manifest = JSON.parse(readFileSync(new URL('../../public/amocrm/workflows/manual-buttons/manifest.json', import.meta.url), 'utf8'));
const plain = value => JSON.parse(JSON.stringify(value));

// Execute the actual AMD widget and its SDK callbacks without a live CRM or requests.
function widget(selected, area = 'clist', pathname = '/contacts/list/', settings = {}) {
    const elements = new Map();
    const handlers = new Map();
    const requests = [];
    function $(selector = '') {
        if (selector?.mockElement) return selector;
        if (elements.has(selector)) return elements.get(selector);
        const element = {
            mockElement: true, length: 0, values: {}, content: '', events: new Map(), changes: [],
            data(key, value) { if (arguments.length === 1) return this.values[key]; this.values[key] = value; return this; },
            remove() { this.values = {}; this.parentElement = null; return this; },
            append(html) { this.content += html; return this; },
            html(html) { this.content = html; return this; },
            text(text) { if (!arguments.length) return this.content; this.content = text; return this; },
            val(value) { if (!arguments.length) return this.value; this.value = value; return this; },
            hide() { this.hidden = true; return this; },
            show() { this.hidden = false; return this; },
            addClass() { return this; },
            removeClass() { return this; },
            closest(selector) {
                if (selector.includes('.widget_settings_block__item_field')) return this.fieldRow || $('');
                return this.boundary || $('');
            },
            parents() { return this.ancestors || $(''); },
            first() { return this; },
            is(selector) { return selector === ':visible' ? !!this.length && !this.hidden : this === selector; },
            filter(selector) {
                if (!this.length) return this;
                if (selector === ':visible') return this.hidden ? $('') : this;
                return selector.call(this) ? this : $('');
            },
            parent() { return this.parentElement || $(String(selector) + ' parent'); },
            after(element) { element.parentElement = this.parent(); return this; },
            each() { return this; }, not() { return this; }, off() { return this; },
            prop(key, value) { this.values[key] = value; return this; }, toArray() { return []; },
            find(child) { return $(String(selector) + ' ' + child); },
            on(event, selector, handler) {
                if (handler) handlers.set(selector, handler);
                if (typeof selector === 'function') this.events.set(event, selector);
                return this;
            },
            trigger(event) { this.changes.push(event); this.events.get(event)?.call(this); return this; },
        };
        if (typeof selector === 'string' && selector.startsWith('<div class="clever-workflow-dp">') && selector.endsWith('</div>')) {
            elements.set('dp-options', element.find('select').prop('disabled', true));
            elements.set('dp-hint', element.find('.clever-workflow-dp__hint'));
        }
        elements.set(selector, element);
        return element;
    }
    $.each = (items, callback) => Object.entries(items).forEach(([key, value]) => callback(key, value));
    $.extend = Object.assign;
    $.param = data => new URLSearchParams(data).toString();
    $.ajax = () => assert.fail('unsigned requests must never be made');
    let Widget;
    runInNewContext(source, {
        define(deps, factory) { Widget = factory($); },
        APP: { data: { current_card: { id: 42, name: 'Тестовая сделка' } } },
        window: { location: { pathname }, setTimeout() {}, clearTimeout() {} }, document: {},
    });
    const instance = new Widget();
    instance.system = () => ({ area });
    instance.list_selected = () => ({ selected });
    instance.crm_post = () => assert.fail('legacy CRM proxy must never be used');
    if (settings.authorized !== false) {
        instance.$authorizedAjax = options => {
            const request = { ...plain(options), data: options.data ? JSON.parse(options.data) : undefined };
            requests.push(request);
            return {
                done(success) {
                    request.success = success;
                    if (options.method === 'GET' && !settings.error) {
                        success({ ok: true, workflows: settings.workflows ?? [{ id: 7, name: 'Тест' }] });
                    }
                    return this;
                },
                fail(fail) { request.fail = fail; if (settings.error) fail(settings.error); return this; },
            };
        };
    }
    const dp = {};
    if (settings.dp) {
        instance.get_settings = () => ({ widget_code: 'clever_test' });
        const action = settings.dp.floating
            ? $('test-floating-pipeline-form')
            : $('.digital-pipeline__short-task_widget-style_clever_test').parent().parent().find('[data-action="send_widget_hook"]');
        const workflowSelector = 'input[name="workflow_id"], input[name$="[workflow_id]"]';
        const tokenSelector = 'input[name="dp_token"], input[name$="[dp_token]"]';
        action.length = 1;
        action[0] = {};
        dp.workflow = action.find(workflowSelector).val(settings.dp.workflow ?? '');
        dp.token = action.find(tokenSelector).val(settings.dp.token ?? '');
        dp.workflow.length = dp.token.length = 1;
        dp.workflow.parentElement = action;
        // Native amoCRM puts each title next to its input-control wrapper.
        for (const [name, input] of [['workflow', dp.workflow], ['token', dp.token]]) {
            const row = $(`test-dp-${name}-row`);
            row.length = 1;
            row.parentElement = action;
            row.find('input').length = 1;
            input.fieldRow = row;
            dp[name + 'Row'] = row;
        }
        if (settings.dp.floating) {
            dp.workflow.boundary = dp.token.boundary = action;
            dp.token.ancestors = action;
            elements.set(tokenSelector, dp.token);
        }
    }
    instance.callbacks.bind_actions();
    const button = $('test-button').data('workflow-id', 7).data('lead-id', '42');
    return {
        instance, requests, dp,
        clickRun() { handlers.get('.clever-workflow-bulk__scenario').call(button); },
        clickCardRun() { handlers.get('.clever-workflow-card__button').call(button); },
        modal: () => $('#clever-workflow-bulk-modal'),
        message: () => $('#clever-workflow-bulk-modal .clever-workflow-bulk__content').content,
        dpOptions: () => $('dp-options'),
        dpHint: () => $('dp-hint').content,
        dpHintHidden: () => $('dp-hint').hidden,
        dpMarkup: () => Array.from(elements.keys()).find(key => typeof key === 'string' && key.startsWith('<div class="clever-workflow-dp">')) ?? '',
    };
}

test('package supports the SDK deal and contact/company list locations', () => {
    assert.ok(manifest.locations.includes('llist-0'));
    assert.ok(manifest.locations.includes('clist-0'));
    assert.equal(manifest.widget.version, '1.0.56');
    assert.ok(source.includes("var VERSION = '" + manifest.widget.version + "'"));
});

for (const [callback, type, area, pathname] of [
    ['leads', 'lead', 'llist', '/leads/list/'],
    ['contacts', 'contact', 'clist', '/contacts/list/'],
    ['contacts', 'company', 'clist', '/companies/list/'],
    ['companies', 'company', 'clist', '/companies/list/'],
]) {
    test(`${callback} callback lists and runs only mass-action workflows for ${type}`, () => {
        const app = widget([{ id: 42, type, phones: ['79991234567'], emails: ['test@example.test'] }], area, pathname);
        app.instance.callbacks[callback].selected();
        assert.equal(new URL(app.requests[0].url).searchParams.get('source'), 'amo-bulk');
        assert.equal(app.requests[0].method, 'GET');
        app.clickRun();
        assert.equal(app.requests[1].url.endsWith('/bulk-run'), true);
        assert.equal(app.requests[1].method, 'POST');
        assert.equal(app.requests[1].contentType, 'application/json');
        assert.deepEqual(app.requests[1].data, {
            workflow_id: 7, source: 'amo-bulk', entities: [{ type, id: 42 }],
        });
        app.clickRun();
        assert.equal(app.requests.length, 2, 'double click must not enqueue twice');
    });
}

test('mixed selection deduplicates by type and ID without treating indexes or phone numbers as IDs', () => {
    const app = widget([
        { id: 42, type: 'contact', phones: ['79112223344'] },
        { id: 42, type: 'company' }, { id: 42, type: 'contacts' },
    ]);
    app.instance.callbacks.contacts.selected();
    app.clickRun();
    assert.deepEqual(app.requests[1].data.entities, [{ type: 'contact', id: 42 }, { type: 'company', id: 42 }]);
});

test('SDK keyed selection uses record IDs, not object keys', () => {
    const app = widget({ 0: { id: 42, type: 'lead' }, 1: { id: 55, type: 'lead' } }, 'llist', '/leads/list/');
    app.instance.callbacks.leads.selected();
    app.clickRun();
    assert.deepEqual(app.requests[1].data.entities, [{ type: 'lead', id: 42 }, { type: 'lead', id: 55 }]);
});

test('unknown or missing types in mixed contacts lists fail closed', () => {
    for (const selected of [[{ id: 42 }], [{ id: 42, type: 'task' }], [{ id: '42abc', type: 'contact' }]]) {
        const app = widget(selected);
        app.instance.callbacks.contacts.selected();
        assert.equal(app.requests.length, 0);
        assert.match(app.message(), /Не удалось определить тип/);
    }
});

test('empty and oversized selections never make requests', () => {
    for (const selected of [[], Array.from({ length: 251 }, (_, i) => ({ id: i + 1, type: 'contact' }))]) {
        const app = widget(selected);
        app.instance.callbacks.contacts.selected();
        assert.equal(app.requests.length, 0);
        assert.match(app.message(), /от 1 до 250/);
    }
});

test('a known list may supply a missing type, but never overrides an invalid explicit type or ID', () => {
    const app = widget([{id: '42'}], 'llist', '/leads/list/');
    app.instance.callbacks.leads.selected();
    app.clickRun();
    assert.deepEqual(app.requests[1].data.entities, [{type: 'lead', id: 42}]);

    for (const record of [
        {id: [42], type: 'lead'}, {id: '9007199254740992', type: 'lead'},
        {id: '42abc', type: 'lead'}, {id: 1.5, type: 'lead'},
        {id: 42, type: 'task'}, {id: 42, type: 1},
        {phones: ['79991234567'], type: 'lead'},
    ]) {
        const invalid = widget([record], 'llist', '/leads/list/');
        invalid.instance.callbacks.leads.selected();
        assert.equal(invalid.requests.length, 0);
        assert.match(invalid.message(), /Не удалось определить тип/);
    }
});

test('contact selection aliases keep the same typed bulk contract', () => {
    for (const callback of ['contacts:selected', 'contacts.selected']) {
        const app = widget([{id: 42, type: 'company'}]);
        app.instance.callbacks[callback]();
        app.clickRun();
        assert.deepEqual(app.requests[1].data.entities, [{type: 'company', id: 42}]);
    }
});

test('card buttons use an authenticated JSON POST without sending a caller-selected account', () => {
    const app = widget([], 'lcard', '/leads/detail/42');
    app.clickCardRun();
    assert.equal(app.requests[0].url.endsWith('/run'), true);
    assert.equal(app.requests[0].method, 'POST');
    assert.deepEqual(app.requests[0].data, { workflow_id: 7, lead_id: '42', lead_name: 'Тестовая сделка', source: 'amo-button' });
});

test('missing SDK authorization stops requests without a legacy fallback', () => {
    const app = widget([{ id: 42, type: 'contact' }], 'clist', '/contacts/list/', { authorized: false });
    app.instance.callbacks.contacts.selected();
    assert.equal(app.requests.length, 0);
    assert.match(app.message(), /Не удалось подтвердить пользователя amoCRM/);
});

test('Digital Pipeline preserves its callback contract and saves a matching workflow ID and token', () => {
    assert.equal(manifest.dp.settings.dp_token.required, true);
    assert.equal(manifest.dp.webhook_url, 'https://app.clevercrm.pro/api/amocrm/workflows/digital-pipeline');
    const app = widget([], 'digital_pipeline', '/settings/pipeline/leads/42', {
        dp: { workflow: '7' },
        workflows: [{ id: 7, name: 'Старый поток', dp_token: 'initial' }, { id: 8, name: 'Другой', dp_token: 'next' }, { id: 9, name: 'Без подтверждения' }],
    });
    app.instance.callbacks.dpSettings();
    assert.equal(app.requests[0].method, 'GET');
    assert.equal(new URL(app.requests[0].url).searchParams.get('source'), 'digital-pipeline');
    assert.equal(new URL(app.requests[0].url).searchParams.get('entity'), 'lead');
    assert.equal(app.dp.workflow.val(), '7');
    assert.equal(app.dp.token.val(), 'initial');
    assert.equal(app.dp.token.hidden, true);
    assert.equal(app.dpHint(), '');
    assert.equal(app.dpHintHidden(), true);
    assert.equal(app.dp.workflowRow.hidden, true);
    assert.equal(app.dp.tokenRow.hidden, true);
    assert.match(app.dpMarkup(), /clever-workflow-dp__select/);
    assert.doesNotMatch(app.dpMarkup(), /Обновить список|Выберите поток с запуском|clever-workflow-dp__refresh/);
    assert.doesNotMatch(app.dpOptions().content, /initial|Без подтверждения/);
    app.dpOptions().val('8').trigger('change');
    assert.equal(app.dp.workflow.val(), '8');
    assert.equal(app.dp.token.val(), 'next');
    assert.deepEqual(app.dp.token.changes, ['input', 'change', 'input', 'change']);
});

test('Digital Pipeline requests customer workflows and saves the selected customer token', () => {
    const app = widget([], 'digital_pipeline', '/settings/pipeline/customers', {
        dp: {},
        workflows: [{ id: 9, name: 'Покупатели', dp_token: 'customer-token' }],
    });
    app.instance.callbacks.dpSettings();
    assert.equal(new URL(app.requests[0].url).searchParams.get('entity'), 'customer');
    assert.match(app.dpOptions().content, /Покупатели/);
    app.dpOptions().val('9').trigger('change');
    assert.equal(app.dp.workflow.val(), '9');
    assert.equal(app.dp.token.val(), 'customer-token');
});

test('A Digital Pipeline timeout preserves the saved selection and explains the delay', () => {
    const app = widget([], 'digital_pipeline', '/settings/pipeline/customers', {
        dp: { workflow: '7', token: 'saved' }, error: { timeout: true },
    });
    app.instance.callbacks.dpSettings();
    assert.match(app.dpHint(), /10 секунд/);
    assert.equal(app.dp.workflow.val(), '7');
    assert.equal(app.dp.token.val(), 'saved');
});

test('Digital Pipeline keeps saved fields and disables selection when the signed list fails', () => {
    const app = widget([], 'digital_pipeline', '/settings/pipeline/leads/42', { dp: { workflow: '7', token: 'saved' }, error: { status: 403 } });
    app.instance.callbacks.dpSettings();
    assert.equal(app.dp.workflow.val(), '7');
    assert.equal(app.dp.token.val(), 'saved');
    assert.equal(app.dpOptions().values.disabled, true);
    assert.match(app.dpHint(), /Недостаточно прав/);
});

test('Digital Pipeline mounts inside the visible settings form outside the widget tile', () => {
    const app = widget([], 'digital_pipeline', '/settings/pipeline/leads/42', {
        dp: { floating: true },
        workflows: [{ id: 7, name: 'Проверка воронки', dp_token: 'signed-fixture-value' }],
    });
    app.instance.callbacks.dpSettings();
    assert.equal(app.requests.length, 1);
    assert.equal(new URL(app.requests[0].url).searchParams.get('source'), 'digital-pipeline');
    assert.equal(app.dp.workflow.hidden, true);
    assert.equal(app.dp.token.hidden, true);
    assert.match(app.dpOptions().content, /Проверка воронки/);
    app.dpOptions().val('7').trigger('change');
    assert.equal(app.dp.workflow.val(), '7');
    assert.equal(app.dp.token.val(), 'signed-fixture-value');
});

for (const error of [
    { status: 403, responseJSON: { message: 'Подключите amoCRM к «Потокам».' } },
    { status: 403, responseText: JSON.stringify({ message: 'Запрос amoCRM уже использован. Повторите действие.' }) },
    { status: 503, responseJSON: { message: 'Не удалось проверить права в amoCRM. Повторите попытку позже.' } },
]) {
    test(`Digital Pipeline displays the actual API rejection: ${error.responseJSON?.message ?? error.responseText}`, () => {
        const app = widget([], 'digital_pipeline', '/settings/pipeline/leads/42', { dp: { workflow: '7', token: 'saved' }, error });
        app.instance.callbacks.dpSettings();
        assert.equal(app.dpHint(), (error.responseJSON ?? JSON.parse(error.responseText)).message);
        assert.equal(app.dpHintHidden(), false);
        assert.equal(app.dp.workflow.val(), '7');
        assert.equal(app.dp.token.val(), 'saved');
        assert.equal(app.dpOptions().values.disabled, true);
    });
}

test('Digital Pipeline keeps an internal server error out of the user-facing message', () => {
    const app = widget([], 'digital_pipeline', '/settings/pipeline/leads/42', {
        dp: { workflow: '7', token: 'saved' },
        error: { status: 500, responseJSON: { message: 'SQLSTATE internal provider details' } },
    });
    app.instance.callbacks.dpSettings();
    assert.doesNotMatch(app.dpHint(), /SQLSTATE|internal provider/);
});

for (const responseText of ['null', '<html>Forbidden</html>']) {
    test(`Digital Pipeline falls back safely for an unexpected error body: ${responseText}`, () => {
        const app = widget([], 'digital_pipeline', '/settings/pipeline/leads/42', {
            dp: { workflow: '7', token: 'saved' }, error: { status: 403, responseText },
        });
        app.instance.callbacks.dpSettings();
        assert.match(app.dpHint(), /Недостаточно прав/);
        assert.equal(app.dpOptions().values.disabled, true);
    });
}
