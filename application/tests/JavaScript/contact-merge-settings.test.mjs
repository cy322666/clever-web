import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {runInNewContext} from 'node:vm';
import test from 'node:test';

const source = readFileSync(new URL('../../public/js/app/contact-merge.js', import.meta.url), 'utf8');
const {scanStatus, hookStatus, quotaStatus} = runInNewContext(
    source + '\n;({scanStatus, hookStatus, quotaStatus})',
    {HTMLElement: class {}, customElements: {get: () => true}}
);

test('the trial counter shows the remaining allowance and the paid plan has no cap', () => {
    assert.equal(quotaStatus({limit: 100, remaining: 1}), 'Осталось 1 из 100');
    assert.equal(quotaStatus({limit: 100, remaining: 0}), 'Исчерпан (100 из 100)');
    assert.equal(quotaStatus(null), 'Без ограничений');
});

test('last run shows the scan mode, progress and number of processed contacts', () => {
    assert.equal(scanStatus(null), 'Запусков пока нет');
    assert.equal(scanStatus({mode: 'analyze', status: 'indexing', processed: 0}),
        'Анализ · Индексирование\nОбработано контактов: 0');
    assert.equal(scanStatus({mode: 'merge', status: 'completed', processed: 6, created_at: '2026-12-18 07:12:19'}),
        'Объединение · Завершено\nОбработано контактов: 6');
    assert.equal(scanStatus({mode: 'merge', status: 'completed', processed: 42, merge_limit: 5, selected_pairs: 3}),
        'Объединение · Завершено\nОбработано контактов: 42\nОтобрано пар: 3 из 5');
});

test('webhook state only shows a confirmed date for an enabled, accessible automatic configuration', () => {
    const config = {account: 'fixture', can_edit: true, active: true, settings: {auto_enabled: true}, connected_at: '2026-12-14T12:30:00Z'};
    assert.match(hookStatus(config), /Регистрация подтверждена/);
    assert.match(hookStatus(config, {remaining: 0}), /приостановлена/);
    assert.match(hookStatus({...config, connected_at: null}), /Ожидает подтверждения/);
    assert.equal(hookStatus({...config, connected_at: null, webhook_notice: 'HTTP 402'}), 'HTTP 402');
    assert.equal(hookStatus({...config, settings: {auto_enabled: false}}), 'Автоматическая склейка выключена.');
    assert.equal(hookStatus({...config, active: false}), 'Обработка выключена.');
    assert.equal(hookStatus({...config, can_edit: false}), 'Недоступно для этого подключения.');
});
