import test from 'node:test';
import assert from 'node:assert/strict';
import {WorkflowLocalInspector, inspectorTriggerSource, triggerReferenceRows} from '../../resources/js/workflow-local-inspector.mjs';

const shape = {id:null, status_id:null, author:{name:null}, custom_fields:[{id:null}]};
const reference = {label:'Смена статуса',shape,fields:{id:'ID сделки','author.name':'Автор'},body:{leads:{status:[shape]}}};

test('event structure renders only paths and collapses custom field example shape by default', () => {
    const rows = triggerReferenceRows(reference.body);
    assert.deepEqual(rows.map(({label,depth}) => [label,depth]), [
        ['leads',0],['status',1],['0',2],['id',3],['status_id',3],['author',3],['name',4],['custom_fields',3],
    ]);
    assert.ok(rows.every(row => !Object.hasOwn(row,'value')));
    assert.equal(rows.at(-1).expanded,false);
    assert.equal(triggerReferenceRows(reference.body, {'/leads':true}).length, 1);
});

test('tree uses picker labels for the selected trigger even before an event arrives', () => {
    const fields = {id:'ID сущности',name:'Название сущности'};
    const local = new WorkflowLocalInspector({
        trigger:{type:'digital-pipeline'},
        definition:{additional_triggers:[{id:'trigger:lead',type:'amocrm-status-lead'}]},
    },{triggerReferences:{'digital-pipeline':{body:{id:null,name:null},fields},'amocrm-status-lead':reference}});
    local.id = 'trigger';
    assert.deepEqual(local.triggerReferenceRows().map(row => [row.label,row.annotation]), Object.entries(fields));
    local.id = 'trigger:lead';
    const rows = local.triggerReferenceRows();
    assert.equal(rows.find(row => row.key === '/leads/status/0/id').annotation,'ID сделки');
    assert.equal(rows.find(row => row.label === 'name').annotation,'Автор');
    assert.equal(rows.find(row => row.label === 'custom_fields').annotation,'Поля сущности');
});

test('tree keeps array indexes out of field paths and distinguishes nested IDs and webhook groups', () => {
    const item = {id:null,pipeline_id:null,status_id:null,custom_fields:[{id:null,name:null,values:[{value:null}]}]};
    const fields = {id:'ID сделки',pipeline_id:'ID воронки',status_id:'ID этапа',custom_fields:'Пользовательские поля'};
    const rows = triggerReferenceRows({leads:{status:[item]}},{'/leads/status/0/custom_fields':false},fields,'amocrm-status-lead');
    assert.deepEqual(rows.map(row => row.annotation), [
        'Сделки','Смена этапа','','ID сделки','ID воронки','ID этапа','Поля сущности','','ID поля','Название поля',
        'Значения','','Значение поля',
    ]);
    assert.equal(fields.custom_fields,'Пользовательские поля');
    const task = triggerReferenceRows({tasks:{update:[{status:null}]}},{},{status:'Статус задачи'},'amocrm-update-task');
    assert.equal(task.at(-1).annotation,'Статус задачи');
});

test('company and contact webhooks share an envelope but keep distinct descriptions', () => {
    const body = {contacts:{add:[{id:null}]}};
    const company = triggerReferenceRows(body,{},{id:'ID компании'},'amocrm-add-company');
    const contact = triggerReferenceRows(body,{},{id:'ID контакта'},'amocrm-add-contact');
    assert.deepEqual(company.map(row => row.annotation),['Компании','Создание','','ID компании']);
    assert.deepEqual(contact.map(row => row.annotation),['Контакты','Создание','','ID контакта']);
});

test('unreceived or partial events expose stable short substitutions without invented values', () => {
    for (const input of [undefined,{id:12,author:null,other:false,token:'not exposed'}]) {
        const source = inspectorTriggerSource('trigger','Событие',reference,input);
        const fields = new Map(source.fields.map(field => [field.key,field]));
        assert.equal(fields.get('.status_id').expression, '{{ $("Событие").status_id }}');
        assert.equal(fields.get('.id').value,input?.id ?? null);
        assert.equal(fields.get('.author.name').available,false);
        assert.equal(fields.has('.token'),false);
        assert.equal(fields.get('.custom_fields').available,false);
        assert.equal(fields.get('.custom_fields').expression,'{{ $("Событие").custom_fields }}');
    }
});

test('additional connected start shapes work before a run without borrowing primary values', () => {
    const local = new WorkflowLocalInspector({
        trigger:{type:'manual'},
        definition:{additional_triggers:[{id:'trigger:event',type:'amocrm-status-lead',name:'CRM'}],connections:[{sourceId:'trigger:event',targetId:'action:next'}]},
        workflowActions:[{id:'next',type:'workflow_delay'}],
        debugState:{display_trigger_data:{id:77},start_node_id:'trigger'},
    },{sources:[],triggerReferences:{'amocrm-status-lead':reference}});
    local.id = 'action:next';
    const source = local.sources().find(item => item.id === 'trigger:event');
    assert.equal(source.fields.find(field => field.key === '.id').expression,'{{ $("CRM").id }}');
    assert.equal(source.available,false);
});

test('bulk launch user is offered by name before a run and keeps its numeric ID after launch', () => {
    const shape = {id:null,name:null,user:{id:null}};
    const reference = {shape,body:shape,fields:{id:'ID сущности',name:'Название сущности','user.id':'Кто запустил'}};
    for (const input of [undefined,{id:81,name:'Контакт',user:{id:42}}]) {
        const source = inspectorTriggerSource('trigger','Массовое действие',reference,input);
        const user = source.fields.find(field => field.key === '.user.id');
        assert.equal(user.label,'Кто запустил');
        assert.equal(user.expression,'{{ $("Массовое действие").user.id }}');
        assert.equal(user.value,input ? 42 : null);
        assert.equal(user.available,!!input);
        assert.equal(source.fields.some(field => field.key === '.initiator.id'),false);
    }
});
