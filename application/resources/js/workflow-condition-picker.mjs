const fields = {responsible_user_id: 'owner', pipeline_id: 'pipeline', status_id: 'stage'};
export const hasConditionFields = type => ['control-condition', 'condition', 'workflow_switch'].includes(type);
const operators = ['equals', 'not_equals', 'in', 'not_in'];
const listOperators = {contains: 'in', not_contains: 'not_in'};
const multiple = rule => ['in', 'not_in'].includes(rule.operator);
const ids = values => [...new Set((Array.isArray(values) ? values : []).map(id => String(id).trim()).filter(Boolean))];

// History shows the IDs saved with the run, even if the CRM directory has since changed.
export function conditionSelectionText(selection) {
    if (!selection?.kind) return null;
    const parts = ids(selection.ids);
    if (selection.kind === 'owner') parts.push(...ids(selection.group_ids).map(id => 'отдел #' + id));
    if (selection.kind === 'stage' && selection.pipeline_id) parts.push('воронка #' + selection.pipeline_id);
    return parts.join(', ');
}

// Only direct field references have a reliable CRM dictionary and a sibling pipeline.
export function conditionField(left) {
    const match = typeof left === 'string' && left.trim().match(/^\{\{\s*([^{}]+?)\.(responsible_user_id|pipeline_id|status_id)\s*\}\}$/u);
    if (!match) return null;
    return {kind:fields[match[2]], pipeline: '{{ ' + match[1] + '.pipeline_id }}'};
}

export function resetConditionSelection(rule, key, previous) {
    if (!rule.selection) return;
    if (key === 'left' && conditionField(previous)?.kind === rule.selection.kind && conditionField(rule.left)?.kind === rule.selection.kind) {
        if (rule.selection.kind === 'stage') rule.selection.deal_pipeline_id = conditionField(rule.left).pipeline;
        return;
    }
    if (key === 'operator' && operators.includes(rule.operator)) {
        if (multiple(rule) || (!rule.selection.group_ids?.length && rule.selection.ids?.length === 1)) return;
    }
    delete rule.selection;
    if (key !== 'right') rule.right = '';
}

function sampleValue(expression, sources) {
    const key = text => text?.trim().replace(/^\{\{\s*|\s*\}\}$/g,'').replace(/^\$\('([^']*)'\)/, (_, name) => '$(' + JSON.stringify(name) + ')');
    const target = key(expression);
    for (const source of sources) {
        if (source.available === false) continue;
        const field = source.fields?.find(item => item.available !== false &&
            (key(item.expression) === target || (source.id === 'trigger' && item.key === '.' + target)));
        if (field?.value != null) return String(field.value);
    }
    return '';
}

function staffRows(staff, currentGroup) {
    const groups = new Map();
    for (const person of staff) {
        const group = person.group_id ? String(person.group_id) : '';
        if (!groups.has(group)) groups.set(group, {name:person.group_name, people:[]});
        groups.get(group).people.push({...person, group, id:String(person.id)});
    }
    const rows = [];
    for (const [group, {name, people}] of [...groups].sort(([a],[b]) => Number(b === currentGroup) - Number(a === currentGroup))) {
        if (group) rows.push({id:group, name:name || 'Отдел ' + group, department:true});
        rows.push(...people);
    }
    return rows;
}

export function conditionPicker(local, path) {
    if (!hasConditionFields(local.type) || !/^conditions\.\d+\.right$/.test(path)) return null;
    const base = path.slice(0, -6);
    const current = () => local.value(base);
    return {
        open:false, query:'', manual:false, kind:'', pipeline:'', selected:[], groups:[], rows:[], pipelines:[],
        offerList:false, needsField:false, missingDirectory:false,
        get active() { return Boolean(this.kind && (!this.offerList || this.open)); },
        sync() {
            const rule = current(), field = conditionField(rule?.left);
            const {staff = [], pipelines = []} = local.boot.conditionDictionaries ?? local.boot.references?.conditionDictionaries ?? {};
            const available = field?.kind === 'owner' ? staff : pipelines;
            const alternate = Object.hasOwn(listOperators, rule?.operator);
            const supported = field && (alternate || operators.includes(rule.operator));
            const literal = supported && !Array.isArray(rule.right) && /^[\d,\s]*$/.test(String(rule.right ?? ''));
            this.needsField = Boolean(rule && multiple(rule) && !String(rule.left ?? '').trim());
            this.missingDirectory = Boolean(literal && !available.length && !rule.selection);
            const enabled = supported && ((!alternate && rule.selection) || (literal && available.length));
            if (!enabled || this.left !== rule?.left || (alternate && rule.operator !== this.operator)) {
                this.manual = false;
                this.close();
                this.pipeline = '';
            }
            this.left = rule?.left;
            this.operator = rule?.operator;
            this.offerList = Boolean(enabled && alternate);
            this.kind = enabled ? field.kind : '';
            if (!enabled) return;
            this.selected = ids(rule.selection?.ids ?? String(rule.right ?? '').split(','));
            this.groups = ids(rule.selection?.group_ids);
            const sources = local.sources();
            this.pipelines = pipelines;
            if (this.kind === 'owner') {
                const sample = sampleValue(rule.left, sources);
                const person = staff.find(user => String(user.id) === sample);
                this.sampleGroup = person?.group_id ? String(person.group_id) : '';
                this.sampleName = [person?.name, person?.group_name].filter(Boolean).join(' · ');
                this.rows = staffRows(staff, this.sampleGroup);
            } else if (this.kind === 'stage') {
                // The same final stage can belong to several pipelines. A legacy list
                // can only be scoped to a pipeline that contains every selected ID.
                const candidates = pipelines.filter(p => this.selected.every(id =>
                    p.statuses.some(row => String(row.id) === id)));
                const preferred = this.pipeline || sampleValue(field.pipeline, sources);
                this.pipeline = String(rule.selection?.pipeline_id || (candidates.length === 1
                    ? candidates[0].id : candidates.find(p => String(p.id) === preferred)?.id) || this.pipeline);
                this.loadStages();
            } else this.rows = pipelines;
        },
        loadStages() {
            this.rows = this.pipelines.find(p => String(p.id) === this.pipeline)?.statuses || [];
        },
        get placeholder() {
            return {owner:'Выберите сотрудников или отдел', stage:'Выберите этапы', pipeline:'Выберите воронки'}[this.kind];
        },
        get actionLabel() {
            return {owner:'Выбрать сотрудников или отдел', stage:'Выбрать этапы', pipeline:'Выбрать воронки'}[this.kind];
        },
        get listLabel() { return this.operator === 'not_contains' ? 'Не в списке' : 'В списке'; },
        get filtered() {
            const q = this.query.trim().toLowerCase();
            if (!q) return this.rows;
            const matches = this.rows.filter(row => [row.name, row.id, row.group_name].join(' ').toLowerCase().includes(q));
            if (this.kind !== 'owner') return matches;
            const parents = new Set(matches.map(row => row.group));
            const visible = new Set(matches);
            return this.rows.filter(row => visible.has(row) || (row.department && parents.has(row.id)));
        },
        get chips() {
            const names = new Map(this.rows.map(row => [(row.department ? 'g' : 'i') + row.id, row.name]));
            if (this.kind === 'stage' && this.selected.some(id => !names.has('i'+id))) {
                for (const pipeline of this.pipelines) for (const stage of pipeline.statuses) {
                    if (!names.has('i'+stage.id)) names.set('i'+stage.id, stage.name);
                }
            }
            return [...this.groups.map(id => ({id, department:true, name:names.get('g'+id) || 'Отдел #' + id})),
                ...this.selected.map(id => ({id, name:names.get('i'+id) || '#' + id}))];
        },
        get summary() {
            const labels = this.chips.map(item => item.name);
            if (!labels.length) return this.placeholder;
            const pipeline = this.kind === 'stage' && current().selection?.pipeline_id &&
                this.pipelines.find(p => String(p.id) === this.pipeline);
            return (pipeline ? pipeline.name + ' · ' : '') + labels.join(', ');
        },
        close() { this.open = false; this.query = ''; },
        reveal(panel) {
            const form = panel.closest('.workflow-inspector__fields');
            if (!form || !this.open) return;
            const box = panel.getBoundingClientRect(), view = form.getBoundingClientRect();
            // Keep the action row reachable when the menu opens below a later condition.
            const offset = Math.min(box.top - view.top, box.bottom - view.bottom + 8);
            if (offset > 0) form.scrollTop += offset;
        },
        finish() {
            // Make the existing ID list an exact match only after explicit confirmation.
            if (this.offerList && this.selected.length) local.set(base, {...current(), operator:listOperators[this.operator]});
            this.close();
        },
        setPipeline(id) {
            this.pipeline = id;
            this.query = '';
            this.loadStages();
            if (this.selected.length && current().selection?.pipeline_id) this.write([], []);
        },
        checked(row) {
            return row.department ? this.groups.includes(row.id) : this.selected.includes(String(row.id)) || this.groups.includes(row.group);
        },
        toggle(row) {
            const changed = list => list.includes(String(row.id)) ? list.filter(id => id !== String(row.id)) : [...list, String(row.id)];
            const groups = row.department ? changed(this.groups) : this.groups;
            const selected = row.department ? this.selected.filter(id => !this.rows.some(user => user.id === id && user.group === row.id)) : changed(this.selected);
            this.write(selected, groups);
        },
        write(selected, groups) {
            const rule = {...current(), right:selected.join(', ')};
            if (this.offerList) rule.operator = listOperators[this.operator];
            if (!multiple(rule) && (groups.length || selected.length > 1)) rule.operator = rule.operator === 'not_equals' ? 'not_in' : 'in';
            // Browsing another pipeline must not silently narrow an old list spanning pipelines.
            const unscoped = this.kind === 'stage' && !rule.selection?.pipeline_id &&
                (!this.pipeline || selected.some(id => !this.rows.some(row => String(row.id) === id)));
            if ((!selected.length && !groups.length) || unscoped) delete rule.selection;
            else {
                rule.selection = {kind:this.kind, ids:[...selected]};
                if (this.kind === 'owner') rule.selection.group_ids = [...groups];
                if (this.kind === 'stage') {
                    rule.selection.pipeline_id = this.pipeline;
                    rule.selection.deal_pipeline_id = conditionField(rule.left).pipeline;
                }
            }
            local.set(base, rule);
            this.selected = selected;
            this.groups = groups;
        },
    };
}
