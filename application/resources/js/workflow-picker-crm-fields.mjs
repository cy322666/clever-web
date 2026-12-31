// Only entity reads expose these paths. Creating or linking an entity can return just its ID.
const entities = {
    lead: {catalog: 'leads', keys: ['price', 'pipeline_id', 'status_id', 'closed_at']},
    contact: {catalog: 'contacts', keys: ['first_name', 'last_name']},
    company: {catalog: 'companies', keys: []},
    customer: {catalog: 'customers', keys: ['next_price']},
};

function customPreview(field) {
    const raw = field?.values ?? field?.value;
    const values = (Array.isArray(raw) ? raw : [raw])
        .map(item => item && typeof item === 'object' ? item.value ?? item.enum ?? item.enum_id : item)
        .filter(item => ['number', 'string', 'boolean'].includes(typeof item) && item !== '');
    const sample = values.length > 1 ? values.join(', ') : values[0] ?? null;
    return typeof sample === 'string' ? sample.slice(0, 120) : sample;
}

// Expand only the compact picker. Normal autocomplete keeps the bounded output tree.
// For a saved chip only its own custom field is needed, not every field in the account.
export function crmPickerSource(source, node, catalog = [], output, selected = null) {
    const entity = entities[source.entity];
    if (!entity || !node || !['amocrm_read', 'amocrm_query_leads', 'amocrm_contact_leads', 'amocrm_get_contact'].includes(node.type)) return source;
    const list = node.type === 'amocrm_read' ? node.config?.operation === entity.catalog + '.list' : node.type !== 'amocrm_get_contact';
    const prefix = '$(' + JSON.stringify(source.name) + ')' + (list ? '.first()' : '');
    const keys = ['id', 'name', ...entity.keys, 'responsible_user_id', 'created_at', 'updated_at'];
    const fields = [...source.fields];
    // Before a test the legacy read placeholder is a one-item array even in "По ID" mode.
    if (!source.available && fields[0]?.key === '') {
        fields[0] = {...fields[0], type: list ? 'array' : 'object', count: null};
    }
    if (list && fields[0]?.type === 'array') {
        fields[0] = {...fields[0], item_fields: [...new Set([...keys, ...(fields[0].item_fields ?? [])])]};
    } else {
        const present = new Set(fields.map(field => field.key));
        for (const key of keys) {
            if (!list && present.has('.' + key)) continue;
            fields.push({
                key: '.' + key, label: key, available: false, type: ['name', 'first_name', 'last_name'].includes(key) ? 'string' : 'int',
                expression: '{{ ' + prefix + '.' + key + ' }}',
                ...(list ? {projected: true, entity: source.entity, collectionPath: '', detail: 'Первый в списке'} : {}),
            });
        }
    }

    const selectedId = selected?.match(/\.cf\((\d+)\)\s*\}\}$/)?.[1];
    if ((selected && !selectedId) || !catalog?.length) return {...source, fields};
    const record = list ? output?.[0] : output;
    const samples = new Map();
    if (source.available && Array.isArray(record?.custom_fields_values)) {
        for (const item of record.custom_fields_values) {
            const id = String(item?.field_id ?? item?.id);
            if (!samples.has(id)) samples.set(id, item);
        }
    }
    for (const field of catalog) {
        if (field.entity !== entity.catalog || !/^\d+$/.test(field.id)) continue;
        const id = String(field.id);
        if (selected && id !== selectedId) continue;
        const key = '.cf(' + id + ')';
        const value = customPreview(samples.get(id));
        fields.push({
            key, customFieldId: id, label: field.label, expression: '{{ ' + prefix + key + ' }}',
            available: samples.has(id), value, type: value === null ? 'string' : typeof value,
            ...(list ? {detail: 'Первый в списке'} : {}),
        });
        if (selected) break;
    }
    return {...source, fields};
}
