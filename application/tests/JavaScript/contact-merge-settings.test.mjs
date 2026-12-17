import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {runInNewContext} from 'node:vm';
import test from 'node:test';

const source = readFileSync(new URL('../../public/js/app/contact-merge.js', import.meta.url), 'utf8');
const {fieldCatalog, exclusionChoices, hookStatus} = runInNewContext(
    source + '\n;({fieldCatalog, exclusionChoices, hookStatus})',
    {HTMLElement: class {}, customElements: {get: () => true}}
);

test('field selection includes installed rules when the amoCRM catalog is unavailable or a field was removed', () => {
    const settings = {groups: [['phone', 'cf:81']], exclude_fields: {'cf:82': ['Москва']}, field_priority: {'cf:83': 'oldest'}};
    const catalog = fieldCatalog({settings, fields: [{id: 81, name: 'Направление'}]});
    assert.equal(catalog.names['cf:81'], 'Направление');
    assert.equal(catalog.names['cf:82'], 'Сохранённое поле №82');
    assert.equal(catalog.names['cf:83'], 'Сохранённое поле №83');
    assert.equal(catalog.names.phone, 'Телефон');
});

test('field exclusions store the amoCRM value instead of its option ID', () => {
    const options = [{id: 71, value: 'Постоянный клиент'}];
    assert.equal(exclusionChoices({type: 'select', enums: options})[0].value, 'Постоянный клиент');
    assert.equal(exclusionChoices({type: 'multiselect', enums: options})[0].value, 'Постоянный клиент');
    assert.equal(exclusionChoices({type: 'checkbox'})[1].value, '0');
    assert.equal(exclusionChoices({type: 'multitext', enums: options}).length, 0);
});

test('webhook state only shows a confirmed date for an enabled, accessible automatic configuration', () => {
    const config = {account: 'fixture', can_edit: true, active: true, settings: {auto_enabled: true}, connected_at: '2026-12-14T12:30:00Z'};
    assert.match(hookStatus(config), /Регистрация подтверждена/);
    assert.match(hookStatus({...config, connected_at: null}), /Ожидает подтверждения/);
    assert.equal(hookStatus({...config, settings: {auto_enabled: false}}), 'Автоматическая склейка выключена.');
    assert.equal(hookStatus({...config, active: false}), 'Обработка выключена.');
    assert.equal(hookStatus({...config, can_edit: false}), 'Недоступно для этого подключения.');
});
