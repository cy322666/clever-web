const fields = {responsible_user_id: 'owner', pipeline_id: 'pipeline', status_id: 'stage'};
const operators = ['equals', 'not_equals', 'in', 'not_in'];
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
    if (!['control-condition', 'condition'].includes(local.type) || !/^conditions\.\d+\.right$/.test(path)) return null;
    const base = path.slice(0, -6);
    const current = () => local.value(base);
    return {
        active:false, open:false, query:'', manual:false, kind:'', pipeline:'', selected:[], groups:[], rows:[], pipelines:[],
        sync() {
            const rule = current(), field = conditionField(rule?.left);
            const {staff = [], pipelines = []} = local.boot.conditionDictionaries ?? local.boot.references?.conditionDictionaries ?? {};
            if (this.left !== rule?.left || !operators.includes(rule?.operator)) {
                this.manual = false;
                this.close();
                this.pipeline = '';
            }
            this.left = rule?.left;
            const available = field?.kind === 'owner' ? staff : pipelines;
            this.active = Boolean(field && operators.includes(rule.operator) && (rule.selection ||
                (available.length && !Array.isArray(rule.right) && /^[\d,\s]*$/.test(String(rule.right ?? '')))));
            if (!this.active) return;
            this.kind = field.kind;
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
                const candidates = pipelines.filter(p => p.statuses.some(row => this.selected.includes(String(row.id))));
                this.pipeline = String(rule.selection?.pipeline_id || this.pipeline ||
                    (candidates.length === 1 && candidates[0].id) || sampleValue(field.pipeline, sources) ||
                    (pipelines.length === 1 && pipelines[0].id) || '');
                this.loadStages();
            } else this.rows = pipelines;
        },
        loadStages() {
            this.rows = this.pipelines.find(p => String(p.id) === this.pipeline)?.statuses || [];
        },
        get placeholder() {
            return {owner:'Выберите сотрудников или отдел', stage:'Выберите этапы', pipeline:'Выберите воронки'}[this.kind];
        },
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
        setPipeline(id) {
            this.pipeline = id;
            this.query = '';
            this.loadStages();
            if (this.selected.length) this.write([], []);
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
            // An old list may span pipelines. Removing a chip must not invent a pipeline.
            if ((!selected.length && !groups.length) || (this.kind === 'stage' && !this.pipeline)) delete rule.selection;
            else {
                if (!multiple(rule) && (groups.length || selected.length > 1)) rule.operator = rule.operator === 'not_equals' ? 'not_in' : 'in';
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
