import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {runInNewContext} from 'node:vm';
import test from 'node:test';

const source = readFileSync(new URL('../../public/js/app/contact-merge.js', import.meta.url), 'utf8');
const {markTab, hookStatus} = runInNewContext(
    source + '\n;({markTab, hookStatus})',
    {HTMLElement: class {}, customElements: {get: () => true}}
);

test('changing sections keeps the native rules form and its unsaved values mounted', () => {
    const input = {value: '120'};
    const rules = {hidden: false, firstChild: input};
    const content = {hidden: true};
    const link = key => ({
        dataset: {tab: key},
        setAttribute(name, value) { this[name] = value; },
        classList: {toggle(name, flag) { this[name] = flag; }}
    });
    const buttons = [link('rules'), link('scan')];
    const history = link('history');
    const nav = {querySelectorAll: () => buttons};
    for (const tab of ['scan', 'history', 'rules']) {
        markTab(tab, rules, content, nav, history);
        assert.equal(rules.hidden, tab !== 'rules');
        assert.equal(content.hidden, tab === 'rules');
        assert.equal(history['aria-current'], tab === 'history' ? 'page' : 'false');
        for (const control of buttons) {
            assert.equal(control.classList['fi-active'], control.dataset.tab === tab);
        }
    }
    assert.equal(rules.firstChild, input);
    assert.equal(input.value, '120');
});

test('webhook state only shows a confirmed date for an enabled, accessible automatic configuration', () => {
    const config = {account: 'fixture', can_edit: true, active: true, settings: {auto_enabled: true}, connected_at: '2026-12-14T12:30:00Z'};
    assert.match(hookStatus(config), /Регистрация подтверждена/);
    assert.match(hookStatus({...config, connected_at: null}), /Ожидает подтверждения/);
    assert.equal(hookStatus({...config, settings: {auto_enabled: false}}), 'Автоматическая склейка выключена.');
    assert.equal(hookStatus({...config, active: false}), 'Обработка выключена.');
    assert.equal(hookStatus({...config, can_edit: false}), 'Недоступно для этого подключения.');
});
