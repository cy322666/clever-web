import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {runInNewContext} from 'node:vm';

const script = readFileSync(new URL('../../resources/js/workflows.js', import.meta.url), 'utf8');
const response = {
    ok: true,
    json: async () => ({catalog: {actions: {}}, inspector: {schemas: {}}, templates: 'cards', library: 'menu'}),
};

function editor() {
    const requests = [], visits = [], listeners = {};
    const window = {Livewire: {navigate: url => visits.push(url)}};
    const document = {
        addEventListener(name, callback) { listeners[name] = callback; },
        createElement(tag) {
            assert.equal(tag, 'template');
            return {content: {querySelectorAll: () => [{}]}};
        },
    };
    const fetch = (url, options) => new Promise((resolve, reject) => requests.push({url, options, resolve, reject}));
    const load = runInNewContext(script + '\nloadWorkflowAssets', {window, document, fetch});
    return {window, document, requests, visits, listeners, load};
}

test('a click during list preload and later visits all reuse the same request and parsed templates', async () => {
    const {window, requests, load} = editor();
    window.preloadWorkflowEditor('/shared');
    const first = load('/shared');
    assert.equal(requests.length, 1);
    assert.equal(requests[0].options.credentials, 'same-origin');
    assert.equal(first, load('/shared'));
    requests[0].resolve(response);
    const assets = await first;
    assert.equal(assets.cards.length, 1);
    assert.equal(await load('/shared'), assets);
    assert.equal(await load(''), null);
    assert.equal(requests.length, 1);
});

test('a failed preload can retry and a late failure cannot evict the new account', async () => {
    const {requests, load} = editor();
    const failed = load('/old');
    requests[0].resolve({ok:false});
    await assert.rejects(failed);
    const retry = load('/old');
    const active = load('/new');
    assert.deepEqual(requests.map(request => request.url), ['/old', '/old', '/new']);
    requests[2].resolve(response);
    await active;
    requests[1].reject(new Error('offline'));
    await assert.rejects(retry);
    assert.equal(load('/new'), active);
});

test('list navigation handles only plain same-list editor clicks', () => {
    const {window, visits} = editor();
    const base = 'https://example.test/panel/workflows';
    const path = base + '/2/edit';
    function click(href, changes = {}, target = '') {
        let prevented = false;
        window.visitWorkflowEditor({
            button: 0, preventDefault() { prevented = true; },
            target: {closest: () => href ? {href, target} : null}, ...changes,
        }, base);
        return prevented;
    }
    for (const change of [{metaKey:true}, {ctrlKey:true}, {button:1}, {defaultPrevented:true}]) {
        assert.equal(click(path, change), false);
    }
    assert.equal(click(path, {}, '_blank'), false);
    for (const href of [null, base, base + '/connections', 'https://other.test/2/edit']) assert.equal(click(href), false);
    assert.equal(click(path), true);
    assert.deepEqual(visits, [path]);
});

test('only an editor opened from this list and account can use the fast return', async () => {
    const {window, document, requests, listeners, visits, load} = editor();
    const base = 'https://example.test/panel/workflows';
    const edit = base + '/2/edit';
    const list = {
        dataset: {workflowAssets: '/shared', workflowList: base}, isConnected: true,
        setAttribute(name) { assert.equal(name, 'data-workflow-restore'); },
    };
    const click = {button: 0, currentTarget: {href: base}, preventDefault() {}};
    let backs = 0, swap;
    window.history = {state: {alpine: {snapshotIdx: 'editor'}}, back: () => backs++};
    window.location = {href: edit};
    window.returnToWorkflowList(click); // Deep link
    assert.deepEqual(visits, [base]);

    const shared = load('/shared');
    requests[0].resolve(response);
    await shared;
    document.querySelector = selector => selector === '[data-workflow-list]' ? list : null;
    document.querySelectorAll = () => [];
    listeners['livewire:navigate']({detail: {history: false, url: {href: edit}}});
    listeners['livewire:navigating']({detail: {onSwap: callback => swap = callback}});
    list.isConnected = false;
    document.querySelector = selector => selector === '[data-workflow-draft-catalog]' ? {dataset: {workflowAssets: '/shared'}} : null;
    swap();
    window.returnToWorkflowList({...click, metaKey: true});
    assert.equal(backs, 0);
    window.returnToWorkflowList(click);
    window.returnToWorkflowList(click);
    assert.equal(backs, 1);
    assert.deepEqual(visits, [base]);
    window.history.state.alpine.snapshotIdx = 'other';
    window.returnToWorkflowList(click);
    window.history.state.alpine.snapshotIdx = 'editor';
    const other = load('/other-account');
    requests[1].resolve(response);
    await other;
    window.returnToWorkflowList(click);
    assert.equal(backs, 1);
    assert.deepEqual(visits, [base, base, base]);
});

test('a restored list refreshes once after paint unless the user already left', () => {
    const {window} = editor();
    const timers = [];
    let refreshes = 0, restored = true;
    window.setTimeout = callback => timers.push(callback);
    const list = {
        isConnected: true,
        hasAttribute: key => key === 'data-workflow-restore' && restored,
        removeAttribute: () => restored = false,
    };
    const init = () => window.preloadWorkflowEditor('', list, {refreshWorkflowList: () => refreshes++});
    init();
    init();
    assert.equal(refreshes, 0);
    assert.equal(timers.length, 1);
    timers.shift()();
    assert.equal(refreshes, 1);
    restored = true;
    init();
    list.isConnected = false;
    timers.shift()();
    assert.equal(refreshes, 1);
});

test('the browser history snapshot excludes dynamically mounted controls', () => {
    const {window, document, listeners} = editor();
    const destroyed = [];
    window.Alpine = {mutateDom: run => run(), destroyTree: child => destroyed.push(child)};
    const mount = {children: ['field', 'picker'], replaceChildren() { this.children = []; }};
    document.querySelectorAll = () => [mount];
    listeners['livewire:navigating']();
    assert.deepEqual(destroyed, ['field', 'picker']);
    assert.deepEqual(mount.children, []);
});
