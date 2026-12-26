import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {runInNewContext} from 'node:vm';
import test from 'node:test';

test('click copies the full expression, not the name or field ID, including duplicate field names', async () => {
    const writes = [], timers = [];
    const window = {addEventListener() {}, setTimeout(callback) { timers.push(callback); }};
    runInNewContext(readFileSync(new URL('../../resources/js/workflows.js', import.meta.url), 'utf8'), {
        window, document: {addEventListener() {}},
        navigator: {clipboard: {async writeText(value) { writes.push(value); }}},
    });
    const browser = window.workflowVariableBrowser({'Сделка': [
        {value:'{{lead.cf(1781099)}}', label:'Телефон', options:[]},
        {value:'{{lead.cf(1781100)}}', label:'Телефон', options:[]},
    ]});
    browser.type = 'Сделка';
    for (const item of browser.items) await browser.copy(item.value);
    assert.deepEqual(writes, ['{{lead.cf(1781099)}}', '{{lead.cf(1781100)}}']);
    assert.equal(browser.copied, '{{lead.cf(1781100)}}');
    timers[0]();
    assert.equal(browser.copied, '{{lead.cf(1781100)}}');
    timers[1]();
    assert.equal(browser.copied, '');
});

test('reference categories, pipeline stages and copy actions are independent', async () => {
    const writes = [];
    const window = {addEventListener() {}, setTimeout() {}};
    runInNewContext(readFileSync(new URL('../../resources/js/workflows.js', import.meta.url), 'utf8'), {
        window, document: {addEventListener() {}},
        navigator: {clipboard: {async writeText(value) { writes.push(value); }}},
    });
    const browser = window.workflowVariableBrowser({
        'Воронки': [{id:'77', label:'Сопровождение', options:[{id:83974222, name:'За 7 дней до конца'}, {id:83974762, name:'Продление сегодня'}]}],
        'Поля': [{id:'42', label:'Телефон', value:'{{lead.cf(42)}}', group:'Сделка', options:[]}],
    });
    browser.showOptions(browser.items[0]);
    browser.query = '  дней   83974222  ';
    assert.equal(browser.items.length, 1);
    await browser.copy(browser.items[0].id, 'id:' + browser.items[0].id);
    assert.equal(browser.copied, 'id:83974222');
    browser.selectType('Поля');
    assert.equal(browser.selected, null);
    assert.equal(browser.query, '');
    assert.equal(browser.copied, '');
    browser.query = 'сделка ТЕЛЕФОН';
    assert.equal(browser.items.length, 1);
    await browser.copy(browser.items[0].value);
    assert.deepEqual(writes, ['83974222', '{{lead.cf(42)}}']);
});
