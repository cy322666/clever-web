import test from 'node:test';
import assert from 'node:assert/strict';
import {clone, ports} from '../../resources/js/workflow-browser-document.mjs';
import {WorkflowEditorDraft, validateDraftGraph} from '../../resources/js/workflow-editor-draft.mjs';
import {WorkflowLocalInspector} from '../../resources/js/workflow-local-inspector.mjs';
import {conditionPicker} from '../../resources/js/workflow-condition-picker.mjs';

const field = {
    kind:'repeater', path:'conditions', minItems:1, maxItems:null, reorderable:true,
    children:[{kind:'hidden', path:'conditions.*.id'}, {kind:'select', path:'conditions.*.operator', default:'equals'}],
};
const metadata = {type:'workflow_switch', name:'Switch', defaults:{conditions:[
    {id:'case_1', label:'', left:'{{lead.status_id}}', operator:'equals', right:''},
    {id:'case_2', label:'  Продажи  ', left:'{{lead.responsible_user_id}}', operator:'equals', right:''},
]}};

function fixture() {
    const trigger = {type:'manual', name:'Старт', config:{}};
    const targets = ['a','b','c'].map(id=>({id, type:'workflow_delay', name:id, config:{seconds:10}}));
    const actions = [{id:'switch', type:metadata.type, name:metadata.name, config:clone(metadata.defaults)}, ...targets];
    const connections = [
        {sourceId:'trigger', sourcePort:'output', targetId:'action:switch'},
        ...targets.map(({id}, i)=>({sourceId:'action:switch', sourcePort:ports(metadata)[i], targetId:'action:'+id})),
    ];
    const routes = Object.fromEntries(connections.map(({sourceId,sourcePort,targetId},index)=>
        [JSON.stringify([sourceId,sourcePort,targetId]), {kind:'curve',x:220,y:index*100}]));
    const remote = {trigger,workflowActions:actions,definition:{trigger,actions,connections,canvas_edge_routes:routes}};
    const catalog = {actions:{workflow_switch:metadata,workflow_delay:{type:'workflow_delay',name:'Пауза'}},triggers:{manual:trigger}};
    const announced = [];
    const draft = new WorkflowEditorDraft(remote,catalog,undefined,name=>announced.push(name));
    const inspector = new WorkflowLocalInspector(draft.wire, {
        schemas:{'action:workflow_switch':[field]}, sources:[],
        conditionDictionaries:{
            staff:[{id:'15',name:'Саша',group_id:'57',group_name:'Продажи'}],
            pipelines:[{id:'20',name:'Розница',statuses:[{id:'142',name:'Успех'}]}],
        },
    });
    inspector.draft = draft;
    inspector.begin('action:switch');
    return {draft, inspector, announced, original:remote.definition};
}

test('Switch outlets follow rule identity through rename, reorder, creation and deletion',()=>{
    const {draft,inspector,announced,original} = fixture();
    const node = () => draft.wire.workflowActions[0];
    assert.deepEqual(ports(metadata), ['case_1','case_2','fallback']);
    assert.deepEqual(draft.switchLabels(node()), {case_1:'Ветка 1',case_2:'Продажи',fallback:'Иначе'});
    inspector.set('conditions.0.label','Входящие');
    inspector.flush();
    inspector.reorder(field,[],0,1);
    assert.deepEqual(ports(node()),['case_2','case_1','fallback']);
    assert.equal(draft.switchLabels(node()).case_1,'Входящие');
    assert.deepEqual(draft.definition().connections,original.connections);
    inspector.add(field,[]);
    const id = node().config.conditions[2].id;
    assert.match(id,/^case_[\w-]+$/);
    assert.equal(draft.switchLabels(node())[id],'Ветка 3');
    assert.equal(node().config.conditions[2].operator,'equals');
    inspector.remove(field,[],0);
    assert.deepEqual(ports(node()),['case_1',id,'fallback']);
    assert.deepEqual(draft.definition().connections,original.connections.filter(edge=>edge.sourcePort !== 'case_2'));
    assert.deepEqual(Object.keys(draft.definition().canvas_edge_routes),Object.keys(original.canvas_edge_routes).filter(key=>!key.includes('case_2')));
    assert.equal(announced.filter(name=>name==='workflow-connections-updated').length,4);
    assert.throws(()=>draft.connectWorkflowNodes('action:switch','case_2','action:b'), /Недопустимая связь/);
    draft.connectWorkflowNodes('action:switch',id,'action:b');
    validateDraftGraph(draft.model());
    inspector.cancel();
    assert.deepEqual(draft.definition(),original);
});

test('Switch picker saves isolated pipeline and department selections and clears them on a field change',()=>{
    const {draft,inspector} = fixture();
    const stage = conditionPicker(inspector,'conditions.0.right');
    const person = conditionPicker(inspector,'conditions.1.right');
    stage.sync();
    stage.toggle(stage.rows[0]);
    person.sync();
    person.toggle(person.rows[0]);
    inspector.flush();
    inspector.begin('action:switch');
    assert.deepEqual(inspector.value('conditions.0.selection'),{kind:'stage',ids:['142'],pipeline_id:'20',deal_pipeline_id:'{{ lead.pipeline_id }}'});
    assert.deepEqual(inspector.value('conditions.1.selection'),{kind:'owner',ids:[],group_ids:['57']});
    assert.equal(inspector.value('conditions.1.operator'),'in');
    inspector.set('conditions.0.left','{{lead.price}}');
    inspector.flush();
    const config = draft.wire.workflowActions[0].config;
    assert.equal(config.conditions[0].selection,undefined);
    assert.equal(config.conditions[1].selection.group_ids[0],'57');
    assert.equal(Object.hasOwn(config,'logic'),false);
});

test('Switch branches survive clipboard roundtrip, incorrect source ports are refused',()=>{
    const {draft} = fixture();
    const ids = ['action:switch','action:a','action:b','action:c'];
    const text = draft.exportClipboard(ids,{});
    const copied = draft.readClipboard(text);
    assert.throws(()=>draft.readClipboard(text.replace('"sourcePort":"case_2"','"sourcePort":"case_missing"')), /некорректные ноды/);
    const map = draft.pasteClipboard(copied);
    const edges = draft.definition().connections.filter(edge=>edge.sourceId===map['action:switch']);
    assert.deepEqual(edges.map(edge=>edge.sourcePort),['case_1','case_2','fallback']);
    assert.deepEqual(edges.map(edge=>edge.targetId),ids.slice(1).map(id=>map[id]));
    validateDraftGraph(draft.model());
});

test('undo of a deleted node cannot restore an edge from a subsequently deleted Switch outlet',()=>{
    const {draft,inspector} = fixture();
    draft.removeWorkflowAction('a');
    inspector.remove(field,[],0);
    assert.ok(draft.undo());
    assert.ok(draft.model().node('action:a'));
    assert.equal(draft.definition().connections.some(edge=>edge.sourcePort==='case_1'),false);
    assert.equal(Object.keys(draft.definition().canvas_edge_routes).some(key=>key.includes('case_1')),false);
    validateDraftGraph(draft.model());
});

test('the draft refuses ambiguous or reserved Switch rule IDs even without outgoing edges',()=>{
    const {draft} = fixture();
    const model = draft.model();
    model.value.definition.connections = [];
    for (const id of ['case_1','fallback','output','case_#']) {
        model.node('action:switch').config.conditions[1].id = id;
        assert.throws(()=>validateDraftGraph(model), /уникальный ID/);
    }
});
