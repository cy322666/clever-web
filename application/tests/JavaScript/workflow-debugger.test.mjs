import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {runInNewContext} from 'node:vm';

function fixture(settings, replay = false) {
    const events = [], window = {addEventListener() {}, dispatchEvent: event => events.push(event)};
    runInNewContext(readFileSync(new URL('../../resources/js/workflows.js', import.meta.url), 'utf8'), {
        window, document: {addEventListener() {}, querySelector: () => null},
        CustomEvent: class {constructor(type, props) {this.type = type; Object.assign(this, props);}},
    });
    const panel = window.workflowDebugPanel(settings, replay);
    panel.$wire = {$id:'flow',debugOpen:true,debugState:{status:'ready',results:[],next_id:'a'},workflowActions:[{id:'a',name:'Проверка'},{id:'loop',name:'Каждый заказ'}]};
    panel.$watch = () => {};
    panel.initDebugPanel();
    return {panel, events, window};
}

test('clicking a replay node opens its snapshot popover without replacing its output', () => {
    const {panel, events} = fixture({a: {limit: 50}}, true);
    panel.$wire.debugState.status = 'historical';
    panel.$wire.debugState.results = [{id:'a',display_output:{count:7}}];
    panel.$refs = {replayInspector: {}};
    panel.$nextTick = callback => callback();
    panel.queueReplaySettingsPosition = () => {};
    let settings;
    panel.renderReplaySettings = () => { settings = panel.debugHistoricalSettings(); };
    const card = {closest: () => null};
    panel.inspectReplayNode('a', {querySelector: () => card});
    assert.equal(panel.replaySettingsOpen, true);
    assert.equal(panel.replayAnchor, card);
    assert.equal(panel.debugOutputValue().count, 7);
    assert.equal(settings.limit, 50);
    assert.equal(panel.debugHistoricalSettings().limit, 50);
    assert.equal(panel.debugSettingsAvailable(), false);
    assert.ok(!events.some(event => event.type === 'workflow-debug-settings' && event.detail.open));
    panel.setDebugTab('settings');
    assert.equal(panel.debugTab, 'output');
    panel.closeReplaySettings();
    assert.equal(panel.replaySettingsOpen, false);
    assert.equal(panel.debugOutputValue().count, 7);
});

test('switching the replay attempt refreshes the substitutions shown by the popover', () => {
    const {panel} = fixture({}, true);
    panel.$wire.debugState.status = 'historical';
    panel.$wire.debugState.results = [
        {id: 'a', replay_substitutions: {id: 0}},
        {id: 'a', replay_substitutions: {id: 42}},
    ];
    panel.$refs = {replayInspector: {}};
    panel.$nextTick = callback => callback();
    panel.queueReplaySettingsPosition = () => {};
    const rendered = [];
    panel.renderReplaySettings = () => rendered.push(panel.debugCurrent().replay_substitutions.id);
    panel.inspectReplayNode('a', {querySelector: () => ({closest: () => null})});
    panel.selectDebugResult(0);
    assert.deepEqual(rendered, [42, 0]);
    assert.equal(panel.replaySettingsOpen, true);
});

test('only the most recently clicked expression shows a substitution window', () => {
    const {panel} = fixture({}, true);
    panel.replaySettingsOpen = true;
    panel.$nextTick = callback => callback();
    panel.queueReplaySettingsPosition = () => {};
    const field = () => ({
        isConnected: true,
        setAttribute(name, value) { this[name] = value; },
        focus() { this.focused = true; },
    });
    const first = field(), second = field();
    panel.openReplayValue(first, {path:'text', recorded:true, value:'First line\nSecond line'});
    assert.equal(first['aria-expanded'], 'true');
    const nested = {items: [{id:0, active:false}]};
    panel.openReplayValue(second, {path:'data', recorded:true, value:nested});
    assert.equal(first['aria-expanded'], 'false');
    assert.equal(second['aria-expanded'], 'true');
    assert.equal(panel.replayValue.value, nested);
    panel.escapeReplaySettings();
    assert.equal(panel.replayValue, null);
    assert.equal(panel.replaySettingsOpen, true);
    assert.equal(second.focused, true);

    panel.openReplayValue(first, {path:'text', recorded:true, value:null});
    panel.renderReplaySettings = () => assert.equal(panel.replayValue, null);
    panel.selectDebugResult(0);
    assert.equal(first['aria-expanded'], 'false');
});

test('the preview fits to the right of settings, or along the bottom of narrow canvases', () => {
    const {panel, window} = fixture({}, true);
    window.innerWidth = 1120;
    window.innerHeight = 800;
    const area = {left:0, right:1120, top:84, bottom:790};
    window.workflowInspectorPlacement = () => ({left:640, top:250, maxHeight:420, arrow:'above', offset:214});
    panel.replayAnchor = {
        closest: () => ({getBoundingClientRect: () => area}), isConnected: true,
        getBoundingClientRect: () => ({}), querySelector: () => null,
    };
    panel.$refs = {replayInspector: {querySelector: () => ({scrollHeight:400})}};
    panel.replayValue = {path:'id'};
    panel.positionReplaySettings();
    const px = value => parseFloat(value);
    assert.equal(px(panel.replayValuePosition.left), px(panel.replaySettingsPosition.left) + px(panel.replaySettingsPosition.width) + 12);
    assert.ok(px(panel.replayValuePosition.left) + px(panel.replayValuePosition.width) <= area.right - 10);
    window.innerWidth = area.right = 390;
    panel.positionReplaySettings();
    assert.equal(panel.replayValuePosition.bottom, '20px');
    assert.equal(panel.replayValuePosition.right, '10px');
    assert.equal(panel.replayValuePosition.width, '370px');
});

test('an amoCRM start opens its recorded webhook body instead of a settings form', () => {
    const {panel} = fixture({}, true);
    panel.$wire.debugState = {
        status: 'historical', results: [], start_node_id: 'trigger:amo',
        replay_webhook_bodies: {'trigger:other': null, 'trigger:amo': {leads: {status: [{id: 77}]}}},
    };
    panel.$refs = {replayInspector: {}};
    panel.$nextTick = callback => callback();
    panel.queueReplaySettingsPosition = () => {};
    panel.renderReplaySettings = () => assert.fail('Webhook data should replace the settings form');
    const wrapper = {querySelector: () => ({closest: () => null})};
    panel.inspectReplayNode('trigger:amo', wrapper);
    assert.equal(panel.replayShowsWebhookBody(), true);
    assert.equal(panel.replayWebhookBody().leads.status[0].id, 77);
    assert.equal(panel.replayActiveStart(), true);
    panel.inspectReplayNode('trigger:other', wrapper);
    assert.equal(panel.replayShowsWebhookBody(), true);
    assert.equal(panel.replayWebhookBody(), null);
    assert.equal(panel.replayActiveStart(), false);
    panel.selectDebugNode('a');
    assert.equal(panel.replayShowsWebhookBody(), false);
});

test('old executions without saved settings expose data without opening an editable form', () => {
    const {panel, events} = fixture();
    panel.$wire.replayRecordedOnly = true;
    panel.selectDebugNode('a');
    panel.setDebugTab('settings');
    assert.equal(panel.debugSettingsAvailable(), false);
    assert.equal(events.filter(event => event.type === 'workflow-debug-settings').at(-1).detail.open, false);
});

test('local node and occurrence selection shows the latest pass then moves through recorded passes', () => {
    const {panel} = fixture();
    panel.$wire.debugState.results = [{id:'a',display_output:{passed:true},iteration:[{node:'loop',index:0}]},{id:'other'},{id:'a',display_output:{passed:false},iteration:[{node:'loop',index:2}]}];
    panel.selectDebugNode('a');
    assert.equal(panel.selectedIndex,2);
    assert.equal(panel.debugOutputValue().passed,false);
    panel.moveDebugOccurrence(-1);
    assert.equal(panel.selectedIndex,0);
    assert.match(panel.debugOccurrenceLabel(panel.debugCurrent(),0),/Каждый заказ: 1/);
    panel.updateDebugSelection();
    assert.equal(panel.selectedIndex,0,'new results must not steal an inspected pass');
    panel.selectDebugNode('loop');
    assert.equal(panel.selectedIndex,-1);
    assert.equal(panel.debugOccurrences().length,0);
});

test('opening and closing loaded debug data is local and does not call the backend',async()=>{
    const {panel}=fixture(),writes=[];
    panel.$wire.openWorkflowDebugger=()=>assert.fail('Opening loaded data is not an RPC');
    panel.$wire.closeWorkflowDebugger=()=>assert.fail('Closing loaded data is not an RPC');
    panel.$wire.$set=(key,value,live)=>{assert.equal(live,false);panel.$wire[key]=value;writes.push(key);};
    panel.openDebug();assert.equal(panel.$wire.debugOpen,true);
    await panel.closeDebug();assert.equal(panel.$wire.debugOpen,false);
    assert.deepEqual(writes,['debugOpen','debugOpen']);
});

test('debug input and output never fall back to internal node settings', () => {
    const {panel} = fixture();
    panel.$wire.debugState.results = [{id:'a',input:{logic:'and',conditions:[{left:null}]},resolved_input:{logic:'and'},output:{condition_results:[]}}];
    panel.selectDebugNode('a');
    assert.match(panel.debugInputValue().message,/не записаны/);
    assert.match(panel.debugOutputValue().message,/не записаны/);
    panel.$wire.debugState.results[0].display_input = {count:0,items:[]};
    panel.$wire.debugState.results[0].display_output = false;
    assert.equal(panel.debugInputValue().count,0);
    assert.equal(panel.debugOutputValue(),false);
    assert.equal(panel.debugOutputEmpty(),false);
    panel.$wire.debugState.results[0].display_output = [];
    assert.equal(panel.debugOutputEmpty(),true);
});

test('single step serializes requests and returns to a paused ready state', async () => {
    const {panel} = fixture(); let release, calls = 0;
    panel.$wire.nextWorkflowDebugStep = async () => {calls++; await new Promise(resolve => release=resolve); panel.$wire.debugState.results.push({id:'a',status:'completed'}); return true;};
    const pending = panel.nextDebug();
    assert.equal(panel.busy,true);
    await panel.nextDebug(); assert.equal(calls,1);
    release(); await pending;
    assert.equal(panel.busy,false); assert.equal(panel.debugRunLabel(),'Пауза'); assert.equal(panel.selectedIndex,0);
});

test('pause waits for the in-flight action and never starts the following step', async () => {
    const {panel} = fixture(); let release, calls=0;
    panel.$wire.nextWorkflowDebugStep = async () => {calls++; await new Promise(resolve => release=resolve); return true;};
    const pending = panel.runDebug();
    panel.playing=false;
    assert.match(panel.debugRunLabel(),/Ожидаем/);
    await panel.closeDebug(); assert.equal(panel.$wire.debugOpen,true);
    release(); await pending;
    assert.equal(calls,1); assert.equal(panel.busy,false); assert.equal(panel.playing,false);
});

test('completion stops auto execution and network failures do not retry real actions', async () => {
    const {panel} = fixture(); let calls=0;
    panel.$wire.nextWorkflowDebugStep=async()=>{calls++;panel.$wire.debugState.status='completed';return false;};
    await panel.runDebug(); assert.equal(calls,1); assert.equal(panel.debugRunLabel(),'Завершено');
    panel.$wire.debugState.status='ready';
    panel.$wire.nextWorkflowDebugStep=async()=>{calls++;throw Error('offline');};
    await panel.runDebug(); await panel.nextDebug(); await panel.runDebug();
    assert.equal(calls,2); assert.equal(panel.busy,false); assert.match(panel.debugError,/мог выполниться/);
});

test('validation does not run steps; historical and stale sessions cannot continue', async () => {
    const {panel} = fixture();
    panel.$wire.startWorkflowDebug=async()=>false;
    panel.$wire.nextWorkflowDebugStep=()=>assert.fail('must not run');
    await panel.startDebug(true); assert.match(panel.debugError,/Запуск не начат/);
    panel.debugError='';
    for (const status of ['historical','stale','expired','failed']) {panel.$wire.debugState.status=status;await panel.runDebug();await panel.nextDebug();}
});

test('settings mount the existing form inside the debug tab without closing history', async () => {
    const {panel,events}=fixture();
    panel.$wire.debugState.results=[{id:'a',output:{count:1}}];panel.selectDebugNode('a');
    panel.$wire.closeWorkflowDebugger=()=>assert.fail('Settings must keep the debugger open');
    await panel.openDebugSettings();
    const opened=events.find(event=>event.type==='workflow-debug-settings' && event.detail.open);
    assert.equal(opened.detail.nodeId,'action:a');
    assert.equal(opened.detail.slotId,'workflow-debug-settings-flow');
    assert.equal(panel.debugTab,'settings');
    assert.equal(panel.$wire.debugOpen,true);
    assert.equal(panel.debugResults().length,1);
});

test('the debugger hides Input in history and keeps a compact history dropdown', () => {
    const css=readFileSync(new URL('../../resources/css/workflow-debugger.css',import.meta.url),'utf8');
    assert.match(css,/\.workflow-debug-ui\[hidden\] \{ display: none !important;/);
    assert.match(css,/\.workflow-inspector\[data-debug-embedded\]/);
    const view=readFileSync(new URL('../../resources/views/vendor/filament-workflows/components/workflow-builder.blade.php',import.meta.url),'utf8');
    assert.doesNotMatch(view,/@include\('filament.workflow-builder.workflow-debug-(trail|toolbar)/);
    assert.doesNotMatch(css,/workflow-debug-toolbar/);
    const panel=readFileSync(new URL('../../resources/views/filament/workflow-builder/workflow-debugger.blade.php',import.meta.url),'utf8');
    const history=readFileSync(new URL('../../resources/views/filament/workflow-builder/workflow-history-picker.blade.php',import.meta.url),'utf8');
    assert.match(history,/<details x-ref="debugHistory"/);
    assert.match(view,/workflow-debug-history--toolbar[^>]*>\s*@include\('filament\.workflow-builder\.workflow-history-picker'\)/);
    assert.match(panel,/<header class="workflow-debug-history">\s*@include\('filament\.workflow-builder\.workflow-history-picker'\)/);
    assert.match(panel,/\['settings' => 'Настройки', 'input' => 'Вход', 'output' => 'Выход'\]/);
    assert.match(panel,/@if\(\$tab === 'input'\) x-show="!debugHistoryView\(\)" x-cloak @endif/);
    assert.equal([...panel.matchAll(/x-show="!debugHistoryView\(\)" x-cloak x-on:click="moveDebugNode\(-?1\)"/g)].length, 2);
    assert.equal([...panel.matchAll(/<button type="button" aria-label="[^"]+" x-on:click="moveDebugOccurrence\(-?1\)"/g)].length, 2);
    assert.match(panel,/'framed' => true/);
    assert.match(panel, /x-show="!debugHistoryView\(\)" x-cloak>\s*<button type="button" aria-label="Предыдущая запись"/);
    assert.match(panel, /x-show="debugHistoryView\(\) && debugOccurrences\(\).length > 1" x-cloak>\s*<select aria-label="Запись выполнения"/);
    assert.match(panel, /'copyWhen' => \$isReadOnly \? 'false' : '!debugHistoryView\(\)'/);
    assert.doesNotMatch(panel,/summary'|Детали запроса|Технические события|Повторить|Таблица|Открыть настройки ноды/);
});

test('arrow keys skip Input in history and reach it in a live run', () => {
    const {panel} = fixture();
    panel.$el = {querySelector: () => null};
    panel.$nextTick = callback => callback();
    panel.setDebugTab('settings');
    panel.nextDebugTab(1);
    assert.equal(panel.debugTab, 'input');
    panel.$wire.debugState.status = 'historical';
    panel.syncDebugTabs();
    assert.equal(panel.debugTab, 'output');
    panel.nextDebugTab(1);
    assert.equal(panel.debugTab, 'settings');
    panel.nextDebugTab(1);
    assert.equal(panel.debugTab, 'output');
    panel.setDebugTab('input');
    assert.equal(panel.debugTab, 'output');
});

test('history loads detailed runs once on demand and record navigation stays local', async () => {
    const {panel}=fixture(); let calls=0;
    panel.$wire.recentDebugRuns=async includeDetails=>{
        assert.equal(includeDetails, true);
        calls++;
        return {'10':'Вчера · Выполнено','11':{label:'Сегодня · Ошибка',failed:true,duration:'1,2 с'}};
    };
    assert.equal(calls,0);
    await panel.loadDebugHistory();await panel.loadDebugHistory();assert.equal(calls,1);
    assert.equal(panel.historyOptions[0].id,11);
    assert.equal(panel.historyOptions[0].failed,true);
    assert.equal(panel.historyOptions[0].duration,'1,2 с');
    assert.equal(panel.historyOptions[1].label,'Вчера · Выполнено');
    await panel.loadDebugHistory(true);assert.equal(calls,2);
    const writes=[];
    panel.$wire.$set=(key,value,live)=>writes.push({key,value,live});
    panel.$wire.debugState.results=[{id:'a',display_output:0},{id:'a',display_output:false}];
    panel.selectDebugNode('a');panel.selectDebugResult('0');
    assert.equal(panel.debugOccurrencePosition(),0);
    assert.equal(writes.at(-1).value,0);assert.equal(writes.at(-1).live,false);
    assert.equal(calls,2);
});

test('history menu filters stay separate from the input run picker', async () => {
    const {panel} = fixture();
    const calls = [];
    panel.$wire.recentDebugRuns = async (...args) => {
        calls.push(args);
        return args.length > 1 ? {10: {label: 'Ошибка', failed: true}} : {11: {label: 'Завершён'}};
    };
    await panel.loadDebugHistory();
    panel.historyStatus = 'failed';
    panel.historyDate = '2026-11-20';
    await panel.loadDebugHistory(true, true);
    assert.deepEqual(calls, [[true], [true, 'failed', '2026-11-20']]);
    assert.equal(panel.historyMenuRuns()[0].id, 10);
    assert.equal(panel.historyOptions[0].id, 11);
    panel.historyStatus = panel.historyDate = '';
    assert.equal(panel.historyMenuRuns()[0].id, 11);
});

test('history menu shows status and date controls without a search field', () => {
    const view = readFileSync(new URL('../../resources/views/filament/workflow-builder/workflow-history-picker.blade.php', import.meta.url), 'utf8');
    const css = readFileSync(new URL('../../resources/css/workflow-debugger.css', import.meta.url), 'utf8');
    assert.doesNotMatch(view, /type="search"|historyQuery|filteredDebugHistory/);
    assert.match(view, /loadDebugHistory\(true, true\)/);
    assert.match(view, /value="failed"/);
    assert.match(view, /type="date"/);
    assert.match(view, /'is-failed': run\.failed/);
    assert.match(view, /run\.duration/);
    assert.match(css, /\.workflow-debug-history__run\.is-failed\s*\{\s*color:/);
});

test('switching history keeps the browser draft, mounted settings and selection', async () => {
    const {panel}=fixture();
    const draft={trigger:{type:'manual'},description:'Unsaved edits'}, form={data:{text:'Unsaved settings'}};
    panel.$wire.definition=draft;panel.$wire.mountedActions=[form];
    panel.setDebugTab('input');
    panel.selectDebugNode('a');panel.$refs={debugHistory:{open:true}};
    panel.$wire.inspectWorkflowDebugRun=async id=>{assert.equal(id,41);panel.$wire.debugState={status:'historical',run_id:id,results:[{id:'a',display_output:{id:41}}]};return true;};
    await panel.inspectDebugRun(41);
    assert.equal(panel.$wire.definition,draft);assert.equal(panel.$wire.mountedActions[0],form);
    assert.equal(panel.selectedDebugId,'a');assert.equal(panel.debugOutputValue().id,41);
    assert.equal(panel.debugTab,'output');
    assert.equal(panel.$refs.debugHistory.open,false);assert.equal(panel.debugHistoryLabel(),'История · #41');
});

test('a node test adds a fresh result while every recorded loop pass remains inspectable', () => {
    const {panel}=fixture();
    const history=[{id:'a',display_output:1},{id:'a',display_output:2}];
    panel.$wire.debugState={status:'historical',run_id:5,results:history};
    panel.selectDebugResult(0);
    panel.$wire.nodeRunResults={a:{id:'a',status:'completed',display_output:3}};
    panel.updateDebugSelection({preview_node_id:'a'});
    assert.equal(panel.debugResults().length,3);assert.equal(panel.debugOutputValue(),3);
    assert.equal(panel.debugTab,'output');assert.equal(panel.$wire.debugState.results,history);
    panel.moveDebugOccurrence(-1);assert.equal(panel.debugOutputValue(),2);
});

test('automatic execution preserves the pass selected by the user while explicit next follows execution', async () => {
    const {panel}=fixture();
    panel.$wire.debugState.results=[{id:'a',output:{id:1}},{id:'a',output:{id:2}}];
    panel.selectDebugResult(0);
    panel.$wire.nextWorkflowDebugStep=async()=>{panel.$wire.debugState.results.push({id:'a',output:{id:3}});panel.$wire.debugState.status='completed';return false;};
    await panel.runDebug();assert.equal(panel.selectedIndex,0);
    panel.$wire.debugState.status='ready';await panel.nextDebug();assert.equal(panel.selectedIndex,3);
});

test('inspecting earlier nodes and loop passes preserves other nodes statuses and counts', () => {
    const {panel,events}=fixture(), writes=[];
    const results=[{id:'a',status:'completed',display_count:2,display_output:{passed:false}},
        {id:'later',status:'completed',display_count:7},
        {id:'a',status:'completed',display_count:3,display_output:{passed:true}},
        {id:'failed',status:'error',display_count:0}];
    panel.$wire.$set=(key,value,live)=>writes.push({key,value,live});
    const badges=state=>Object.fromEntries(state.results.map(result=>[result.id,{status:result.status,count:result.display_count}]));
    const expected=badges({results});
    for (const status of ['historical','ready']) {
        panel.$wire.debugState={status,results,next_id:status==='ready'?'next':null};
        panel.selectDebugNode('a');panel.moveDebugOccurrence(-1);
        assert.equal(panel.debugOutputValue().passed,false,'the inspector still shows the selected pass');
        assert.deepEqual(writes.at(-1),{key:'debugSelectedResultIndex',value:0,live:false});
        const inspected={...expected,a:{status:'completed',count:2}};
        assert.deepEqual(badges(panel.debugCanvasState()),inspected);
        assert.deepEqual(badges(events.at(-1).detail.state),inspected,'canvas events must retain later successes and errors');
        assert.equal(panel.debugCanvasState().next_id,panel.$wire.debugState.next_id);
        panel.selectDebugNode('failed');
        assert.deepEqual(badges(panel.debugCanvasState()),expected);
        assert.equal(panel.$wire.debugState.results,results);
    }
});

test('inspecting an earlier record keeps a later single-node preview visible on the canvas', () => {
    const {panel}=fixture();
    panel.$wire.debugState={status:'historical',results:[{id:'a',status:'completed'},{id:'later',status:'error'}]};
    panel.$wire.nodeRunResults={later:{id:'later',status:'completed',display_count:5}};
    panel.selectDebugResult(0);
    const later=panel.debugCanvasState().results.find(result=>result.id==='later');
    assert.equal(later?.status,'completed');
    assert.equal(later?.display_count,5);
    assert.equal(panel.$wire.debugState.results[1].status,'error','saved history remains unchanged');
});

test('failed reset keeps the inspected result and does not claim an action was executed', async () => {
    const {panel}=fixture();
    panel.$wire.debugState.results=[{id:'a',output:{id:1}}];panel.selectDebugResult(0);
    panel.$wire.editWorkflowDebugInput=async()=>{throw Error('offline');};
    await panel.resetDebug();
    assert.equal(panel.selectedIndex,0);assert.equal(panel.selectedDebugId,'a');
    assert.match(panel.debugError,/Не удалось связаться/);
    assert.doesNotMatch(panel.debugError,/мог выполниться/);
});
