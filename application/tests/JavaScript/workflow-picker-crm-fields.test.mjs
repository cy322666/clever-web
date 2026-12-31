import assert from 'node:assert/strict';
import test from 'node:test';
import {compactPickerFields} from '../../resources/js/workflow-compact-field-picker.mjs';
import {WorkflowLocalInspector, inspectorSource, installLocalInspector} from '../../resources/js/workflow-local-inspector.mjs';

function fixture(operation = 'leads.one', type = 'amocrm_read') {
    const name = 'Получить "А"';
    const wire = {
        workflowActions: [
            {id:'read', type, name, config:{operation}},
            {id:'end', type:'control-condition', name:'Условие', config:{}},
        ],
        definition:{connections:[{sourceId:'action:read', targetId:'action:end'}]},
        nodeRunResults:{},
    };
    const boot = {
        schemas:{'action:control-condition':[]},
        sources:[inspectorSource('read', name, [{id:null}], false)],
        customFields:[
            {id:969242, entity:'leads', label:'Домен'},
            {id:'99', entity:'leads', label:'Домен'},
            {id:'91', entity:'contacts', label:'Телефон'},
            {id:'92', entity:'companies', label:'ИНН'},
            {id:'93', entity:'customers', label:'Бонусы'},
        ],
    };
    const local = new WorkflowLocalInspector(wire, boot);
    local.begin('action:end');
    const picker = () => local.sources({previousOnly:true})[0];
    return {wire, boot, local, picker, base:'$(' + JSON.stringify(name) + ')'};
}

test('single CRM read exposes standard and scoped custom fields before a run without touching autocomplete', () => {
    const {picker, local, base, boot} = fixture();
    const normal = local.sources();
    const fields = compactPickerFields(picker());
    assert.equal(fields.find(f => f.label === 'Дата создания').expression, '{{ ' + base + '.created_at }}');
    assert.equal(fields.find(f => f.label === 'ID сделки').expression, '{{ ' + base + '.id }}');
    assert.deepEqual(fields.filter(f => f.customFieldId).map(f => f.customFieldId), ['969242','99']);
    assert.equal(fields.find(f => f.customFieldId === '969242').expression, '{{ ' + base + '.cf(969242) }}');
    assert.ok(fields.every(f => !f.preview && !f.expression.includes('.first()')));
    assert.deepEqual(compactPickerFields(picker(), '', true), []);
    assert.strictEqual(local.sources(), normal);
    assert.equal(normal.find(s => s.id === 'read').fields.length, 1);
    assert.equal(boot.sources[0].fields[0].type, 'array');
});

test('reads respect entity types and exclude unrelated operations and writes', () => {
    for (const [operation, key, id] of [['contacts.one','first_name','91'],['companies.one','name','92'],['customers.one','next_price','93']]) {
        const {picker} = fixture(operation);
        assert.ok(picker().fields.some(f => f.key === '.' + key));
        assert.deepEqual(picker().fields.filter(f => f.customFieldId).map(f => f.customFieldId), [id]);
    }
    for (const [operation, type] of [['leads.tags','amocrm_read'],['leads.one','http_request'],['','amocrm_create_lead']]) {
        assert.equal(fixture(operation,type).picker().fields.length, 1);
    }
});

test('picker previews read by ID from the correct recorded pass, preserve false and zero and bound long values', () => {
    const {wire, picker} = fixture();
    wire.debugSelectedResultIndex = 1;
    const result = value => ({id:'read', display_output:{id:12, price:0, custom_fields_values:[
        {id:99, values:[{value:false}, {value:0}]},
        {field_id:969242, values:[{value}]},
    ]}});
    wire.debugState = {results:[result('a'.repeat(500)), result('future')]};
    const source = picker();
    assert.equal(source.fields.find(f => f.customFieldId === '969242').value, 'a'.repeat(120));
    assert.equal(source.fields.find(f => f.customFieldId === '99').value, 'false, 0');
    assert.equal(source.fields.find(f => f.key === '.price').value, 0);
    assert.ok(source.fields.some(f => f.key === '.custom_fields_values'));
    assert.equal(source.fields.filter(f => f.key === '.id').length, 1);
    wire.debugState.results[0].output_recorded = false;
    assert.equal(picker().fields.find(f => f.customFieldId === '969242').available, false);
});

test('list selects the first record explicitly and keeps collection mode separate', () => {
    const {wire, base, picker} = fixture('leads.list');
    const id = '{{ ' + base + '.first().id }}';
    const domain = '{{ ' + base + '.first().cf(969242) }}';
    assert.ok(compactPickerFields(picker()).some(f => f.expression === id));
    const lead = value => ({id:value, custom_fields_values:[{field_id:969242,values:[{value}]}]});
    wire.nodeRunResults.read = {id:'read', display_output:[lead(42), lead(77)]};
    const fields = compactPickerFields(picker());
    assert.equal(fields.find(f => f.expression === id).value, 42);
    assert.equal(fields.find(f => f.expression === domain).value, 42);
    assert.equal(fields.find(f => f.expression === domain).detail, 'Первый в списке');
    assert.deepEqual(compactPickerFields(picker(), '', true).map(f => f.expression), ['{{ ' + base + ' }}']);
});

test('saved CRM references keep their chip and the picker receives the current expression', async t => {
    const {wire, boot, base} = fixture();
    const previous = globalThis.window;
    t.after(() => {globalThis.window = previous;});
    globalThis.window = {workflowDraftFor:()=>null, workflowValueField:()=>({})};
    const local = installLocalInspector({$wire:wire}, {...boot,selectUrl:'data:text/javascript,export default 0'}, {querySelector:()=>null});
    await local.widgetsReady;
    local.begin('action:end');
    local.controls.set('test', {field:{kind:'value',path:'left'}, indexes:[]});
    const component = local.field('test');
    component.sources = local.sources();
    component.$refs = {};
    component.state = '{{ ' + base + '.created_at }}';
    assert.equal(component.pickedExpression, 'Получить "А" · Дата создания');
    component.state = '{{ ' + base + '.cf(969242) }}';
    assert.equal(component.pickedExpression, 'Получить "А" · Домен (969242)');
    let detail;
    component.togglePickedExpression({dispatchEvent:event => {detail = event.detail;}});
    assert.equal(detail.currentExpression, component.state);
});
