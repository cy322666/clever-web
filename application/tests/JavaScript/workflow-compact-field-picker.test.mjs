import test from 'node:test';
import assert from 'node:assert/strict';
import {compactPickerFields, compactPickerGroups, compactPickerPosition, compactPickerTree, copyCompactPickerIcons, workflowCompactFieldPicker} from '../../resources/js/workflow-compact-field-picker.mjs';
import {WorkflowLocalInspector, inspectorSource} from '../../resources/js/workflow-local-inspector.mjs';

const source = {
    id: 'contact-find', name: 'Получить контакты',
    fields: [
        {label: 'name', key: '.name', expression: '{{ $("Получить контакты").name }}', available: false},
        {label: 'author', key: '.author', expression: '{{ $("Получить контакты").author }}'},
        {label: 'name', key: '.author.name', expression: '{{ $("Получить контакты").author.name }}'},
        {label: 'attachment', key: '.attachment', expression: null},
    ],
};
test('compact picker searches localized labels and nested paths without needing recorded values', () => {
    assert.deepEqual(compactPickerFields(source, 'иМя').map(item => item.key), ['.name', '.author.name']);
    assert.equal(compactPickerFields(source, 'author name')[0].expression, source.fields[2].expression);
    assert.deepEqual(compactPickerFields(source, 'attachment'), []);
});

test('compact picker keeps collections intact and uses existing first-item syntax for item paths', () => {
    const array = {
        fields: [{label:'Результат', key:'', type:'array', expression:'{{ $("Контакты") }}', item_fields:['id','author.name','bad()']}],
    };
    assert.deepEqual(compactPickerFields(array).map(item => item.expression), [
        '{{ $("Контакты") }}', '{{ $("Контакты").first().id }}', '{{ $("Контакты").first().author.name }}',
    ]);
    assert.deepEqual(compactPickerFields(array, '', true).map(item => item.expression), ['{{ $("Контакты") }}']);
});

test('field picker prefers a free side of the inspector and stays in the viewport', () => {
    const screen = {width:1280,height:720};
    assert.deepEqual(compactPickerPosition({top:470,bottom:504,right:1112},screen,{left:700,right:1128}),
        {left:360,width:332,top:272,maxHeight:440});
    assert.deepEqual(compactPickerPosition({top:200,bottom:234,right:444},screen,{left:32,right:460}),
        {left:468,width:332,top:168,maxHeight:440});
    assert.deepEqual(compactPickerPosition({top:313,bottom:347,right:560},{width:800,height:720},{left:148,right:576}),
        {left:228,width:332,top:355,maxHeight:357});
    assert.deepEqual(compactPickerPosition({top:520,bottom:554,right:304},{width:320,height:640}),
        {left:8,width:304,bottom:128,maxHeight:440});
    assert.deepEqual(compactPickerPosition({top:160,bottom:188,right:304},{width:320,height:340}),
        {left:8,width:304,top:8,maxHeight:324});
});

test('picker clones the actual canvas glyph and color for each source id', () => {
    const node = (id, name, color) => {
        const icon = {firstElementChild: {cloneNode: deep => ({name, deep})}, color};
        return {
            dataset: {workflowNodeId: id},
            querySelector(selector) {
                assert.equal(selector, ':scope > [data-workflow-node-card] > .workflow-node-card__icon');
                return icon;
            },
        };
    };
    const slot = id => ({
        dataset: {workflowPickerNodeIcon: id},
        style: {},
        replaceChildren(glyph) { this.glyph = glyph; },
    });
    const slots = ['action-id', 'trigger:amo', 'missing'].map(slot);
    const canvas = {querySelectorAll: () => [
        node('trigger:amo', 'briefcase', 'salmon'),
        node('action:action-id', 'JS', 'gold'),
    ]};
    copyCompactPickerIcons({querySelectorAll: () => slots}, canvas, icon => icon.color);
    assert.deepEqual(slots.map(({glyph, style}) => [glyph, style.color]), [
        [{name: 'JS', deep: true}, 'gold'],
        [{name: 'briefcase', deep: true}, 'salmon'],
        [undefined, undefined],
    ]);
});

test('business entity hints give IDs and names meaningful labels without guessing unrelated operations', async () => {
    const {compactPickerEntity}=await import('../../resources/js/workflow-compact-field-picker.mjs');
    assert.equal(compactPickerEntity('amocrm_get_contact'),'contact');
    assert.equal(compactPickerEntity('amocrm_create_lead'),'lead');
    assert.equal(compactPickerEntity('amocrm_read',{operation:'companies.list'}),'company');
    assert.equal(compactPickerEntity('amocrm_read',{operation:'leads.notes'}),null);
    const fields=compactPickerFields({entity:'contact',available:true,fields:[
        {label:'id',key:'.id',type:'int',value:42,expression:'{{ $("Контакт").id }}'},
        {label:'name',key:'.name',type:'string',value:'Анна',expression:'{{ $("Контакт").name }}'},
        {label:'name',key:'.author.name',type:'string',value:'Иван',expression:'{{ $("Контакт").author.name }}'},
    ]});
    assert.deepEqual(fields.map(field=>field.label),['ID контакта','Имя контакта','Имя']);
    assert.deepEqual(fields.map(field=>field.preview),['42','Анна','Иван']);
});

test('scalar fields exclude entire objects and lists while collection controls keep the original list expression', () => {
    const source={id:'contacts',name:'Контакты',entity:'contact',available:true,fields:[
        {label:'Результат',key:'',type:'array',count:2,expression:'{{ $("Контакты") }}',item_fields:['id','name','author','author.name']},
    ]};
    const fields=compactPickerFields(source,'',false,{allowStructured:false});
    assert.deepEqual(fields.map(field=>field.expression),[
        '{{ $("Контакты").first().id }}','{{ $("Контакты").first().name }}','{{ $("Контакты").first().author.name }}',
    ]);
    assert.equal(fields[0].label,'ID контакта');
    assert.ok(fields.every(field=>field.detail==='Первый в списке'));
    const collection=compactPickerFields(source,'',true);
    assert.equal(collection[0].label,'Список контактов');
    assert.equal(collection[0].preview,'2 элемента');
    assert.equal(collection[0].expression,'{{ $("Контакты") }}');
    assert.ok(!JSON.stringify(collection).includes('Весь список'));
});

test('examples keep zero, false and null distinct and never invent values for an untested step', () => {
    const sample={available:true,fields:[
        {label:'price',key:'.price',type:'int',value:0,expression:'zero'},
        {label:'success',key:'.success',type:'bool',value:false,expression:'false'},
        {label:'name',key:'.name',type:'null',value:null,expression:'null'},
        {label:'name',key:'.pending',available:false,value:null,expression:'pending'},
    ]};
    assert.deepEqual(compactPickerFields(sample).map(field=>field.preview),['0','Нет','Не заполнено','']);
    assert.equal(compactPickerFields(sample,'нет')[0].expression,'false');
    assert.equal(compactPickerFields({...sample,available:false})[0].preview,'');
});

test('grouped search covers step names, field names and example values and omits empty sources', async () => {
    const {compactPickerGroups}=await import('../../resources/js/workflow-compact-field-picker.mjs');
    const sources=[
        {id:'empty',name:'Ручной запуск',fields:[{type:'object',key:'',count:0,expression:'{{ $json }}'}]},
        {id:'contact',name:'Получить контакт',entity:'contact',available:true,fields:[{label:'name',key:'.name',value:'Анна',expression:'contact.name'}]},
        {id:'lead',name:'Получить сделку',entity:'lead',available:true,fields:[{label:'name',key:'.name',value:'Заказ',expression:'lead.name'}]},
    ];
    assert.deepEqual(compactPickerGroups(sources,'',{allowStructured:false}).map(group=>group.id),['lead','contact']);
    assert.equal(compactPickerGroups(sources,'Анна')[0].id,'contact');
    assert.equal(compactPickerGroups(sources,'сделку')[0].fields[0].label,'Название сделки');
    assert.equal(compactPickerGroups(sources,'неизвестное').length,0);
});

function pickerFixture(sources) {
    const picker = workflowCompactFieldPicker();
    picker.pickerGroups = compactPickerGroups(sources, '', {includeEmpty: true})
        .map(group => ({...group, tree: compactPickerTree(group.fields)}));
    return picker;
}

test('only one source opens and switching clears selection and technical expansions', () => {
    const picker = pickerFixture([
        inspectorSource('one', 'Первый шаг', {body: {order: 42}, params: {offset: 0}}, true),
        inspectorSource('two', 'Второй шаг', {phone: '1234'}, true),
        inspectorSource('empty', 'Пустой шаг', {}, false),
    ]);
    assert.equal(picker.pickerGroups.length, 3);
    assert.equal(picker.pickerSourceId, null);
    assert.deepEqual(picker.pickerRows, []);
    picker.togglePickerSource('one');
    assert.ok(picker.pickerRows.some(row => row.field?.preview === '42'));
    assert.ok(!picker.pickerRows.some(row => row.label === 'offset'));
    picker.togglePickerRow(picker.pickerRows.find(row => row.id === 'technical'));
    picker.togglePickerRow(picker.pickerRows.find(row => row.label === 'offset'));
    assert.equal(picker.pickerSelectedField.preview, '0');
    picker.togglePickerSource('two');
    assert.equal(picker.pickerSourceId, 'two');
    assert.equal(picker.pickerSelectedField, undefined);
    assert.deepEqual(picker.pickerRows.map(row => row.label), ['Телефон', 'Технические поля']);
    assert.equal(picker.pickerRows.at(-1).expanded, false);
    picker.togglePickerSource('one');
    assert.ok(!picker.pickerRows.some(row => row.label === 'offset'));
    picker.togglePickerSource('one');
    assert.deepEqual(picker.pickerRows, []);
});

test('opening a saved reference reveals its source and collapsed path, searching spans all sources', () => {
    const picker = workflowCompactFieldPicker();
    const lead = {...inspectorSource('lead', 'Сделка', {source:{id:123}, price:0}, true), entity:'lead'};
    const contact = inspectorSource('contact', 'Контакт', {phone:'12345'}, true);
    const expression = '{{ $("Сделка").source.id }}';
    picker.setPickerSources([lead, contact], {allowStructured:true}, expression);
    assert.equal(picker.pickerSourceId, 'lead');
    assert.ok(picker.pickerRows.some(row => row.id === expression));
    assert.equal(picker.pickerSelectedField.preview, '123');
    picker.searchPicker('телефон');
    assert.equal(picker.pickerRows[0].heading, 'Контакт');
    assert.equal(picker.pickerSelectedField.expression, '{{ $("Контакт").phone }}');
    picker.searchPicker('нет совпадений');
    assert.equal(picker.pickerRows.length, 0);
    assert.equal(picker.pickerSelectedField, undefined);
    picker.searchPicker('');
    assert.equal(picker.pickerSourceId, 'lead');
});

test('custom fields have their own tab and exact ID search prefers the value to the raw field ID', () => {
    const picker = workflowCompactFieldPicker();
    const lead = {...inspectorSource('one', 'Сделка', {id:10,custom_fields_values:[{field_id:101}]}, true), entity:'lead'};
    for (const id of ['101','102']) lead.fields.push({
        key:'.cf('+id+')', label:'Домен', customFieldId:id, value:'example.org', type:'string',
        expression:'{{ $("Сделка").cf('+id+') }}',
    });
    picker.setPickerSources([lead], {allowStructured:true}, '{{ $("Сделка").cf(102) }}');
    assert.equal(picker.pickerCustom, true);
    assert.equal(picker.pickerSelectedField.customFieldId, '102');
    assert.deepEqual(picker.pickerRows.map(row => row.field.customFieldId), ['101', '102']);
    picker.showCustomFields(false);
    assert.ok(picker.pickerRows.every(row => !row.field?.customFieldId));
    assert.equal(picker.pickerSelectedField, undefined);
    picker.searchPicker('ДОМЕН');
    assert.equal(picker.pickerRows.length, 2);
    assert.equal(picker.pickerSelectedField, undefined);
    picker.searchPicker('101');
    assert.equal(picker.pickerRows.length, 1);
    assert.equal(picker.pickerSelectedField.expression, '{{ $("Сделка").cf(101) }}');
});

test('a saved field deep in a large catalog is visible on the first page without losing other IDs', () => {
    const picker = workflowCompactFieldPicker();
    const fields = Array.from({length:500}, (_, i) => ({
        key:'.cf(' + i + ')', label:'Поле ' + i, customFieldId:String(i), expression:'{{ $("Сделка").cf(' + i + ') }}',
    }));
    picker.setPickerSources([{id:'lead', name:'Сделка', entity:'lead', fields}], {}, fields.at(-1).expression);
    assert.equal(picker.pickerSelectedField.customFieldId, '499');
    assert.ok(picker.pickerRows.slice(0, picker.pickerLimit).some(row => row.field.customFieldId === '499'));
    assert.ok(picker.pickerLimit < fields.length);
    assert.equal(new Set(picker.pickerRows.map(row => row.id)).size, fields.length);
    picker.searchPicker('432');
    assert.equal(picker.pickerSelectedField.customFieldId, '432');
});

test('field tree retains quoted keys, nested branches and first-item expressions', () => {
    const source = inspectorSource('api', 'Запрос', {body: {'account[id]': 123, items: [{id: 9}]}}, true);
    const [body] = compactPickerTree(compactPickerFields(source, '', false, {allowStructured: false}));
    assert.equal(body.label, 'Ответ');
    assert.equal(body.children[0].label, 'account[id]');
    assert.equal(body.children[0].field.preview, '123');
    const [first] = body.children[1].children;
    assert.equal(first.label, 'Первый элемент');
    assert.equal(first.children[0].field.expression, '{{ $("Запрос").body.items.first().id }}');
    assert.equal(first.children[0].field.preview, '9');
});

test('choosing a row is a preview; explicit insert submits the unchanged reference', () => {
    const picker = pickerFixture([source]);
    picker.$nextTick=callback=>callback();picker.positionCompactPicker=()=>assert.fail('Preview should not reposition the popup');
    picker.togglePickerSource(source.id);
    const writes=[];
    let focused=false;
    picker.pickerAnchor={isConnected:true, setAttribute(){}, focus(){focused=true;}};
    picker.pickerSelect=item=>writes.push(item.expression);
    picker.pickerOpen=true;
    picker.togglePickerRow(picker.pickerRows.find(row => row.field?.expression === source.fields[1].expression));
    assert.deepEqual(writes,[]);
    picker.chooseCompactField(picker.pickerSelectedField);
    assert.deepEqual(writes,[source.fields[1].expression]);
    assert.equal(picker.pickerOpen,false);
    assert.equal(focused,true);
});

test('collection-only picker and empty scalar input have honest empty results', async () => {
    const {compactPickerGroups}=await import('../../resources/js/workflow-compact-field-picker.mjs');
    const source={id:'start',name:'Ручной запуск',available:false,fields:[{key:'',type:'array',count:0,item_fields:[],expression:'{{ $json }}'}]};
    assert.deepEqual(compactPickerGroups([source],'',{allowStructured:false}),[]);
    const groups=compactPickerGroups([source],'',{collectionOnly:true});
    assert.equal(groups[0].fields[0].label,'Список элементов');
    assert.equal(groups[0].fields[0].preview,'');
});

test('recorded list fields show a bounded first-item example without exposing sensitive nested payloads', async () => {
    const {inspectorSource}=await import('../../resources/js/workflow-local-inspector.mjs');
    const source={...inspectorSource('contacts','Контакты',[{id:42,name:'Анна',active:false,balance:0,extra:{token:'never-show',city:'Калининград'}}],true),entity:'contact'};
    const fields=compactPickerFields(source,'',false,{allowStructured:false});
    assert.equal(fields.find(field=>field.key==='id').preview,'42');
    assert.equal(fields.find(field=>field.key==='active').preview,'Нет');
    assert.equal(fields.find(field=>field.key==='balance').preview,'0');
    assert.equal(fields.find(field=>field.key==='extra'),undefined);
    assert.equal(JSON.stringify(source).includes('never-show'),false);
});

test('entity type controls offer compatible type values rather than unrelated IDs or names', () => {
    const source={available:true,fields:[
        {label:'id',key:'.id',type:'int',value:42,expression:'id'},
        {label:'name',key:'.name',type:'string',value:'Анна',expression:'name'},
        {label:'entity',key:'.entity',type:'string',value:'contacts',expression:'entity'},
    ]};
    const fields=compactPickerFields(source,'',false,{allowStructured:false,target:{choices:{lead:'Сделка',contact:'Контакт'}}});
    assert.deepEqual(fields.map(field=>field.expression),['entity']);
    assert.equal(fields[0].label,'Тип сущности');
    assert.equal(fields[0].preview,'Контакт');
});

test('nodes with no compatible fields can still appear in the picker', () => {
    const empty={id:'previous',available:true,fields:[{key:'',label:'Результат',type:'null',value:null,expression:'{{ $("Шаг") }}'}]};
    assert.deepEqual(compactPickerGroups([empty],'',{allowStructured:false}),[]);
    assert.deepEqual(compactPickerGroups([empty],'',{allowStructured:false,includeEmpty:true})[0].fields,[]);
    assert.equal(compactPickerGroups([empty],'',{allowStructured:true})[0].fields[0].preview,'Не заполнено');
});

test('picker sources exclude the current node, sibling branches, and unrelated triggers', () => {
    const node = id => ({id, name: id, type: 'manual', config: {}});
    const local = new WorkflowLocalInspector({
        trigger: node('trigger'),
        workflowActions: ['before', 'current', 'other', 'after'].map(node),
        definition: {
            additional_triggers: [node('trigger:b')],
            connections: [
                {sourceId: 'trigger:b', targetId: 'action:before'},
                {sourceId: 'action:before', targetId: 'action:current'},
                {sourceId: 'action:current', targetId: 'action:after'},
                {sourceId: 'trigger', targetId: 'action:other'},
            ],
        },
    }, {sources: []});
    local.id = 'action:current';
    assert.deepEqual(local.sources({previousOnly: true}).map(source => source.id), ['trigger:b', 'before']);
    local.id = 'trigger';
    assert.deepEqual(local.sources({previousOnly: true}), []);
    local.wire.definition.connections = [];
    local.id = 'trigger:b';
    assert.deepEqual(local.sources({previousOnly: true}), []);
});
