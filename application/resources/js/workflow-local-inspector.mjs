import {clearConflictingLink, linkedEntityOptions, linkEntityType} from './workflow-entity-links.mjs';
import {compactInspectorSections, createInspectorExtras, inspectorSectionsHaveErrors} from './workflow-inspector-sections.mjs';
import {compactPickerFields, compactPickerEntity} from './workflow-compact-field-picker.mjs';
import {crmPickerSource} from './workflow-picker-crm-fields.mjs';
import {crmTypedControl, crmLiteralValue, crmStoredValue} from './workflow-crm-typed-value.mjs';
import {conditionPicker, conditionSelectionText, hasConditionFields, resetConditionSelection} from './workflow-condition-picker.mjs';
import {clone, setPath, flatActions, newSwitchCaseId, remapReferences, switchLabels} from './workflow-browser-document.mjs';

const getPath=(object,path,fallback)=>{const keys=String(path).split('.');if(keys.some(key=>['__proto__','constructor','prototype'].includes(key))) return fallback;const value=keys.reduce((value,key)=>value?.[key],object);return value===undefined?fallback:value;};
const nestedNodes=actions=>(actions||[]).flatMap(node=>[node,...nestedNodes(node.config?.true_actions),...nestedNodes(node.config?.false_actions)]);

const equal = (a, b) => JSON.stringify(a) === JSON.stringify(b);
const visibleOutput = result => result && (Object.hasOwn(result,'display_output') ? result.display_output : result.output);
const at = (path, indexes) => { let n = 0; return path.replaceAll('*', () => indexes[n++]); };
const sameChoice = (a, b) => a == null || b == null ? a == null && b == null
    : typeof a === 'object' || typeof b === 'object' ? equal(a, b) : String(a) === String(b);

const inspectorField = (fields, path) => {
    for (const field of fields || []) {
        if (field.path === path) return field;
        const nested = inspectorField(field.children, path);
        if (nested) return nested;
    }
    return null;
};

export function inspectorRule(rule, config, indexes = [], conditionOptions = () => null) {
    if (!rule || typeof rule !== 'object' || Array.isArray(rule)) return rule;
    if (rule.copyValue) return getPath(config,at(rule.copyValue,indexes));
    if (rule.conditionValues) { const options=conditionOptions(); return typeof rule.fallback==='boolean' ? options!==null : options || []; }
    if (!rule.dependency || !Array.isArray(rule.cases)) return rule;
    const value = getPath(config, at(rule.dependency, indexes));
    const branch = rule.cases.find(item => sameChoice(item.value, value));
    return inspectorRule(branch ? branch.result : rule.fallback, config, indexes, conditionOptions);
}

export class WorkflowLocalInspector {
    constructor(wire, boot) {
        this.wire = wire;
        this.boot = boot;
        this.id = null;
        this.config = {};
        this.base = {};
        this.schema = [];
        this.revision = 0;
        this.controls = new Map();
        this.sections = new Map();
        this.errors = {};
        this.updateQueued = false;
    }
    node(id = this.id, actions = this.wire.workflowActions) {
        if (id === 'trigger') return this.wire.trigger;
        if (id?.startsWith('trigger:')) return this.wire.definition.additional_triggers?.find(node => node.id === id);
        return nestedNodes(actions).find(node => String(node.id) === String(id?.replace(/^action:/, '')));
    }
    open(id) {
        this.flush();
        const node = this.node(id);
        if (!node) throw new Error('Нода не найдена.');
        this.id = id;
        if (this.panel) this.panel.error=Object.values(this.errors[id] || {}).flat().join(' ');
        this.sourceCache = null;
        this.type = node.type;
        this.removedSwitchEdges = [];
        // A manual start has no configuration, but still exposes node actions.
        this.schema = this.boot.schemas[(id.startsWith('trigger') ? 'trigger:' : 'action:') + node.type]
            ?? (id.startsWith('trigger') && node.type === 'manual' ? [] : undefined);
        if (!this.schema) throw new Error('Схема настроек не загружена. Обновите страницу.');
        this.base = clone(node.config || {});
        this.config = clone(node.config || {});
        if (Array.isArray(this.config)) this.config = {};
        if (node.type === 'schedule' && !this.config.rules) this.config = {...this.config,timezone:this.config.timezone || this.boot.timezone,rules:[Object.keys(this.config).length?clone(this.config):{frequency:'daily',time:'09:00'}]};
        this.defaults(this.schema);
        const declared=new Set();
        const collect=fields=>fields.forEach(field=>{declared.add(field.path);collect(field.children || []);});collect(this.schema);
        if (node.type.startsWith('amocrm_') && node.type !== 'amocrm_read' && declared.has('body_mode')) this.config.body_mode = 'fields';
        if (node.type.startsWith('amocrm_') && declared.has('entity_source')) {
            this.config.entity_source = 'manual';
            const fields=new Map(this.sources()[0]?.fields.map(field=>[field.key,field.value]) || []);
            const singular=value=>({leads:'lead',contacts:'contact',companies:'company',customers:'customer'}[value] || value);
            const fixed={amocrm_copy_lead:'lead',amocrm_get_contact:'contact',amocrm_update_lead_fields:'lead',amocrm_update_contact_fields:'contact',amocrm_update_company_fields:'company',amocrm_change_lead_status:'lead',amocrm_distribution_queue:'lead'}[node.type];
            let context=singular(fields.get('.entity'));
            if (!['lead','contact','company','customer','task'].includes(context)) context=['lead','contact','company','customer','task'].find(entity=>fields.get('.'+entity+'.id') != null);
            const entity=fixed || context || singular(this.config.target_entity || 'lead');
            this.config.__context_entity=entity;
            this.config.__context_entity_id=['.'+entity+'.id','.item.id','.id'].map(key=>fields.get(key)).find(value=>Number(value)>0 && Number.isInteger(Number(value))) ?? null;
            if (context && context!==entity) this.config.__context_entity_id=null;
            if (this.config.entity_source==='context' && context) this.config.target_entity=String(this.config.target_entity || '').endsWith('s') ? ({lead:'leads',contact:'contacts',company:'companies',customer:'customers'}[entity] || entity) : entity;
            if (['amocrm_update_lead_fields','amocrm_update_contact_fields','amocrm_update_company_fields'].includes(node.type)) {
                this.config.fields=(this.config.fields || []).filter(field=>{
                    if (!field.field?.startsWith('system:') || field.value==null || field.value==='') return true;
                    const path = 'standard_fields.' + field.field.slice(7);
                    if (this.value(path) == null) setPath(this.config,path,field.value);
                    return false;
                });
            }
        }
        if (node.type === 'amocrm_read') {
            if(this.config.body_mode==='json') {
                try {
                    const query=JSON.parse(this.config.json_body || '{}'), parameters=[];
                    const flatten=(items,prefix='')=>{
                        if(!items || typeof items!=='object') return false;
                        for(const [key,value] of Object.entries(items)) {
                            if(!/^[a-zA-Z0-9_]+$/.test(key)) return false;
                            const name=prefix?prefix+'['+key+']':key;
                            if(value!==null && typeof value==='object') {if(!flatten(value,name)) return false;}
                            else if(value!==null) parameters.push({name,value:typeof value==='boolean'?Number(value):value});
                        }
                        return true;
                    };
                    if(!Array.isArray(query) && flatten(query)) {this.config.body_mode='fields';this.config.parameters=parameters;delete this.config.json_body;}
                } catch { /* Keep dynamic or invalid legacy JSON editable. */ }
            }
            this.config.operation_variant = this.config.operation;
        }
        this.controls.clear();
        this.revision++;
        this.flushedConfig = clone(this.config);
        this.flushedRevision = this.revision;
        return this;
    }
    defaults(fields, indexes = []) {
        for (const field of fields) {
            const path = at(field.path, indexes);
            if (!['group','section','view'].includes(field.kind) && getPath(this.config, path) === undefined) {
                const value = inspectorRule(field.default, this.config, indexes);
                if (value !== undefined && value !== null) setPath(this.config, path, clone(value));
            }
            if (field.kind === 'repeater') {
                let rows = getPath(this.config, path);
                if (!Array.isArray(rows)) { rows = Object.values(rows || {}); setPath(this.config, path, rows); }
                while (rows.length < (field.minItems || 0)) rows.push({});
                rows.forEach((row, index) => {
                    if (this.type === 'workflow_switch' && path === 'conditions' && !row.id) row.id = newSwitchCaseId();
                    this.defaults(field.children, [...indexes,index]);
                });
            } else this.defaults(field.children || [], indexes);
        }
    }
    rule(value, indexes = []) {
        return inspectorRule(value, this.config, indexes, () => {
            const expression=this.config.conditions?.[indexes[0]]?.left;
            const match=typeof expression==='string' && expression.match(/^\s*\{\{\s*(lead|contact|company|customer)\.cf\(\s*(\d+)\s*\)\s*\}\}\s*$/);
            const entity=match && {lead:'leads',contact:'contacts',company:'companies',customer:'customers'}[match[1]];
            const field=match && this.boot.conditionFields.find(field=>String(field.id)===match[2] && field.entity===entity);
            if (!field || !['select','multiselect','radiobutton'].includes(field.type)) return null;
            let enums=field.enums;
            if(typeof enums==='string') {try{enums=JSON.parse(enums);}catch{enums=[];}}
            return Object.fromEntries(Object.values(enums||[]).map(item=>[item.value ?? item.name,item.value ?? item.name]));
        });
    }
    value(path) { return getPath(this.config, path); }
    set(path, value) {
        if (value === undefined) value = null;
        if (equal(this.value(path), value)) return;
        const previous = this.value(path);
        if (this.errors[this.id]) delete this.errors[this.id][path];
        if (this.panel) this.panel.error=Object.values(this.errors[this.id] || {}).flat().join(' ');
        setPath(this.config, path, clone(value));
        this.dependencies(path, value, previous);
        this.revision++;
        // One microtask per input event, with no HTTP or canvas reconstruction.
        if (!this.updateQueued) {
            this.updateQueued = true;
            queueMicrotask(() => { this.updateQueued = false; this.flush(); this.refresh?.(); });
        }
    }
    dependencies(path, value, previous) {
        const sibling = key => path.slice(0, path.lastIndexOf('.') + 1) + key;
        const condition = /^conditions\.(\d+)\.(left|operator|right)$/.exec(path);
        if (condition && hasConditionFields(this.type)) {
            resetConditionSelection(this.config.conditions[condition[1]], condition[2], previous);
        }
        if (path === 'operation_variant') {
            this.config.operation = value;
            this.config.body_mode = this.boot.queryOperations.includes(value) ? 'builder' : 'fields';
        }
        if (this.type === 'amocrm_read' && this.boot.queryOperations.includes(this.config.operation)
            && /^(query|filters|limit|page|sort|direction)(\.|$)/.test(path)) this.config.body_mode = 'builder';
        if (this.config.body_mode === 'builder') {
            for (const [key, item] of Object.entries({limit:50,page:1,direction:'asc'})) if (this.config[key] == null || this.config[key] === '') this.config[key] = item;
        }
        if (path === 'with_preset' && value) {
            const allowed = this.boot.withOptions[this.config.operation] || {};
            if (Object.hasOwn(allowed, value)) {
                const rows = this.config.parameters ||= [];
                const found = rows.find(row => row.name === 'with');
                if (found) found.value = [...new Set([...String(found.value || '').split(',').map(v => v.trim()).filter(Boolean), value])].join(',');
                else rows.push({name:'with',value});
            }
            this.config.with_preset = null;
            this.rebuild?.();
        }
        if (path === 'target_entity') {
            this.config.target_entity_id = null;
            if (['amocrm_link_entity','amocrm_unlink_entity'].includes(this.type)) clearConflictingLink(this.config);
            if (this.type === 'amocrm_find_entity') {
                this.config.conditions = [];
                this.config.context_key = 'found_' + value + '_' + (this.config.context_key?.match(/^found_(?:lead|contact|company|customer)_(\d+)$/)?.[1] || '1');
                this.rebuild?.();
            }
        }
        if (path === 'linked_entity' && ['amocrm_link_entity','amocrm_unlink_entity'].includes(this.type)) this.config.linked_entity_id = null;
        if (path === 'pipeline_id' || path === 'standard_fields.pipeline_id') setPath(this.config, sibling('status_id'), null);
        if (/^filters\.\d+\.field$/.test(path)) for (const [key, item] of Object.entries({operator:'eq',value:null,pipeline_id:null})) setPath(this.config, sibling(key), item);
        if (/^filters\.\d+\.pipeline_id$/.test(path)) setPath(this.config, sibling('value'), null);
    }
    cleanConfig() {
        const config = clone(this.config);
        const clean = (fields, indexes = []) => {
            for (const field of fields) {
                const path = at(field.path, indexes);
                if (field.name?.startsWith('__') || ['operation_variant','with_preset'].includes(field.name)) {
                    const parts = path.split('.'); const key = parts.pop(); const parent = parts.length ? getPath(config, parts.join('.')) : config;
                    if (parent) delete parent[key];
                }
                if (field.kind === 'repeater') (getPath(config,path) || []).forEach((_,i) => clean(field.children,[...indexes,i]));
                else clean(field.children || [],indexes);
            }
        };
        clean(this.schema);
        for(const key of ['__context_entity','__context_entity_id','__filter_item_field']) delete config[key];
        // The graph can change while this inspector is open. Its nested
        // actions and loop wiring take precedence over the opening snapshot.
        if (['condition','control-condition'].includes(this.type)) {
            const current = this.node()?.config || {};
            for (const key of ['true_actions','false_actions']) {
                if (Object.hasOwn(current,key)) config[key] = clone(current[key]);
                else delete config[key];
            }
        }
        if (this.type === 'workflow_loop' && this.node()?.config?.require_return) config.require_return = true;
        return config;
    }
    // Removing a rule disconnects only that outlet. Keep its bends until the user
    // closes the inspector so Cancel can restore it without rolling back other edits.
    updateSwitchPorts(definition, node, config) {
        const previous = switchLabels(node), next = switchLabels({config});
        if (equal(previous, next)) return false;
        if (!Array.isArray(definition.connections)) return true;
        if (Object.keys(previous).every(id => Object.hasOwn(next, id)) && !this.removedSwitchEdges.length) return true;
        const canvas = this.draft?.canvas?.();
        const routes = canvas?.edgeRoutes ?? definition.canvas_edge_routes;
        const edges = definition.connections;
        for (let index = edges.length - 1; index >= 0; index--) {
            const edge = edges[index];
            if (edge.sourceId !== this.id || !Object.hasOwn(previous, edge.sourcePort) || Object.hasOwn(next, edge.sourcePort)) continue;
            const key = JSON.stringify([this.id, edge.sourcePort, edge.targetId]);
            this.removedSwitchEdges.push({edge, index, key, route:routes?.[key]});
            edges.splice(index, 1);
            if (routes) delete routes[key];
        }
        for (let i = this.removedSwitchEdges.length - 1; i >= 0; i--) {
            const {edge, index, key, route} = this.removedSwitchEdges[i];
            if (!Object.hasOwn(next, edge.sourcePort)) continue;
            this.removedSwitchEdges.splice(i, 1);
            if (!this.node(edge.targetId, definition.actions)) continue;
            edges.splice(index, 0, edge);
            if (route && routes) routes[key] = route;
        }
        if (routes) definition.canvas_edge_routes = clone(routes);
        return true;
    }
    flush() {
        if (!this.id) return;
        // A user can edit a field and then restore its opening value before saving the flow.
        if (this.flushedRevision === this.revision || equal(this.config, this.flushedConfig)) return;
        const config = this.cleanConfig();
        const definition = clone(this.wire.definition);
        let portsChanged = false;
        if (this.id.startsWith('action:')) {
            const actions = this.draft ? definition.actions : clone(this.wire.workflowActions);
            const node = this.node(this.id, actions);
            if (!node) return;
            if (this.type === 'workflow_switch') portsChanged = this.updateSwitchPorts(definition, node, config);
            node.config = config;
            definition.actions = actions;
            if (!this.draft) this.wire.$set('workflowActions', actions, false);
        } else if (this.id === 'trigger') {
            definition.trigger = {...this.wire.trigger, config};
            if (!this.draft) this.wire.$set('trigger', definition.trigger, false);
        } else {
            const start = definition.additional_triggers?.find(node => node.id === this.id);
            if (!start) return;
            start.config = config;
        }
        this.wire.$set('definition', definition, false);
        this.flushedConfig = clone(this.config);
        this.flushedRevision = this.revision;
        if (this.draft) this.draft.inspectorChanged(this.id);
        else this.wire.$set('workflowLocalInspectorDirty', {...this.wire.workflowLocalInspectorDirty,[this.id]:true}, false);
        if (portsChanged) this.draft?.announce?.('workflow-connections-updated');
    }
    begin(id) {
        this.open(id);
        this.sections.delete(id + ':compact-advanced');
        this.sourceCache = null;
        this.names = this.referenceNames();
    }
    cancel() {
        if (!this.id) return;
        this.config = clone(this.base);
        this.revision++;
        this.flush();
    }
    add(field, indexes) {
        const path = at(field.path,indexes);
        const rows = [...(this.value(path) || [])];
        if (field.maxItems !== null && rows.length >= field.maxItems) return;
        rows.push(this.type === 'workflow_switch' && path === 'conditions' ? {id:newSwitchCaseId()} : {});
        setPath(this.config,path,rows);
        this.defaults(field.children,[...indexes,rows.length-1]);
        this.revision++; this.flush(); this.rebuild?.();
    }
    remove(field,indexes,index) {
        const path = at(field.path,indexes), rows = [...this.value(path)];
        if (rows.length <= (field.minItems || 0)) return;
        rows.splice(index,1); setPath(this.config,path,rows);
        this.revision++; this.flush(); this.rebuild?.();
    }
    reorder(field,indexes,from,to) {
        const path=at(field.path,indexes), rows=[...this.value(path)];
        if (!field.reorderable || from<0 || to<0 || from>=rows.length || to>=rows.length || from===to) return;
        rows.splice(to,0,rows.splice(from,1)[0]);setPath(this.config,path,rows);
        this.revision++;this.flush();this.rebuild?.();
    }
    sources({previousOnly = false} = {}) {
        if (!previousOnly && this.sourceCache) return this.sourceCache;
        const actions=flatActions(this.wire.workflowActions), byId=new Map(actions.map(node=>['action:'+node.id,node]));
        const edges=this.wire.definition.connections || [];
        const editingTrigger = this.id === 'trigger' || this.id?.startsWith('trigger:');
        const ancestors=new Set(), pending=[this.id];
        while(pending.length) {
            const id=pending.pop();
            for(const edge of edges.filter(edge=>edge.targetId===id)) if (!ancestors.has(edge.sourceId) && edge.sourceId!==this.id) {ancestors.add(edge.sourceId);pending.push(edge.sourceId);}
        }
        if (!edges.length && !(previousOnly && editingTrigger)) for (const node of actions) {if('action:'+node.id===this.id) break;ancestors.add('action:'+node.id);}
        const recorded=this.wire.debugState?.results || [];
        const index=this.wire.debugSelectedResultIndex;
        const results=new Map((Number.isInteger(index) ? recorded.slice(0,index) : recorded).map(result=>[result.id,result]));
        if (!Number.isInteger(index)) for (const result of Object.values(this.wire.nodeRunResults || {})) if(result?.id) results.set(result.id,result);
        const template=new Map(this.boot.sources.map(source=>[source.id,source]));
        const trigger=this.wire.debugState?.start_node_id || this.wire.debugStartNodeId || 'trigger';
        const hasDebugInput = this.wire.debugState?.display_trigger_data !== undefined;
        let input=this.wire.debugState?.display_trigger_data;
        if (input===undefined) {try{input=JSON.parse(this.wire.debugInput || '{}');}catch{input={};}}
        const sourceIds = new Set(previousOnly && (edges.length || editingTrigger) ? [] : [trigger]);
        for (const id of ancestors) if (id === 'trigger' || id.startsWith('trigger:')) sourceIds.add(id);
        const sources = [...sourceIds].map(id => {
            const start = this.node(id);
            const reference = this.boot.triggerReferences?.[start?.type];
            const fallback = template.get(id);
            const name = triggerSourceName(start, reference, fallback);
            const actual = id === trigger ? input : undefined;
            const recorded = !(id === trigger && hasDebugInput) && fallback?.trigger_type === start?.type && fallback?.available
                ? namedSource(fallback, name) : null;
            if (reference) return inspectorTriggerSource(id, name, reference, actual, recorded);
            const hasInput = actual != null && (typeof actual !== 'object' || Object.keys(actual).length > 0);
            return !hasInput && fallback ? namedSource(fallback, name) : inspectorSource(id, name, actual ?? {}, hasInput);
        });
        for (const [id,node] of byId) if (ancestors.has(id)) {
            const result=results.get(node.id), fallback=template.get(node.id);
            if (result) {
                const name = node.name || fallback?.name || node.type;
                const source = inspectorSource(node.id,name,visibleOutput(result),result.output_recorded!==false);
                sources.push(withKnownInspectorPaths(source, fallback ? namedSource(fallback,name) : null));
            }
            else if (fallback) {const source=namedSource(fallback,node.name || fallback.name);sources.push({...source,available:false,fields:source.fields.map(field=>({...field,available:false}))});}
            else sources.push(inspectorSource(node.id,node.name || node.type,{},false));
        }
        const variables={},known=new Set();
        const varFields=new Map((template.get('$vars')?.fields || []).map(field=>[field.key,field]));
        for(const node of actions.filter(node=>node.type==='workflow_set_variable' && ancestors.has('action:'+node.id))) {
            const result=results.get(node.id), output=result?.display_output ?? result?.output;
            for(const row of node.config.assignments || []) if(/^[A-Za-z][A-Za-z0-9_]{0,63}$/.test(row.name || '')) {
                const field=varFields.get('.'+row.name);
                variables[row.name]=output && Object.hasOwn(output,row.name) ? output[row.name] : !Number.isInteger(index) && field?.available ? field.value : null;
                if(output && Object.hasOwn(output,row.name) || !Number.isInteger(index) && field?.available) known.add(row.name);
            }
        }
        if(Object.keys(variables).length) {
            const source=inspectorSource('$vars','Переменные текущего прохода',variables,true);
            source.fields=source.fields.map(field=>({...field,expression:field.expression?'{{ $vars'+field.key+' }}':null,available:field.key==='' || known.has(field.key.match(/^\.([A-Za-z][A-Za-z0-9_]*)/)?.[1])}));
            sources.push(source);
        }
        const resolved = sources.map(source => {
            const node=byId.get('action:'+source.id), entity=node && compactPickerEntity(node.type,node.config);
            if (!entity) return source;
            if (!previousOnly) return {...source, entity};
            return crmPickerSource({...source, entity}, node, this.boot.customFields, visibleOutput(results.get(node.id)));
        });
        if (!previousOnly) this.sourceCache = resolved;
        return resolved;
    }
    triggerReference(id = this.id) {
        return id?.startsWith('trigger') ? this.boot.triggerReferences?.[this.node(id)?.type] : null;
    }
    triggerHasInput() {
        const start = this.wire.debugState?.start_node_id || this.wire.debugStartNodeId || 'trigger';
        const input = this.wire.debugState?.display_trigger_data;
        if (this.id === start && input !== undefined) return input != null && (typeof input !== 'object' || Object.keys(input).length > 0);
        return this.boot.sources.some(source => source.id === this.id && source.trigger_type === this.node()?.type && source.available);
    }
    triggerReferenceRows(collapsed) {
        const reference = this.triggerReference();
        if (!reference?.body) return [];
        const start = this.node();
        const name = triggerSourceName(start, reference, this.boot.sources?.find(source => source.id === this.id));
        return triggerReferenceRows(reference.body, collapsed, reference.fields, start.type, name);
    }
    output() {
        const id=this.id?.replace(/^action:/,''), preview=this.wire.nodeRunResults?.[id];
        const result=preview || (this.wire.debugState?.results || []).findLast(result=>result.id===id);
        return result ? Object.hasOwn(result,'display_output') ? result.display_output : result.output
            : {message:'Запустите ноду, чтобы увидеть результат.'};
    }
    synchronize() {
        if (!this.id) return;
        const node=this.node();
        if (!node) {this.panel?.hideInspector();this.id=null;return;}
        if(node.type!==this.type) {this.begin(this.id);this.render?.();this.renderInput?.();return;}
        const currentNames=this.referenceNames();
        const names=Object.fromEntries(Object.entries(currentNames).filter(([id,name])=>this.names?.[id] && this.names[id]!==name).map(([id,name])=>[this.names[id],name]));
        if (Object.keys(names).length) {
            this.base=remapReferences(this.base,names);
            this.config=remapReferences(this.config,names);
            this.flushedConfig=remapReferences(this.flushedConfig,names);
        }
        this.names=currentNames;
        this.sourceCache=null;
        if (this.panel) this.panel.title=node.name || this.panel.title;
        this.refresh?.();this.renderInput?.();
    }
    referenceNames() {
        return Object.fromEntries([...(this.wire.trigger?[['trigger',this.wire.trigger.name]]:[]),...(this.wire.definition.additional_triggers || []).map(node=>[node.id,node.name]),...nestedNodes(this.wire.workflowActions).map(node=>[node.id,node.name])]);
    }
}

function namedSource(source,name) {
    return {...source,name,fields:source.fields.map(field=>({...field,expression:field.expression?remapReferences(field.expression,{[source.name]:name}):null}))};
}

function triggerSourceName(start, reference, fallback) {
    return start?.name || reference?.label || fallback?.name || 'Данные запуска';
}

function sourcePath(parent, child, array) {
    if (array) return parent + '[' + child + ']';
    return parent + (/^[\p{L}_][\p{L}\p{N}_]*$/u.test(child) ? '.' + child : '[' + JSON.stringify(child) + ']');
}

function sourceExpression(name, path) {
    return '{{ $(' + JSON.stringify(name) + ')' + path + ' }}';
}

// Expressions use the normalized item consumed by WorkflowOutputView and saved scenarios.
export function inspectorTriggerSource(id, name, reference, input, recordedSource = null) {
    const hasInput = input != null && (typeof input !== 'object' || Object.keys(input).length > 0);
    const actual = hasInput ? inspectorSource(id, name, input, true)
        : recordedSource ?? inspectorSource(id, name, {}, false);
    if (actual.fields[0]?.type === 'array') return actual;
    const shape = inspectorSource(id, name, reference.shape, false);
    const actualByPath = new Map(actual.fields.map(field => [field.key, field]));
    const fields = shape.fields.map(field => {
        const recorded = actual.available ? actualByPath.get(field.key) : undefined;
        actualByPath.delete(field.key);
        const compatible = field.key === '' || field.type !== 'object' || recorded?.type === 'object';
        const current = recorded && compatible ? recorded : field;
        return {...current, label: reference.fields[field.key.slice(1)] || field.label};
    });
    // Keep known paths visible; include additional actual paths within the existing limit.
    if (actual.available) fields.push(...[...actualByPath.values()].slice(0, Math.max(0, 150 - fields.length)));
    return {...actual, fields, truncated: actual.truncated || fields.length >= 150};
}

// Retain paths known for a result when a real execution omits optional fields.
export function withKnownInspectorPaths(source, known) {
    if (!known || source.fields[0]?.type !== 'object' || known.fields[0]?.type !== 'object') return source;
    const present = new Set(source.fields.map(field => field.key));
    const missing = known.fields.filter(field => !present.has(field.key))
        .map(field => ({...field, available:false, value:null, count:null}));
    if (!missing.length) return source;
    const fields = [...source.fields, ...missing].slice(0, 150);
    return {...source, fields, truncated:source.truncated || fields.length >= 150};
}

const webhookGroups = {
    leads:'Сделки', contacts:'Контакты', customers:'Покупатели', tasks:'Задачи', talks:'Беседы',
    message:'Входящие сообщения', outgoing_message:'Исходящие сообщения', unsorted:'Неразобранное',
    chat_template_reviews:'Проверка шаблонов', add:'Создание', update:'Изменение', delete:'Удаление',
    restore:'Восстановление', status:'Смена этапа', responsible:'Смена ответственного', note:'Примечание',
};

// Supplement the picker labels for groups, nested custom fields and long descriptions.
const triggerTreeLabels = {
    user:'Пользователь', author:'Автор', recipient:'Получатель', attachment:'Вложение', result:'Результат',
    custom_fields:'Поля сущности', 'custom_fields.id':'ID поля', 'custom_fields.name':'Название поля',
    'custom_fields.values':'Значения', 'custom_fields.values.value':'Значение поля',
    entity_id:'ID сущности', entity_type:'Тип сущности', action_close:'Задача закрыта',
};

export function triggerReferenceRows(body, collapsed = {}, fields = {}, type = '', name = '') {
    const rows = [];
    const webhook = type.startsWith('amocrm-');
    // Keep the original keys for expansion and the array indexes inside a deal.
    const hiddenLevels = webhook && body.leads ? 3 : 0;
    const visit = (object, path, depth, parentField, parentPath) => {
        for (const [label, value] of Object.entries(object)) {
            const key = path + '/' + label;
            const branch = value !== null && typeof value === 'object' && Object.keys(value).length > 0;
            if (depth < hiddenLevels) {
                if (branch) visit(value, key, depth + 1, parentField, parentPath);
                continue;
            }
            const expanded = branch && !(collapsed[key] ?? (label === 'custom_fields'));
            // The catalog starts at the event item, e.g. /leads/status/0/id maps to id.
            let field = parentField;
            let annotation = '';
            if (webhook && depth < 2) {
                annotation = label === 'contacts' && type.endsWith('-company') ? 'Компании' : webhookGroups[label] ?? '';
            } else if (!Array.isArray(object)) {
                field = parentField ? parentField + '.' + label : label;
                annotation = triggerTreeLabels[field] ?? fields[field] ?? '';
            }
            // Skip the webhook envelope and its item index, but keep indexes inside the item.
            const itemPath = webhook && depth < 3 ? '' : sourcePath(parentPath, label, Array.isArray(object));
            const expression = name && itemPath ? sourceExpression(name, itemPath) : null;
            rows.push({key, label, depth: depth - hiddenLevels, branch, expanded, annotation, expression});
            if (expanded) visit(value, key, depth + 1, field, itemPath);
        }
    };
    visit(body, '', 0, '', '');
    return rows;
}

export function inspectorSource(id,name,value,available) {
    const fields=[];
    const visit=(value,key='',parent=null,depth=0,label='Результат',addressable=true)=>{
        if(fields.length>=150 || depth>6) return;
        const array=Array.isArray(value), object=value!==null && typeof value==='object';
        const type=object ? array?'array':'object' : value===null?'null':typeof value==='number' ? Number.isInteger(value)?'int':'float' : typeof value==='boolean'?'bool':typeof value;
        fields.push({path:key || 'Весь результат',key,parent,depth,label,type,available,count:object?Object.keys(value).length:null,
            value:object?null:value,expression:addressable?sourceExpression(name,key):null,
            ...(array?{item_fields:itemFields(value),item_examples:itemExamples(value)}:{}),});
        if(object && !array) for(const child in value) {
            if ((depth===0 && child==='headers') || /token|password|authorization|secret/i.test(child)) continue;
            const item=value[child];
            const path=sourcePath(key,child,array);
            visit(item,path,key,depth+1,child,addressable && !array);
        }
    };
    visit(value);
    return {id,name,fields,available,truncated:fields.length>=150};
}

function itemFields(items) {
    const fields=new Set();
    const visit=(item,prefix='',depth=0)=>{
        if (!item || Array.isArray(item) || typeof item!=='object' || depth>4 || fields.size>=100) return;
        for(const key in item) {
            if(!/^[\p{L}\p{N}_-]+$/u.test(key) || /token|password|authorization|secret/i.test(key)) continue;
            const path=prefix?prefix+'.'+key:key;fields.add(path);visit(item[key],path,depth+1);
            if(fields.size>=100) break;
        }
    };
    items.slice(0,20).forEach(item=>visit(item));return [...fields];
}

// Display-only examples from the first item. Never copy nested payloads or sensitive paths.
function itemExamples(items) {
    const examples = {};
    for (const path of itemFields(items)) {
        const value = getPath(items[0], path);
        if (value === undefined) continue;
        const structured = value !== null && typeof value === 'object';
        const type = structured ? Array.isArray(value) ? 'array' : 'object' : value === null ? 'null' : typeof value;
        examples[path] = {type, ...(structured ? {count:Object.keys(value).length} : {value:typeof value === 'string' ? value.slice(0,120) : value})};
    }
    return examples;
}

const el = (tag, className = '', text = '') => { const node = document.createElement(tag); node.className = className; node.textContent = text; return node; };
const json = value => JSON.stringify(value ?? null);

export function installReplayInspector(root, openValue) {
    const schemas = JSON.parse(root.querySelector('[data-workflow-replay-schemas]').textContent);
    const local = installLocalInspector(null, {schemas, conditionFields: []}, root, true);
    local.openReplayValue = openValue;
    return (node, saved, substitutions = {}) => {
        local.id = node?.id;
        local.type = node?.type;
        local.config = clone(saved);
        local.replaySubstitutions = substitutions;
        if (local.type === 'amocrm_read') local.config.operation_variant = local.config.operation;
        if (local.type === 'schedule' && !local.config.rules && Object.keys(saved).length) local.config.rules = [clone(saved)];
        const kind = local.id === 'trigger' || local.id?.startsWith('trigger:') ? 'trigger' : 'action';
        local.schema = schemas[kind + ':' + local.type] || [];
        if (!local.schema.length) {
            local.schema = Object.keys(saved).map(path => ({kind: 'text', path, label: path, visible: true}));
        }
        local.render();
    };
}

function hasCodeField(fields) {
    return fields.some(field => field.kind === 'code' || hasCodeField(field.children || []));
}

/** Keep the production field widgets and CSS. Only their state owner changes. */
export function installLocalInspector(panel, boot, root, readOnly = false, shared = null) {
    // Keep the schema map local: opening a SalesBot adds a schema to this draft.
    const withShared = data => shared
        ? {...shared, ...data, schemas:{...shared.schemas, ...data.schemas}}
        : data;
    boot = withShared(boot);
    const draft = readOnly ? null : window.workflowDraftFor(panel.$wire);
    const local = new WorkflowLocalInspector(readOnly ? null : draft?.wire || panel.$wire, boot);
    local.draft = draft;
    if (draft) draft.flushInspector = () => local.flush();
    local.panel = panel;
    local.root = root;
    if (!readOnly) {
        local.widgetsReady = import(/* @vite-ignore */ boot.selectUrl).then(module => local.selectFactory = module.default);
        local.prepareWidgets = async id => {
            const key = (id.startsWith('trigger') ? 'trigger:' : 'action:') + local.node(id)?.type;
            if (key === 'action:amocrm_start_salesbot' && !local.boot.schemas[key]) {
                const schema = await panel.$wire.workflowSalesBotSchema();
                local.boot.schemas[key] ??= schema;
            }
            if (!local.codeFactory && hasCodeField(local.boot.schemas[key] || [])) {
                local.codeFactory = (await import(/* @vite-ignore */ boot.codeEditorUrl)).default;
            }
            await local.widgetsReady;
        };
    }
    local.template = name => root.querySelector('[data-local-inspector-template="'+name+'"]')?.content.firstElementChild.cloneNode(true);
    const pickerMount = readOnly ? null : root.querySelector('[data-local-compact-picker-mount]');
    if (pickerMount) window.Alpine.mutateDom(() => {
        const picker = local.template('compact-picker');
        if (picker) {
            pickerMount.append(picker);
            window.Alpine.initTree(picker);
        }
    });
    local.render = () => {
        const target = root.querySelector('[data-local-inspector-fields]');
        local.conditionLogic = ['condition','control-condition'].includes(local.type) ? inspectorField(local.schema, 'logic') : null;
        window.Alpine.mutateDom(() => {
            for (const node of [...target.children]) window.Alpine.destroyTree(node);
            target.replaceChildren(); local.controls.clear();
            const schema=el('div','fi-sc fi-grid fi-sc-has-gap');grid(schema,{default:1});
            if (readOnly && !local.schema.length) schema.append(el('p', 'workflow-replay-inspector__empty', 'У этой ноды нет сохранённых параметров.'));
            const {primary, secondary} = compactInspectorSections(local.schema, local.type);
            const core = el('div', 'workflow-inspector__primary fi-sc fi-grid');
            grid(core, {default:1});
            append(primary, core, []);
            schema.append(core);
            local.extraFields = secondary;
            local.extraSettings = null;
            if (secondary.length) {
                const extras = el('div', 'fi-sc fi-grid fi-sc-has-gap');
                grid(extras, {default:1});
                append(secondary, extras, []);
                if (readOnly) schema.append(extras);
                else {
                    const sectionKey = local.id + ':compact-advanced';
                    local.extraSettings = createInspectorExtras(extras, {
                        open: Boolean(local.sections.get(sectionKey)) || inspectorSectionsHaveErrors(secondary, local.errors[local.id]),
                        onToggle: open => {
                            local.sections.set(sectionKey, open);
                            panel.queueInspectorPosition();
                            if (open && !panel.embedded && panel.placement === 'above') {
                                // Keep the toggle at the bottom, but never scroll past the first extra field.
                                const fields = extras.closest('.workflow-inspector__fields');
                                if (fields && fields.scrollHeight > fields.clientHeight) {
                                    fields.scrollTop += Math.max(0, extras.getBoundingClientRect().top - fields.getBoundingClientRect().top);
                                }
                            }
                        },
                    });
                    schema.append(local.extraSettings.element);
                }
            }
            target.append(schema);
            if (!readOnly) window.Alpine.initTree(schema);
        });
        local.refresh();
    };
    local.rebuild = () => queueMicrotask(() => local.render());
    local.renderInput = () => {
        const target=root.querySelector('[data-local-inspector-input]');
        window.Alpine.mutateDom(()=>{
            for(const node of [...target.children]) window.Alpine.destroyTree(node);
            const picker=local.template('input');target.replaceChildren(picker);window.Alpine.initTree(picker);
        });
    };
    local.refresh = () => {
        for (const [key, control] of local.controls) {
            const {field, indexes, node} = control;
            let visible = field.kind !== 'hidden' && local.rule(field.visible,indexes) && !local.rule(field.hidden,indexes);
            if (field.visibleJs) visible &&= Boolean(window.Alpine.evaluate(node, field.visibleJs,{scope:{$get:path => local.value(resolve(field.path,path,indexes))}}));
            if (field.hiddenJs) visible &&= !window.Alpine.evaluate(node, field.hiddenJs,{scope:{$get:path => local.value(resolve(field.path,path,indexes))}});
            node.hidden = !visible;
            if (control.errorNode) {
                const messages=local.errors[local.id]?.[at(field.path,indexes)] || [];
                control.errorNode.textContent=messages.join(' ');control.errorNode.hidden=!messages.length;
            }
            if (!readOnly) node.dispatchEvent(new CustomEvent('workflow-local-field-refresh',{detail:{key}}));
        }
        if (local.extraSettings?.content.hidden && inspectorSectionsHaveErrors(local.extraFields, local.errors[local.id])) local.extraSettings.setOpen(true);
    };
    function append(fields, parent, indexes) {
        for (const field of fields) {
            if (field.kind === 'hidden' || (readOnly && field.kind === 'view') || (local.conditionLogic && field.path === 'logic' && !field.betweenConditions)) continue;
            const key = field.path + ':' + indexes.join('.') + ':' + local.controls.size;
            let node;
            if (['group','section','repeater'].includes(field.kind)) {
                node = el('div',field.kind === 'section' ? 'fi-section fi-section-not-contained' : field.kind === 'repeater' ? 'fi-fo-field fi-fo-repeater' : 'fi-sc fi-grid');
                if (field.attributes?.class) node.className += ' ' + field.attributes.class;
                const content = el('div',field.kind === 'section' ? 'fi-section-content fi-sc fi-grid' : 'fi-sc fi-grid');
                grid(content,field.columns);
                if (field.kind === 'section' && field.collapsible && local.rule(field.label,indexes)) {
                    const heading = el(readOnly ? 'header' : 'button','fi-section-header');
                    const title=el('div','fi-section-header-text-ctn');title.append(el('h3','fi-section-header-heading',local.rule(field.label,indexes)));heading.append(title);
                    if (!readOnly) {
                        heading.append(local.template('collapse'));
                        const sectionKey=local.id+':'+key;
                        heading.type='button'; content.hidden=local.sections.get(sectionKey) ?? Boolean(local.rule(field.collapsed,indexes));
                        heading.setAttribute('aria-expanded',String(!content.hidden));
                        heading.addEventListener('click',()=>{content.hidden=!content.hidden;local.sections.set(sectionKey,content.hidden);heading.setAttribute('aria-expanded',String(!content.hidden));});
                    }
                    node.append(heading);
                }
                node.append(content);
                if (field.kind === 'repeater') {
                    if (!field.labelHidden) content.append(el('label','fi-fo-field-label-content',local.rule(field.label,indexes) || ''));
                    const stored = local.value(at(field.path,indexes)) || [];
                    const rows = readOnly ? Object.values(stored) : stored;
                    const keys = readOnly ? Object.keys(stored) : null;
                    rows.forEach((row,index) => {
                        if (field.path === 'conditions' && index > 0 && local.conditionLogic) {
                            const connector = el('div','workflow-condition-connector fi-sc fi-grid');
                            grid(connector,{default:1});
                            append([{...local.conditionLogic, hidden:false, visible:true, betweenConditions:true}],connector,[]);
                            content.append(connector);
                        }
                        const item = el('div','fi-fo-repeater-item fi-fo-repeater-item-has-header');
                        const header = el('div','fi-fo-repeater-item-header');
                        if (!readOnly && field.reorderable && rows.length > 1) {
                            const reorder=local.template('reorder');
                            reorder.addEventListener('dragstart',event=>{local.draggedRow={key, index};event.dataTransfer.effectAllowed='move';event.dataTransfer.setData('text/plain',String(index));event.stopPropagation();});
                            reorder.addEventListener('dragend',()=>{local.draggedRow=null;});
                            item.addEventListener('dragover',event=>{if(local.draggedRow?.key===key) event.preventDefault();});
                            item.addEventListener('drop',event=>{if(local.draggedRow?.key!==key) return;event.preventDefault();event.stopPropagation();local.reorder(field,indexes,local.draggedRow.index,index);local.draggedRow=null;});
                            const start=el('ul','fi-fo-repeater-item-header-start-actions'),handle=el('li');handle.append(reorder);start.append(handle);header.append(start);
                        }
                        if (!readOnly && rows.length > (field.minItems || 0)) {
                            const remove = local.template('remove');
                            const end=el('ul','fi-fo-repeater-item-header-end-actions'),removeItem=el('li');removeItem.append(remove);end.append(removeItem);
                            remove.addEventListener('click',()=>local.remove(field,indexes,index)); header.append(end);
                        }
                        item.classList.toggle('fi-fo-repeater-item-has-header',header.childElementCount > 0);
                        if (header.childElementCount) item.append(header);
                        const body = el('div','fi-fo-repeater-item-content fi-sc fi-grid'); grid(body,field.columns);
                        append(field.children,body,[...indexes,keys?.[index] ?? index]); item.append(body); content.append(item);
                    });
                    if (!readOnly) {
                        const add = el('button','fi-btn fi-size-sm',field.addLabel || 'Добавить'); add.type='button';
                        add.addEventListener('click',()=>local.add(field,indexes)); content.append(add);
                    }
                } else append(field.children,content,indexes);
            } else if (field.kind === 'view') {
                node = el('div'); node.innerHTML=field.html || '';
            } else if (readOnly) {
                node = replayField(field,indexes);
            } else {
                node = local.template(field.kind);
                if (!node) throw new Error('Неизвестный тип поля: '+field.kind);
                if (field.path === 'conditions.*.right' && hasConditionFields(local.type)) {
                    node.querySelector('.workflow-compact-field-control__value').prepend(local.template('condition-button'));
                    node.querySelector('.workflow-compact-field-control').after(local.template('condition-menu'));
                }
                node.setAttribute('x-data','local.field('+json(key)+')');
                if (field.kind === 'select' && (!field.native || field.searchable || field.multiple)) node.querySelector('[data-local-select]').setAttribute('x-data','local.selectField('+json(key)+')');
                if (field.kind === 'code') node.querySelector('[data-local-code]').setAttribute('x-data','local.codeField('+json(key)+')');
            }
            node.classList.add('fi-grid-col');
            for (const [breakpoint,span] of Object.entries(field.span || {default:1})) if(span) {
                node.style.setProperty('--col-span-'+breakpoint,span==='full'?'1 / -1':'span '+span+' / span '+span);
                if(breakpoint!=='default') node.classList.add(breakpoint+':fi-grid-col-span');
            }
            parent.append(node);
            let errorNode=null;
            if(!readOnly && !['group','section','view'].includes(field.kind)) {errorNode=el('p','fi-fo-field-wrp-error-message');errorNode.setAttribute('role','alert');errorNode.hidden=true;node.append(errorNode);}
            local.controls.set(key,{field,indexes,node,errorNode});
        }
    }
    function replayField(field, indexes) {
        const label = local.rule(field.label, indexes) || field.name || field.path;
        const path = at(field.path,indexes);
        const value = local.value(path);
        const options = local.rule(field.options,indexes) || {};
        const format = item => item == null ? '' : Object.hasOwn(options, String(item)) ? String(options[String(item)])
            : typeof item === 'boolean' ? (item ? 'Да' : 'Нет') : typeof item === 'object' ? JSON.stringify(item,null,2) : String(item);
        const selected = field.path === 'conditions.*.right' && hasConditionFields(local.type)
            ? conditionSelectionText(local.value(at('conditions.*.selection', indexes))) : null;
        const text = selected ?? (Array.isArray(value) && field.multiple ? value.map(format).join(', ') : format(value));
        const node = el('div','fi-fo-field');
        if (!field.labelHidden) node.append(el('span','fi-fo-field-label-content',label));
        const wrapper = el('div','fi-input-wrp');
        const multiline = ['code','textarea','headers'].includes(field.kind) || field.rows || text.includes('\n');
        if (typeof value === 'string' && /\{\{[\s\S]*?\}\}/.test(value)) {
            const button = el('button','fi-input workflow-replay-inspector__value-trigger');
            button.type = 'button';
            button.setAttribute('aria-label', 'Подставленное значение: ' + label);
            button.setAttribute('aria-haspopup','dialog');
            button.setAttribute('aria-controls', local.root.dataset.replayValuePanel);
            button.setAttribute('aria-expanded','false');
            button.append(el('span', multiline ? 'is-multiline' : '', text));
            button.addEventListener('click', () => {
                const substitutions = local.replaySubstitutions;
                local.openReplayValue(button, {path, label, recorded: Object.hasOwn(substitutions, path), value: substitutions[path]});
            });
            wrapper.append(button);node.append(wrapper);
            return node;
        }
        const select = !multiline && !Array.isArray(value) && ['select', 'buttons'].includes(field.kind);
        const input = el(multiline ? 'textarea' : select ? 'select' : 'input','fi-input');
        if (multiline) input.rows = Math.min(Math.max(text.split('\n').length, 2), 8);
        else if (select) {
            const option = el('option', '', text || '—');
            option.value = text;
            input.append(option);
        } else input.type = 'text';
        input.disabled = true;
        input.value = text;
        input.placeholder = '—';
        input.setAttribute('aria-label',label);
        wrapper.append(input);node.append(wrapper);
        return node;
    }
    if (readOnly) return local;
    local.field = key => {
        const control = local.controls.get(key), {field,indexes} = control;
        const path = at(field.path,indexes);
        const value = local.value(path) ?? null;
        const options = () => {
            const choices = local.rule(field.options,indexes) || {};
            return field.path === 'linked_entity' && ['amocrm_link_entity','amocrm_unlink_entity'].includes(local.type)
                ? linkedEntityOptions(local.value('target_entity'), choices) : choices;
        };
        const labels = () => local.rule(field.label,indexes) || '';
        let component = field.kind === 'value' ? window.workflowValueField(value,field.relativePath ? 'mountedActions.0.data.items' : null,field.collectionPath ? 'mountedActions.0.data.rules' : null)
            : field.kind === 'headers' ? window.workflowHeadersField(value)
            : {state:value};
        const originalInit = component.init;
        Object.assign(component,{
            field, path, controlKey:key, label:labels(), state:value, options:options(),
            hasOptions: Boolean(local.rule(field.hasOptions,indexes)),
            placeholder:local.rule(field.placeholder,indexes) || '',
            required:local.rule(field.required,indexes),
            helper:local.rule(field.helper,indexes) || '',
            labelHidden:field.labelHidden,
            choice:conditionPicker(local, path),
            sources:[], customFields:local.boot.customFields, crmRevision: local.revision,
            writeCrmLiteral(value) { this.state = crmStoredValue(this.crmControl?.kind, value); },
            $wire:{$get:name => local.value(name.replace(/^mountedActions\.0\.data\./,'')),$set:(name,item) => local.set(name.replace(/^mountedActions\.0\.data\./,''),item)},
            init() {
                this.sources = local.sources();
                originalInit?.call(this);
                this.choice?.sync();
                if (this.crmControl?.kind === 'boolean' && typeof value === 'boolean') this.state = value;
                this.$watch('state', state => local.set(path,state));
            },
            refreshField() {
                this.crmRevision = local.revision;
                this.choice?.sync();
                this.label=labels(); this.options=options();
                this.hasOptions=Boolean(local.rule(field.hasOptions,indexes));
                this.placeholder=local.rule(field.placeholder,indexes)||'';
                this.required=local.rule(field.required,indexes);
                this.helper=local.rule(field.helper,indexes)||'';
                this.sources=local.sources();this.customFields=local.boot.customFields;
                const next=local.value(path) ?? null;
                if (!equal(this.state,next)) {
                    this.state=clone(next);
                    if (field.kind==='value') {
                        this.mode=typeof next==='string' && next.includes('{{') ? 'expression' : 'value';
                        this.editingPickedExpression=false;
                    }
                }
                if (field.kind==='select' && (!field.native || field.searchable || field.multiple)) this.$el.querySelector('[data-local-select]')?.dispatchEvent(new CustomEvent('workflow-local-select-refresh'));
            },
        });
        Object.defineProperties(component, {
            crmControl: {enumerable:true, get() {
                void this.crmRevision;
                const dictionary = (name, pipeline) => {
                    if (!['pipeline_id','status_id','responsible_user_id'].includes(name)) return null;
                    const locate = fields => {
                        for (const candidate of fields || []) {
                            if (candidate.kind === 'value' && candidate.path === name) return candidate;
                            const child = locate(candidate.children);
                            if (child) return child;
                        }
                        return null;
                    };
                    // Reuse the compiled lead schema: the same per-account dictionaries as
                    // the standard controls, without extra queries or network calls.
                    const schema = locate(local.boot.schemas['action:amocrm_create_lead']);
                    return schema ? inspectorRule(schema.options, {pipeline_id:pipeline}) : null;
                };
                return field.kind === 'value' ? crmTypedControl(local.type, path, local.config, local.boot.conditionFields, dictionary) : null;
            }},
            crmLiteral: {enumerable:true, get() { return crmLiteralValue(this.crmControl?.kind, this.state); }},
        });
        if (field.kind === 'value') Object.defineProperties(component, Object.getOwnPropertyDescriptors({
            editingPickedExpression: false,
            get choosingCondition() {
                return Boolean(this.choice?.active && !this.choice.manual && this.mode === 'value');
            },
            get unknownOptionAllowed() {
                void this.crmRevision;
                const source = linkEntityType(local.value('target_entity'));
                return field.path !== 'linked_entity' || !['amocrm_link_entity','amocrm_unlink_entity'].includes(local.type)
                    || !source || source !== linkEntityType(this.state);
            },
            get pickedExpression() {
                if (this.editingPickedExpression || typeof this.state !== 'string' || !this.state.startsWith('{{')) return null;
                for (const source of this.sources) {
                    const chipSource = source.entity && !this.collectionRulesPath && this.state.startsWith('{{ $(' + JSON.stringify(source.name) + ')')
                        ? crmPickerSource(source, local.node('action:' + source.id), local.boot.customFields, undefined, this.state)
                        : source;
                    const item = compactPickerFields(chipSource, '', Boolean(this.collectionRulesPath)).find(item => item.expression === this.state);
                    if (item) {
                        const label = item.customFieldId ? item.label + ' (' + item.customFieldId + ')' : item.label;
                        return source.name + ' · ' + label + (item.detail ? ' · ' + item.detail.toLocaleLowerCase() : '');
                    }
                }
                return null;
            },
            editPickedExpression() {
                this.mode = 'expression';
                this.editingPickedExpression = true;
                this.$nextTick(() => this.$refs.value?.focus());
            },
            togglePickedExpression(anchor) {
                const input = this.$refs.value;
                const prior = this.state;
                const valueOnly = Boolean(this.collectionRulesPath) || (local.type === 'workflow_loop' && path === 'items')
                    || /(?:^|[._])id$/.test(path) || (!field.rows && typeof prior === 'string' && prior === prior.trim()
                        && /^\{\{(?:(?!\}\})[\s\S])*\}\}$/.test(prior));
                const preserveText = !valueOnly && !this.choosingCondition && !this.pickedExpression && typeof prior === 'string' && prior.length && input &&
                    !this.hasOptions && !this.crmControl && (this.mode === 'expression' || !field.type || field.type === 'text');
                const start = preserveText ? input.selectionStart ?? prior.length : 0;
                const end = preserveText ? input.selectionEnd ?? start : 0;
                anchor.dispatchEvent(new CustomEvent('workflow-compact-picker-open', {bubbles:true, detail:{
                    anchor, sources:local.sources({previousOnly: true}), currentExpression:typeof prior === 'string' ? prior : '',
                    canvas:local.panel.editorPage?.()?.querySelector('#workflow-canvas'),
                    collectionOnly:Boolean(this.collectionRulesPath) || (local.type === 'workflow_loop' && path === 'items'),
                    allowStructured:local.type === 'workflow_set_variable' || (local.type === 'http_request' && path === 'body') || hasConditionFields(local.type),
                    target:{label:this.label,path,choices:['target_entity','linked_entity'].includes(path) ? this.options : null,entity:path === 'linked_entity_id' ? linkEntityType(local.value('linked_entity'))
                        : path === 'target_entity_id' ? linkEntityType(local.value('target_entity'))
                        : path === 'contact_id' ? 'contact' : path === 'company_id' ? 'company' : null},
                    onEditExpression:() => this.editPickedExpression(),
                    onSelect:item => {
                        this.mode = 'expression';
                        this.suggestions = [];
                        const insertText = preserveText && !['array','object'].includes(item.type);
                        this.state = insertText ? prior.slice(0,start) + item.expression + prior.slice(end) : item.expression;
                        this.editingPickedExpression = Boolean(insertText);
                        if (insertText) this.$nextTick(() => {
                            this.$refs.value?.focus();
                            this.$refs.value?.setSelectionRange(start + item.expression.length, start + item.expression.length);
                        });
                    },
                }}));
            },
        }));
        return component;
    };
    local.selectField = key => {
        const {field,indexes} = local.controls.get(key), path=at(field.path,indexes);
        const initial=local.value(path) ?? (field.multiple ? [] : null);
        const options = () => Object.entries(local.rule(field.options,indexes)||{}).map(([value,label]) => ({value:String(value),label:String(label),isDisabled:false}));
        const initialOptions = options();
        const label = value => initialOptions.find(item => item.value === String(value))?.label ?? String(value);
        const widget = local.selectFactory({
            canOptionLabelsWrap:true,canSelectPlaceholder:true,
            // Filament's dynamic mode requires a mounted server schema. This editor
            // already has all candidates and recomputes dependent lists on refresh.
            hasDynamicOptions:false,hasDynamicSearchResults:false,hasInitialNoOptionsMessage:true,
            initialOptionLabel:!field.multiple && initial != null && initial !== '' ? label(initial) : null,
            initialOptionLabels:field.multiple && Array.isArray(initial) ? initial.map(value => ({value:String(value),label:label(value)})) : [],
            initialState:initial,state:initial,
            isAutofocused:false,isDisabled:false,isHtmlAllowed:false,isMultiple:Boolean(field.multiple),isReorderable:false,isSearchable:Boolean(field.searchable),
            livewireId:'browser-inspector',statePath:path,loadingMessage:'Загрузка…',maxItems:null,maxItemsMessage:'',
            noOptionsMessage:'Нет вариантов',noSearchResultsMessage:'Ничего не найдено',options:initialOptions,optionsLimit:50,
            placeholder:local.rule(field.placeholder,indexes)||'Выберите значение',position:null,searchDebounce:0,searchingMessage:'Поиск…',searchPrompt:'Поиск',searchableOptionFields:['label'],
        });
        const originalInit=widget.init;
        widget.init=function() { originalInit?.call(this); this.$watch('state',value=>local.set(path,value)); };
        widget.refreshLocalSelect=function() {
            const next=options(), select=this.select;
            if (!equal(select.originalOptions,next)) {
                select.originalOptions=clone(next);
                select.populateLabelRepositoryFromOptions(next);
                if (select.searchQuery) select.filterOptions(select.searchQuery);
                else {select.options=next;select.renderOptions();}
                select.updateSelectedDisplay();
            }
            const state=local.value(path) ?? (field.multiple ? [] : null);
            if (!equal(this.state,state)) this.state=state;
        };
        return widget;
    };
    local.codeField = key => {
        const {field,indexes} = local.controls.get(key),path=at(field.path,indexes);
        const editor=local.codeFactory({canWrap:false,isDisabled:false,isLive:false,isLiveDebounced:false,isLiveOnBlur:false,liveDebounce:null,language:'javascript',state:local.value(path)||''});
        const init=editor.init;
        Object.assign(editor,window.workflowJavascriptFormatting(false));
        editor.init=function(){init?.call(this);this.$watch('state',state=>local.set(path,state));};
        return editor;
    };
    local.createOption=async()=>{
        local.flush();local.creatingOption=true;
        try {await local.wire.openWorkflowInspectorCreateOption(local.id);}
        catch {local.creatingOption=false;panel.error='Не удалось открыть создание подключения.';}
    };
    local.serverUpdated=()=>{
        local.sourceCache=null;
        const source=root.querySelector('[data-local-inspector-boot]')?.textContent;
        if(source && source!==local.bootSource) {
            local.bootSource=source;local.boot=withShared(JSON.parse(source));
            if(local.id && local.node()) {
                const schema=local.boot.schemas[(local.id.startsWith('trigger')?'trigger:':'action:')+local.type];
                if(schema && !equal(local.schema,schema)) {local.schema=schema;local.render();}
                local.refresh();local.renderInput();
            }
        }
        const action=local.wire.mountedActions?.[0];
        if(local.creatingOption && local.wire.mountedActions?.length===1 && action?.name==='configureWorkflowAction') {
            local.creatingOption=false;
            local.set('credential_id',action.data?.credential_id ?? null);
            local.wire.$set('mountedActions',[],false);
        }
        for(const id of Object.keys(local.errors)) if(!local.wire.workflowLocalInspectorDirty?.[id]) delete local.errors[id];
        if(local.id && local.node() && !local.wire.workflowLocalInspectorDirty?.[local.id]) {
            local.base=clone(local.node().config || {});
            local.removedSwitchEdges=[];
            panel.error='';
        }
    };
    local.bootSource=root.querySelector('[data-local-inspector-boot]')?.textContent;
    return local;
}

function resolve(field,path,indexes) {
    const parts=at(field,indexes).split('.'); parts.pop();
    while(path.startsWith('../')) {parts.pop();path=path.slice(3);}
    return [...parts,path].filter(Boolean).join('.');
}

function grid(node,columns) {
    node.style.setProperty('--cols-default','repeat(1,minmax(0,1fr))');
    for(const [breakpoint,count] of Object.entries(columns || {})) if(count) {
        node.style.setProperty('--cols-'+breakpoint,'repeat('+count+',minmax(0,1fr))');
        if(breakpoint!=='default') node.classList.add(breakpoint+':fi-grid-cols');
    }
}
