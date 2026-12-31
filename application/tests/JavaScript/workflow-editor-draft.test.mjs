import test from 'node:test';
import assert from 'node:assert/strict';
import {WorkflowEditorDraft} from '../../resources/js/workflow-editor-draft.mjs';
import {WorkflowLocalInspector} from '../../resources/js/workflow-local-inspector.mjs';
import {clone, setPath} from '../../resources/js/workflow-browser-document.mjs';

function fixture() {
    const definition = {trigger: {type: 'manual', name: 'Старт', config: []}, actions: [
        {id: 'if', name: 'Условие', type: 'control-condition', custom_key: 'keep', config: {logic: 'and', true_actions: [
            {id: 'a', name: 'Пауза', type: 'workflow_delay', config: {seconds: 1, vendor_key: 'keep'}},
        ], false_actions: [], has_false_branch: true}},
        {id: 'b', name: 'Следующий', type: 'workflow_delay', config: {seconds: '{{ $("Пауза").seconds }}'}},
    ], vendor_metadata: {secret: 'never-drop'}, canvas_areas: [{id: 'area', title: 'Этап'}]};
    const writes = [], events = [];
    const remote = {definition: clone(definition), trigger: clone(definition.trigger), workflowActions: clone(definition.actions), mountedActions: [],
        data: {name: 'Поток'}, $set(path, value, live) {assert.equal(live, false); setPath(this, path, value); writes.push(path);},
        openWorkflowInspector() {assert.fail('Unexpected server call');},
    };
    const catalog = {actions: {workflow_delay: {type: 'workflow_delay', name: 'Пауза', defaults: {seconds: 2}},
        amocrm_read: {type: 'amocrm_read', name: 'Запрос', defaults: {parameters: []}}},
        triggers: {manual: {type: 'manual', name: 'Ручной запуск', defaults: []}},
        operations: {'leads.list': {node_name: 'Получить сделки'}}, names: {}, connections: [
            {sourceId: 'trigger', sourcePort: 'output', targetId: 'action:if'},
            {sourceId: 'action:if', sourcePort: 'yes', targetId: 'action:a'},
            {sourceId: 'action:a', sourcePort: 'output', targetId: 'action:b'},
        ]};
    const draft = new WorkflowEditorDraft(remote, catalog, () => {}, (name, detail) => events.push({name, detail}));
    // Simulate live UI reads/edits without sharing the transport snapshot.
    const wire = new Proxy(draft.wire, {set(target, path, value) {
        if (['mountedActions', 'renameWorkflowNode'].includes(path)) remote[path] = value;
        else target.$set(path, value, false);
        return true;
    }});
    return {draft, wire, remote, writes, definition, events};
}
test('local editing never requests persistence and preserves nested branches and unknown keys', () => {
    const {draft, wire, definition, remote, writes} = fixture();
    draft.renameWorkflow('Переименован');
    draft.renameWorkflowNode('a', 'Ожидание');
    assert.equal(wire.workflowActions[0].config.true_actions[0].name, 'Ожидание');
    assert.equal(wire.workflowActions[1].config.seconds, '{{ $("Ожидание").seconds }}');
    assert.equal(wire.workflowActions[0].custom_key, 'keep');
    assert.deepEqual(wire.definition.vendor_metadata, definition.vendor_metadata);
    assert.deepEqual(wire.definition.canvas_areas, definition.canvas_areas);
    assert.equal('connections' in wire.definition, false, 'A rename must not convert a legacy tree');
    assert.equal(wire.data.name, 'Переименован');
    assert.equal(wire.definition.actions, wire.workflowActions);
    assert.equal(wire.definition.trigger, wire.trigger);
    assert.deepEqual(remote.definition, definition);
    assert.deepEqual(writes, []);
});

test('only an action that needs the draft receives a snapshot, and acknowledges only the edits it sent', () => {
    const {draft, remote, wire, definition, writes} = fixture();
    const canonical = {definition: clone(definition), trigger: clone(definition.trigger), workflowActions: clone(definition.actions),
        data: clone(remote.data), workflowLocalInspectorDirty: []};
    let intercept;
    remote.$interceptMessage = callback => { intercept = callback; };
    draft.attachTransport(remote);
    const send = method => {
        const message = {payload: {calls: [{method}], updates: {debugOpen: true}}, component: {canonical}};
        const body = {components: [message.payload]};
        message.request = {payload: body, options: {body: JSON.stringify(body)}};
        let success;
        intercept({message, onSuccess: callback => { success = callback; }});
        return {message, respond(server) {
            let sync;
            message.component.canonical = server;
            success?.({onSync: callback => { sync = callback; }});
            sync?.();
        }};
    };
    draft.renameWorkflow('Новый поток');
    draft.renameWorkflowNode('a', 'Ожидание');
    draft.inspectorChanged('action:a');
    wire.$set('definition.canvas_positions', {'action:b': {x: 100, y: 100}}, false);
    assert.deepEqual(send('pollWorkflowNodePreview').message.payload.updates, {debugOpen: true});
    const {message, respond} = send('save');
    const sent = message.payload.updates;
    assert.deepEqual(JSON.parse(message.request.options.body).components[0].updates, sent);
    assert.equal(sent['data.name'], 'Новый поток');
    assert.equal('data.group_name' in sent, false);
    assert.equal('folder' in sent, false);
    assert.equal(sent.workflowActions[0].config.true_actions[0].name, 'Ожидание');
    assert.deepEqual(sent.workflowLocalInspectorDirty, {'action:a': true});
    assert.deepEqual(writes, []);

    const normalized = clone(sent.definition);
    normalized.actions[0].config.true_actions[0].config.seconds = '1';
    wire.$set('definition.canvas_positions', {'action:b': {x: 130, y: 100}}, false);
    draft.inspectorChanged('action:b');
    respond({...canonical, data: {name: 'Новый поток'}, definition: normalized, workflowActions: normalized.actions});
    assert.deepEqual(wire.definition.canvas_positions, {'action:b': {x: 130, y: 100}});
    assert.equal(wire.workflowActions[0].config.true_actions[0].config.seconds, '1');
    assert.deepEqual(Object.keys(wire.workflowLocalInspectorDirty), ['action:b']);
});
test('flow save and create include the open node without applying or closing it', async () => {
    for (const method of ['save', 'create']) {
        const {draft, remote, definition, writes} = fixture();
        const local = new WorkflowLocalInspector(draft.wire, {schemas:{'action:workflow_delay':[]}});
        local.draft = draft;
        draft.flushInspector = () => local.flush();
        let intercept;
        remote.$interceptMessage = callback => { intercept = callback; };
        draft.attachTransport(remote);
        local.begin('action:a');
        local.set('seconds', 12);
        await Promise.resolve();
        local.set('seconds', 27);
        const payload = {calls:[{method}], updates:{}};
        const request = {payload:{components:[payload]}, options:{}};
        intercept({message:{payload, request, component:{canonical:remote}}, onSuccess() {}});
        const {updates} = JSON.parse(request.options.body).components[0];
        assert.equal(updates.definition.actions[0].config.true_actions[0].config.seconds, 27);
        assert.deepEqual(updates.workflowActions, updates.definition.actions);
        assert.deepEqual(updates.workflowLocalInspectorDirty, {'action:a': true});
        assert.equal(local.id, 'action:a');
        assert.deepEqual(remote.definition, definition);
        assert.deepEqual(writes, []);
    }
});

test('returning to the initial value before flow save drops the intermediate edit', async () => {
    const {draft} = fixture();
    const local = new WorkflowLocalInspector(draft.wire, {schemas:{'action:workflow_delay':[]}});
    local.draft = draft;
    local.begin('action:a');
    local.set('seconds', 12);
    await Promise.resolve();
    local.set('seconds', 1);
    local.flush();
    assert.equal(local.node().config.seconds, 1);
});

test('insertion splits the chosen edge locally without flattening existing nodes', () => {
    const {draft, wire, events} = fixture();
    wire.insertConnection = {sourceId: 'action:a', sourcePort: 'output', targetId: 'action:b'};
    const id = draft.selectActionType('workflow_delay');
    assert.equal(wire.workflowActions[0].config.true_actions[0].id, 'a');
    assert.equal(wire.workflowActions.at(-1).id, id.slice(7));
    assert.ok(wire.definition.connections.some(edge => edge.sourceId === 'action:a' && edge.targetId === id));
    assert.ok(wire.definition.connections.some(edge => edge.sourceId === id && edge.targetId === 'action:b'));
    assert.equal(wire.insertConnection, null);
    assert.equal(events.at(-1).name, 'workflow-node-inserted');
});
test('queries, triggers, copying and connecting are local and retain original IDs', () => {
    const {draft, wire} = fixture();
    const id = draft.selectReadOperation('leads.list');
    assert.equal(wire.workflowActions.at(-1).config.body_mode, 'builder');
    assert.equal(wire.workflowActions.at(-1).name, 'Получить сделки');
    draft.connectWorkflowNodes('action:b', 'output', id);
    assert.ok(wire.definition.connections.some(edge => edge.sourceId === 'action:b' && edge.targetId === id));
    assert.equal(draft.copyWorkflowNodes(['action:a', 'action:b']), true);
    const map = draft.pasteWorkflowNodes();
    assert.notEqual(map['action:a'], 'action:a');
    assert.equal(wire.workflowActions[0].config.true_actions[0].id, 'a');
    draft.beginTriggerReplace('trigger');
    assert.equal(draft.selectTriggerType('manual'), 'trigger');
    assert.equal(wire.trigger.type, 'manual');
});
test('the branch picker cannot insert a trigger, even with a stale menu selection', () => {
    const {draft, wire, events} = fixture();
    wire.insertConnection = {sourceId: 'action:if', sourcePort: 'no', targetId: null};
    assert.throws(() => draft.selectTriggerType('manual', true), /внутри ветки/);
    assert.equal(wire.definition.additional_triggers, undefined);
    draft.beginTriggerAdd();
    assert.equal(wire.insertConnection, null);
    assert.deepEqual(events.at(-1), {name: 'workflow-node-library-open', detail: {mode: 'trigger'}});
    assert.equal(draft.selectTriggerType('manual', true).startsWith('trigger:'), true);
});
test('rename remains local with an open form and still rejects duplicate names', async () => {
    const {draft, wire} = fixture();
    const before = clone(wire.definition);
    assert.throws(() => draft.renameWorkflowNode('a', 'Следующий'), /названием/);
    assert.deepEqual(wire.definition, before);
    wire.mountedActions = [{name: 'configureWorkflowAction'}];
    let calls = 0;
    wire.renameWorkflowNode = async () => {calls++; assert.fail('Opening a form must not make renaming remote');};
    assert.equal(await draft.renameWorkflowNode('a', 'Новое', true), 'Новое');
    assert.equal(calls, 0);
    assert.equal(wire.workflowActions[0].config.true_actions[0].name,'Новое');
});
test('copy is not an edit and keeps the complete document byte-for-byte unchanged', () => {
    const {draft, wire, writes} = fixture();
    const before = clone(wire.definition);
    draft.copyWorkflowNodes(['action:a']);
    assert.deepEqual(wire.definition, before);
    assert.deepEqual(writes, []);
    draft.renameWorkflowNode('a', 'Ожидание');
    assert.deepEqual(wire.trigger.config, []);
});
test('a single clipboard node can be pasted into independent canvases without copying connections or credentials', () => {
    const source = fixture();
    const destination = fixture();
    const config = source.wire.workflowActions[0].config.true_actions[0].config;
    config.credential_id = 123;
    config.bot_token = 'local-token';
    config.headers = '{"Authorization":"private header"}';
    const before = source.draft.definition();
    const text = source.draft.exportClipboard(['action:a'], {'action:a':{x:10,y:20}});
    assert.doesNotMatch(text, /credential_id|local-token|private header/);
    assert.deepEqual(source.draft.definition(), before);
    for (const canvas of [destination.draft, source.draft]) {
        const clipboard = canvas.readClipboard(text);
        assert.deepEqual(clipboard.connections, []);
        assert.deepEqual(clipboard.positions, {'action:a':{x:10,y:20}});
        const map = canvas.pasteClipboard(clipboard);
        const original = canvas.wire.workflowActions[0].config.true_actions[0];
        const pasted = canvas.wire.workflowActions.at(-1);
        assert.equal(original.id, 'a');
        assert.equal(pasted.id, map['action:a'].slice(7));
        assert.notEqual(pasted.id, 'a');
        assert.equal(pasted.config.seconds, 1);
        assert.equal(pasted.config.vendor_key, 'keep');
        assert.equal(pasted.config.headers, '{}');
        assert.equal(canvas.wire.definition.connections.some(edge => edge.targetId === map['action:a']), false);
    }
});
test('group clipboard keeps internal connections and rejects malformed or unavailable nodes', () => {
    const {draft} = fixture();
    const text = draft.exportClipboard(['action:a','action:b'], {});
    const clipboard = draft.readClipboard(text);
    const map = draft.pasteClipboard(clipboard);
    assert.ok(draft.wire.definition.connections.some(edge => edge.sourceId === map['action:a'] && edge.targetId === map['action:b']));
    assert.equal(draft.readClipboard('обычный текст'), null);
    assert.throws(() => draft.readClipboard(text.slice(0,-1)), /некорректные/);
    assert.throws(() => draft.readClipboard(text.replace('workflow_delay', 'unknown_action')), /недоступна/);
});
test('uncontrolled cycles are rejected locally without losing the valid graph', () => {
    const {draft, wire} = fixture();
    draft.connectWorkflowNodes('action:b', 'output', draft.selectActionType('workflow_delay'));
    const before = clone(wire.definition);
    assert.throws(() => draft.connectWorkflowNodes('action:b', 'output', 'action:if'), /цикл/);
    assert.deepEqual(wire.definition, before);
});
test('local loop return edits retain the same explicit-return guard as server edits', () => {
    const {draft, wire} = fixture();
    wire.workflowActions.push({id: 'loop', name: 'Цикл', type: 'workflow_loop', config: {require_return: false}});
    wire.definition.actions = clone(wire.workflowActions);
    wire.definition.connections = [{sourceId: 'action:loop', sourcePort: 'each', targetId: 'action:b'}];
    draft.connectWorkflowNodes('action:b', 'output', 'action:loop');
    assert.equal(wire.workflowActions.find(node => node.id === 'loop').config.require_return, true);
    wire.workflowActions.find(node => node.id === 'loop').config.require_return = false;
    draft.disconnectWorkflowNodes('action:b', 'output', 'action:loop');
    assert.equal(wire.workflowActions.find(node => node.id === 'loop').config.require_return, true);
    assert.equal(wire.definition.connections.some(edge => edge.targetId === 'action:loop'), false);
});

test('removing an action locally bridges its continuation and preserves unrelated node config', () => {
    const {draft,wire,events}=fixture();
    const remaining=clone(wire.workflowActions[1]);
    draft.removeWorkflowAction('a');
    assert.deepEqual(wire.workflowActions[1],remaining);
    assert.equal(wire.workflowActions[0].config.true_actions.length,0);
    assert.equal(wire.definition.connections.some(edge=>edge.sourceId==='action:a'||edge.targetId==='action:a'),false);
    assert.equal(wire.definition.connections.some(edge=>edge.sourceId==='action:if'&&edge.sourcePort==='yes'&&edge.targetId==='action:b'),true);
    assert.equal(events.at(-1).name,'workflow-connections-updated');
});

test('undoing an insertion restores its split connection and moved nodes without reverting later edits', () => {
    const {draft, wire, definition} = fixture();
    wire.definition.connections = clone(draft.catalog.connections);
    const original = clone(wire.definition.connections);
    wire.insertConnection = original.at(-1);
    wire.definition.canvas_positions = {'action:a':{x:100,y:200},'action:b':{x:300,y:200}};
    const inserted = draft.selectActionType('workflow_delay');
    const shifted = {'action:a':{x:100,y:200},'action:b':{x:570,y:200},[inserted]:{x:325,y:200}};
    draft.rememberInsertionPlacement(inserted, wire.definition.canvas_positions, shifted);
    wire.definition.canvas_positions = shifted;
    draft.renameWorkflowNode('a', 'Новое название');
    draft.connectWorkflowNodes('action:if', 'no', 'action:b');
    draft.updateWorkflowDescription('Новый текст');
    assert.equal(draft.undo(), true);
    assert.deepEqual(wire.definition.connections, [...original, {sourceId:'action:if',sourcePort:'no',targetId:'action:b'}]);
    assert.equal(wire.workflowActions.length, definition.actions.length);
    assert.equal(wire.workflowActions[0].config.true_actions[0].name, 'Новое название');
    assert.equal(wire.workflowActions[1].config.seconds, '{{ $("Новое название").seconds }}');
    assert.equal(wire.definition.description, 'Новый текст');
    assert.deepEqual(wire.definition.canvas_positions, {'action:a':{x:100,y:200},'action:b':{x:300,y:200}});
    assert.equal(draft.undo(), false);
});

test('undoing deletion restores a condition, live branch children, positions and pinned links', () => {
    const {draft, wire} = fixture();
    const original = clone(draft.catalog.connections);
    wire.definition.connections = original;
    const points = {'action:if':{x:100,y:200},'action:a':{x:300,y:200},'action:b':{x:550,y:340}};
    const key = JSON.stringify(['action:if','yes','action:a']);
    const routes = {[key]:{kind:'curve',x:160,y:240}};
    wire.definition.canvas_positions = clone(points);
    wire.definition.canvas_edge_routes = clone(routes);
    draft.removeWorkflowAction('if');
    assert.equal(wire.workflowActions.some(node => node.id === 'if'), false);
    draft.renameWorkflowNode('a', 'Новое имя');
    assert.equal(draft.undo(), true);
    assert.equal(wire.workflowActions[0].id, 'if');
    assert.equal(wire.workflowActions[0].config.true_actions[0].name, 'Новое имя');
    assert.deepEqual(wire.definition.connections, original);
    assert.deepEqual(wire.definition.canvas_positions, points);
    assert.deepEqual(wire.definition.canvas_edge_routes, routes);
});

test('undoing deletion of the primary start restores both triggers and their original connections', () => {
    const {draft, wire} = fixture();
    wire.definition.additional_triggers = [{id:'trigger:extra',type:'manual',name:'Запасной',config:[]}];
    const edges = [...draft.catalog.connections, {sourceId:'trigger:extra',sourcePort:'output',targetId:'action:if'}];
    wire.definition.connections = clone(edges);
    wire.definition.canvas_positions = {trigger:{x:100,y:200},'trigger:extra':{x:100,y:450}};
    draft.removeTriggerNode('trigger');
    assert.equal(wire.trigger.name, 'Запасной');
    draft.renameWorkflowNode('trigger', 'Бывший запасной');
    assert.equal(draft.undo(), true);
    assert.equal(wire.trigger.name, 'Старт');
    assert.equal(wire.definition.additional_triggers[0].name, 'Бывший запасной');
    assert.deepEqual(wire.definition.connections, edges);
    assert.deepEqual(wire.definition.canvas_positions, {trigger:{x:100,y:200},'trigger:extra':{x:100,y:450}});
});

test('undoing deletion of an additional start preserves the current primary start', () => {
    const {draft, wire} = fixture();
    wire.definition.additional_triggers = [{id:'trigger:extra',type:'manual',name:'Запасной',config:[]}];
    const edges = [...draft.catalog.connections, {sourceId:'trigger:extra',sourcePort:'output',targetId:'action:b'}];
    wire.definition.connections = clone(edges);
    draft.removeTriggerNode('trigger:extra');
    draft.renameWorkflowNode('trigger', 'Первый');
    assert.equal(draft.undo(), true);
    assert.equal(wire.trigger.name, 'Первый');
    assert.equal(wire.definition.additional_triggers[0].name, 'Запасной');
    assert.deepEqual(wire.definition.connections, edges);
});

test('replacing a trigger updates references to its unique label and keeps literal text', () => {
    for (const start of ['trigger', 'trigger:secondary']) {
        const {draft, wire} = fixture();
        wire.definition.additional_triggers = [{id:'trigger:secondary',type:'manual',name:'Повторно',config:{}}];
        const original = start === 'trigger' ? 'Старт' : 'Повторно';
        draft.catalog.triggers.schedule = {type:'schedule',name:'Пауза',defaults:{rules:[]}};
        wire.workflowActions[1].config.seconds = '{{ $("' + original + '").seconds }}';
        wire.workflowActions[1].config.literal = original;
        draft.beginTriggerReplace(start);
        draft.selectTriggerType('schedule');
        assert.equal(draft.model().node(start).name,'Пауза (2)');
        assert.equal(wire.workflowActions[1].config.seconds,'{{ $("Пауза (2)").seconds }}');
        assert.equal(wire.workflowActions[1].config.literal,original);
    }
});

test('choosing the same trigger again does not reset the schedule or custom name', () => {
    const {draft, wire} = fixture();
    draft.catalog.triggers.schedule={type:'schedule',name:'По расписанию',defaults:{rules:[]}};
    wire.trigger = {type:'schedule',name:'Утро',config:{rules:[{frequency:'daily',time:'07:30'}]}};
    const original=clone(wire.trigger);
    draft.beginTriggerReplace('trigger');
    draft.selectTriggerType('schedule');
    assert.deepEqual(wire.trigger,original);
});

test('an open condition inspector cannot restore a removed child or lose an undone child', () => {
    const {draft, wire} = fixture();
    const local = new WorkflowLocalInspector(draft.wire, {schemas:{'action:control-condition':[]}});
    local.draft = draft;
    local.begin('action:if');
    draft.removeWorkflowAction('a');
    local.synchronize();
    local.set('logic','or');
    local.flush();
    assert.deepEqual(wire.workflowActions[0].config.true_actions,[]);
    assert.equal(draft.undo(),true);
    draft.renameWorkflowNode('a','Уже новое имя');
    local.synchronize();
    local.set('logic','and');
    local.flush();
    assert.equal(wire.workflowActions[0].config.true_actions[0].name,'Уже новое имя');
});

test('deleting a step before a branch merge preserves the other branch and can be undone', () => {
    const {draft,wire}=fixture();
    const original=[...draft.catalog.connections,{sourceId:'action:if',sourcePort:'no',targetId:'action:b'}];
    wire.definition.connections=clone(original);
    draft.removeWorkflowAction('a');
    assert.deepEqual(wire.definition.connections,[original[0],original[3]]);
    assert.equal(draft.undo(),true);
    assert.deepEqual(wire.definition.connections,original);
});

test('the open palette cannot resurrect a connection deleted before inserting a node',()=>{
    const {draft,wire}=fixture();
    wire.insertConnection = draft.catalog.connections.at(-1);
    draft.disconnectWorkflowNodes('action:a','output','action:b');
    const unchanged = draft.definition();
    assert.throws(()=>draft.selectActionType('workflow_delay'),/связь уже удалена/);
    assert.deepEqual(draft.definition(),unchanged);
});

test('undo of deletion keeps references in the restored node in sync with later renames',()=>{
    const {draft,wire}=fixture();
    draft.removeWorkflowAction('b');
    draft.renameWorkflowNode('a','Новая пауза');
    assert.equal(draft.undo(),true);
    assert.equal(wire.workflowActions[1].config.seconds,'{{ $("Новая пауза").seconds }}');
});

test('an open loop keeps its explicit return guard after connecting and editing another field',()=>{
    const {draft,wire}=fixture();
    wire.workflowActions.push({id:'loop',type:'workflow_loop',name:'Цикл',config:{require_return:false}});
    wire.definition.connections=[{sourceId:'action:loop',sourcePort:'each',targetId:'action:b'}];
    const local = new WorkflowLocalInspector(draft.wire,{schemas:{'action:workflow_loop':[]}});
    local.draft = draft;
    local.begin('action:loop');
    draft.connectWorkflowNodes('action:b','output','action:loop');
    local.synchronize();
    local.set('mode','all');
    local.flush();
    assert.equal(wire.workflowActions.at(-1).config.require_return,true);
});

test('the draft and inline name field count the same Unicode characters',()=>{
    const {draft}=fixture();
    const label='🧩'.repeat(100);
    assert.equal(draft.renameWorkflowNode('a',label),label);
    assert.throws(()=>draft.renameWorkflowNode('a',label+'a'),/100/);
});
