import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {runInNewContext} from 'node:vm';
import test from 'node:test';

const source = readFileSync(new URL('../../public/js/app/contact-merge.js', import.meta.url), 'utf8');
const {scanStatus, hookStatus} = runInNewContext(
    source + '\n;({scanStatus, hookStatus})',
    {HTMLElement: class {}, customElements: {get: () => true}}
);

test('last run shows the scan mode, progress and number of processed contacts', () => {
    assert.equal(scanStatus(null), 'Обработка базы ещё не запускалась.');
    assert.equal(scanStatus({mode: 'analyze', status: 'indexing', processed: 0}),
        'Анализ · Индексирование · Обработано контактов: 0');
    assert.equal(scanStatus({mode: 'merge', status: 'completed', processed: 6}),
        'Объединение · Завершено · Обработано контактов: 6');
});

test('webhook state only shows a confirmed date for an enabled, accessible automatic configuration', () => {
    const config = {account: 'fixture', can_edit: true, active: true, settings: {auto_enabled: true}, connected_at: '2026-12-14T12:30:00Z'};
    assert.match(hookStatus(config), /Регистрация подтверждена/);
    assert.match(hookStatus({...config, connected_at: null}), /Ожидает подтверждения/);
    assert.equal(hookStatus({...config, settings: {auto_enabled: false}}), 'Автоматическая склейка выключена.');
    assert.equal(hookStatus({...config, active: false}), 'Обработка выключена.');
    assert.equal(hookStatus({...config, can_edit: false}), 'Недоступно для этого подключения.');
});
