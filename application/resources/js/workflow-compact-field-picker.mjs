const normalize = value => String(value ?? '').trim().toLocaleLowerCase();

const fieldLabels = {
    id: 'ID', entity_id: 'ID сущности', contact_id: 'ID контакта', lead_id: 'ID сделки', company_id: 'ID компании',
    customer_id: 'ID покупателя', task_id: 'ID задачи', name: 'Имя', first_name: 'Имя', last_name: 'Фамилия',
    phone: 'Телефон', email: 'Email', price: 'Бюджет', pipeline_id: 'ID воронки', status_id: 'ID этапа',
    responsible_user_id: 'ID ответственного', text: 'Текст', message: 'Сообщение', title: 'Название',
    entity: 'Тип сущности', entity_type: 'Тип сущности', author: 'Автор', tags: 'Теги', value: 'Значение',
    items: 'Элементы', body: 'Ответ', data: 'Данные', result: 'Результат', success: 'Успешно', status: 'Статус',
    created_at: 'Дата создания', updated_at: 'Дата изменения', closed_at: 'Дата закрытия',
    next_price: 'Сумма следующей покупки', city: 'Город', address: 'Адрес', source: 'Источник',
    created_by: 'Кто создал', updated_by: 'Кто изменил', group_id: 'ID группы', account_id: 'ID аккаунта',
    custom_fields_values: 'Данные полей amoCRM', field_id: 'ID поля', field_name: 'Название поля',
};
const entities = {
    lead: {id: 'ID сделки', name: 'Название сделки', list: 'Список сделок'},
    contact: {id: 'ID контакта', name: 'Имя контакта', list: 'Список контактов'},
    company: {id: 'ID компании', name: 'Название компании', list: 'Список компаний'},
    customer: {id: 'ID покупателя', name: 'Имя покупателя', list: 'Список покупателей'},
    task: {id: 'ID задачи', name: 'Название задачи', list: 'Список задач'},
};
const entityTypes = {lead:'lead',leads:'lead',contact:'contact',contacts:'contact',company:'company',companies:'company',customer:'customer',customers:'customer',task:'task',tasks:'task'};
const entityType = value => typeof value === 'string' && Object.hasOwn(entityTypes, value) ? entityTypes[value] : null;
const pathParts = field => String(field.key ?? field.path ?? field.label ?? '').replace(/^\./, '').split('.').filter(Boolean);

export function compactPickerEntity(type, config = {}) {
    if (type === 'amocrm_read') {
        const [entity, operation] = String(config.operation || '').split('.');
        return ['list','one'].includes(operation) ? entityType(entity) : null;
    }
    if (type === 'amocrm_find_entity') return entityType(config.target_entity);
    if (type === 'amocrm_contact_leads') return 'lead';
    const match = /^amocrm_(?:get|create|copy|update|query)_(leads?|contacts?|companies|company|customers?|tasks?)(?:_fields)?$/.exec(type || '');
    return match ? entityType(match[1]) : null;
}

function fieldEntity(source, field) {
    const parts = pathParts(field);
    const nested = parts.slice(0, -1).reverse().map(entityType).find(Boolean);
    if (field.projected) return nested || (parts.length <= 1 ? field.entity : null);
    return nested || (parts.length <= 1 ? entityType(source?.entity) : null);
}

function fieldLabel(source, field) {
    const parts = pathParts(field), key = parts.at(-1) || field.label;
    const entity = fieldEntity(source, field);
    const original = field.label ?? key;
    // Keep supplied business labels; only translate raw property names.
    if (original && !Object.hasOwn(fieldLabels, original) && original !== key) return original;
    if (entity && ['id','entity_id'].includes(key)) return entities[entity].id;
    if (entity && key === 'name') return entities[entity].name;
    return Object.hasOwn(fieldLabels, original) ? fieldLabels[original]
        : Object.hasOwn(fieldLabels, key) ? fieldLabels[key] : original || 'Значение';
}

function collectionLabel(source, field) {
    const key = pathParts(field).at(-1), entity = entityType(key) || (['items','data','results',undefined].includes(key) ? entityType(source?.entity) : null);
    if (entity) return entities[entity].list;
    return key && !['items','data','results'].includes(key) ? 'Список: ' + (Object.hasOwn(fieldLabels,key) ? fieldLabels[key] : field.label || key) : 'Список элементов';
}

function countLabel(count, forms) {
    const last = count % 100 >= 11 && count % 100 <= 14 ? 2 : count % 10 === 1 ? 0 : count % 10 >= 2 && count % 10 <= 4 ? 1 : 2;
    return count + ' ' + forms[last];
}

function fieldPreview(source, field) {
    if (source?.available === false || field.available === false) return '';
    if (field.type === 'array') return Number.isInteger(field.count) ? countLabel(field.count,['элемент','элемента','элементов']) : '';
    if (field.type === 'object') return Number.isInteger(field.count) ? countLabel(field.count,['поле','поля','полей']) : '';
    if (!Object.hasOwn(field, 'value')) return '';
    if (field.value === null) return 'Не заполнено';
    if (typeof field.value === 'boolean') return field.value ? 'Да' : 'Нет';
    if (typeof field.value === 'string') return field.value.replace(/\s+/g, ' ').trim().slice(0, 80) || 'Не заполнено';
    return typeof field.value === 'number' ? String(field.value) : '';
}

function matchesField(field, sourceName, terms) {
    if (!terms.length) return true;
    const key = pathParts(field).at(-1);
    const text = normalize([field.label, Object.hasOwn(fieldLabels, key) ? fieldLabels[key] : '',
        field.displayPath, field.expression, field.customFieldId, sourceName, field.preview].join(' '));
    return terms.every(term => text.includes(term));
}

export function compactPickerFields(source, query = '', collectionOnly = false, {allowStructured = true, forMenu = false, target = null} = {}) {
    const terms = normalize(query).split(/\s+/).filter(Boolean);
    const seen = new Set();
    const candidates = (source?.fields ?? []).flatMap(field => {
        if (forMenu && !allowStructured && !pathParts(field).length && ['null','undefined'].includes(field.type)) return [];
        if (collectionOnly) return field.type === 'array' && !field.customFieldId ? [{...field, label: collectionLabel(source, field), collection: true}] : [];
        if (field.customFieldId) return target?.choices ? [] : [field];
        if (field.type === 'object') {
            if (!allowStructured || (forMenu && field.count === 0)) return [];
            return [{...field, label: pathParts(field).length ? 'Данные: ' + fieldLabel(source, field) : 'Данные шага'}];
        }
        if (field.type !== 'array' || !field.expression) return [field];
        const base = field.expression.replace(/^\{\{\s*|\s*\}\}$/g, '');
        const paths = (field.item_fields ?? []).filter(path => /^[\p{L}_][\p{L}\p{N}_-]*(?:\.[\p{L}_][\p{L}\p{N}_-]*)*$/u.test(path));
        const key = pathParts(field).at(-1);
        const entity = entityType(key) || (['items','data','results',undefined].includes(key) ? entityType(source?.entity) : null);
        return [...(allowStructured ? [{...field, label: collectionLabel(source, field), collection: true}] : []), ...paths
            .filter(path => allowStructured || (!['object','array'].includes(field.item_examples?.[path]?.type) && !paths.some(other => other.startsWith(path + '.'))))
            .map(path => ({...field.item_examples?.[path], available:field.available, label: path.split('.').at(-1), key: path, projected: true, entity,
                collectionPath: field.key ?? field.path ?? '',
                detail: 'Первый в списке', expression: '{{ ' + base + '.first().' + path + ' }}'}))];
    });
    const fields = candidates.flatMap(field => {
        if (!field.expression || seen.has(field.expression)) return [];
        let choice;
        if (target?.choices) {
            const known = source?.available !== false && field.available !== false && Object.hasOwn(field,'value');
            choice = Object.keys(target.choices).find(key => key === String(field.value) || (entityType(key) && entityType(key) === entityType(field.value)));
            if ((known && choice === undefined) || (!known && ['number','int','float','boolean','bool','array','object'].includes(field.type))) return [];
        }
        seen.add(field.expression);
        const label = field.customFieldId || field.collection || (field.type === 'object' && !field.projected) ? field.label : fieldLabel(source, field);
        const path = field.key?.replace(/^\./, '') ?? field.path;
        const preview = choice === undefined ? fieldPreview(source, field) : target.choices[choice];
        const item = {...field, label, preview, displayPath: path};
        return matchesField(item, source?.name, terms) ? [item] : [];
    });
    if (!target) return fields;
    const wanted = String(target.path || '').split('.').at(-1);
    const rank = item => {
        const key = pathParts(item).at(-1);
        if (key && key === wanted) return 0;
        if (wanted?.endsWith('_id') && ['id','entity_id'].includes(key)) return 1;
        return ['id','entity_id','name','first_name','phone','email','price'].includes(key) ? 2 : 3;
    };
    return fields.sort((a,b) => rank(a) - rank(b));
}

export function compactPickerGroups(sources, query = '', options = {}) {
    return [...(sources || [])].reverse().flatMap(source => {
        const fields = compactPickerFields(source, query, Boolean(options.collectionOnly), {...options, forMenu: true});
        return fields.length || options.includeEmpty ? [{id:source.id, name:source.id === '$vars' ? 'Переменные' : source.name, entity:source.entity,
            available:source.available, fields}] : [];
    });
}

const technicalKeys = new Set(['headers', 'params', 'query', 'meta', 'metadata', 'debug', 'raw', 'raw_body',
    'request', 'response', 'status_code', 'statuscode', 'http_status', 'content_type', 'trace']);

function pickerPathSegments(path) {
    return Array.from(String(path ?? '').matchAll(/(?:^|\.)([^.[\]]+)|\[("(?:\\.|[^"\\])*")\]|\[(\d+)\]/g),
        ([, name, quoted, index]) => name ?? (quoted ? JSON.parse(quoted) : index));
}

export function compactPickerTree(fields) {
    const roots = [], technical = [], branches = new Map(), parents = new Set();
    const entries = fields.map(field => {
        const parts = pickerPathSegments(field.key ?? field.path);
        const path = field.projected ? [...pickerPathSegments(field.collectionPath), null, ...parts] : parts;
        const top = path[0]?.toLowerCase() ?? '';
        const isTechnical = technicalKeys.has(top) || top.startsWith('x-') || (!path.length && field.type === 'object');
        for (let depth = 1; depth < path.length; depth++) parents.add(JSON.stringify([isTechnical, ...path.slice(0, depth)]));
        return {field, path, isTechnical};
    });
    const addBranches = (path, isTechnical) => {
        let children = isTechnical ? technical : roots;
        path.forEach((part, index) => {
            const id = JSON.stringify([isTechnical, ...path.slice(0, index + 1)]);
            if (!branches.has(id)) {
                const branch = {id, firstItem: part === null, label: part === null ? 'Первый элемент' : Object.hasOwn(fieldLabels, part) ? fieldLabels[part] : part, children: []};
                branches.set(id, branch);
                children.push(branch);
            }
            children = branches.get(id).children;
        });
        return children;
    };
    for (const {field, path, isTechnical} of entries) {
        const wholeGroup = parents.has(JSON.stringify([isTechnical, ...path])) && ['object', 'array'].includes(field.type);
        const children = addBranches(wholeGroup ? path : path.slice(0, -1), isTechnical);
        const label = wholeGroup ? (field.type === 'array' ? 'Весь список' : 'Весь объект') : field.label;
        children.push({id: field.expression, label, field});
    }
    if (technical.length) roots.push({id: 'technical', label: 'Технические поля', children: technical, collapsed: true});
    return roots;
}

export function compactPickerPosition(anchor, viewport, inspector) {
    const gap = 8;
    const clamp = (value, max) => Math.max(gap, Math.min(value, max - gap));
    const width = Math.min(332, Math.max(0, viewport.width - gap * 2));
    const height = Math.min(440, Math.max(0, viewport.height - gap * 2));
    // Keep the field and the rest of its settings visible whenever a side is free.
    if (inspector) {
        const right = inspector.right + gap;
        const left = inspector.left - gap - width;
        if (right + width + gap <= viewport.width || left >= gap) {
            return {left: right + width + gap <= viewport.width ? right : left, width,
                top: clamp(anchor.top - 32, viewport.height - height), maxHeight: height};
        }
    }
    const left = clamp(anchor.right - width, viewport.width - width);
    const below = clamp(anchor.bottom + gap, viewport.height);
    const above = clamp(viewport.height - anchor.top + gap, viewport.height);
    const belowRoom = Math.max(0, viewport.height - below - gap);
    const aboveRoom = Math.max(0, viewport.height - above - gap);
    // Choose from the space around the field, not from the number of rows currently shown.
    if (Math.max(belowRoom, aboveRoom) < 220) {
        return {left, width, top: clamp(anchor.top, viewport.height - height), maxHeight: height};
    }
    return belowRoom >= height || belowRoom >= aboveRoom
        ? {left, width, top: below, maxHeight: Math.min(height, belowRoom)}
        : {left, width, bottom: above, maxHeight: Math.min(height, aboveRoom)};
}

export function copyCompactPickerIcons(picker, canvas, colorFor = icon => getComputedStyle(icon).color) {
    if (!picker || !canvas) return;
    const nodes = new Map([...canvas.querySelectorAll('[data-workflow-node-id]')].map(node => [node.dataset.workflowNodeId, node]));
    for (const slot of picker.querySelectorAll('[data-workflow-picker-node-icon]')) {
        const id = slot.dataset.workflowPickerNodeIcon;
        const canvasId = id === 'trigger' || id.startsWith('trigger:') ? id : 'action:' + id;
        const icon = nodes.get(canvasId)?.querySelector(':scope > [data-workflow-node-card] > .workflow-node-card__icon');
        const glyph = icon?.firstElementChild;
        if (!glyph) continue;
        slot.replaceChildren(glyph.cloneNode(true));
        slot.style.color = colorFor(icon);
    }
}

const pageSize = 60;

function pickerMenuGroup(group) {
    const custom = group.fields.filter(field => field.customFieldId)
        .map(field => ({id: field.expression, label: field.label, field, depth: 0}));
    const tree = compactPickerTree(group.fields.filter(field => !field.customFieldId));
    if (group.entity) {
        // Keep scalar properties together. Raw CRM collections are still addressable.
        tree.sort((a, b) => Number(Boolean(a.children)) - Number(Boolean(b.children)));
        for (const branch of tree) if (branch.children && !branch.firstItem) branch.collapsed = true;
    }
    return {...group, custom, tree};
}

function searchPickerGroups(groups, query) {
    const terms = normalize(query).split(/\s+/).filter(Boolean);
    const rows = [];
    const id = terms.length === 1 && /^\d+$/.test(terms[0]) && groups.some(group => group.custom.some(row => row.field.customFieldId === terms[0]))
        ? terms[0] : null;
    for (const group of groups) {
        let heading = group.name;
        for (const field of group.fields) {
            // A matching CRM ID should insert the field value, not its position in the raw response.
            if (id ? field.customFieldId !== id : !matchesField(field, group.name, terms)) continue;
            const path = pickerPathSegments(field.key).slice(0, -1);
            if (field.projected) path.unshift(...pickerPathSegments(field.collectionPath), 'Первый элемент');
            const label = [...path.map(key => Object.hasOwn(fieldLabels, key) ? fieldLabels[key] : key), field.label].join(' / ');
            rows.push({id:field.expression, label, field, depth:0, heading});
            heading = '';
        }
    }
    return rows;
}

export const workflowCompactFieldPicker = () => ({
    pickerOpen: false, pickerEditExpression: null, pickerGroups: [], pickerSourceId: null,
    pickerSelectedField: undefined, pickerTarget: {}, pickerBranchState: {},
    pickerQuery: '', pickerCustom: false, pickerLimit: pageSize, pickerMatches: [],
    pickerPosition: {},
    get pickerSource() { return this.pickerGroups.find(group => group.id === this.pickerSourceId); },
    get pickerSearching() { return Boolean(this.pickerQuery.trim()); },
    get pickerRows() {
        if (this.pickerSearching) return this.pickerMatches;
        if (this.pickerCustom) return this.pickerSource?.custom ?? [];
        const rows = [];
        const walk = (entries, depth = 0) => {
            for (const item of entries) {
                const expanded = item.children && (this.pickerBranchState[item.id] ?? !item.collapsed);
                rows.push({...item, depth, expanded});
                if (expanded) walk(item.children, depth + 1);
            }
        };
        walk(this.pickerSource?.tree ?? []);
        return rows;
    },
    resetPickerRows() {
        this.pickerSelectedField = undefined;
        this.pickerLimit = pageSize;
        if (this.$refs?.pickerList) this.$refs.pickerList.scrollTop = 0;
    },
    searchPicker(query) {
        this.pickerQuery = query;
        this.resetPickerRows();
        this.pickerMatches = this.pickerSearching ? Object.freeze(searchPickerGroups(this.pickerGroups, query)) : [];
        if (this.pickerMatches.length === 1) this.pickerSelectedField = this.pickerMatches[0].field;
    },
    showCustomFields(custom) {
        if (this.pickerCustom === custom) return;
        this.pickerCustom = custom;
        this.resetPickerRows();
    },
    morePickerRows() { this.pickerLimit += pageSize; },
    togglePickerSource(id) {
        if (!this.pickerGroups.some(group => group.id === id)) return;
        this.pickerSourceId = this.pickerSourceId === id ? null : id;
        this.pickerCustom = false;
        this.pickerBranchState = {};
        this.resetPickerRows();
    },
    togglePickerRow(row) {
        if (row.children) {
            this.pickerBranchState[row.id] = !row.expanded;
            if (!this.pickerRows.some(item => item.id === this.pickerSelectedField?.expression)) this.pickerSelectedField = undefined;
        } else this.pickerSelectedField = row.field;
    },
    setPickerSources(sources, options, currentExpression) {
        this.searchPicker('');
        this.pickerGroups = Object.freeze(compactPickerGroups(sources, '', {...options, includeEmpty: true}).map(pickerMenuGroup));
        const current = this.pickerGroups.find(group => group.fields.some(item => item.expression === currentExpression));
        const group = current ?? this.pickerGroups.find(group => group.fields.length) ?? this.pickerGroups[0];
        this.pickerSourceId = group?.id ?? null;
        this.pickerBranchState = {};
        this.pickerSelectedField = current?.fields.find(item => item.expression === currentExpression);
        this.pickerCustom = Boolean(this.pickerSelectedField?.customFieldId);
        if (!current) return;
        if (this.pickerCustom) {
            // Reopening a saved value must not mount hundreds of preceding rows.
            const index = group.custom.findIndex(row => row.id === currentExpression);
            if (index >= pageSize) group.custom.unshift(...group.custom.splice(index, 1));
            return;
        }
        const reveal = item => {
            if (item.id === currentExpression) return true;
            if (!item.children?.some(reveal)) return false;
            this.pickerBranchState[item.id] = true;
            return true;
        };
        group.tree.some(reveal);
        this.pickerLimit = Math.max(pageSize, this.pickerRows.findIndex(row => row.id === currentExpression) + 1);
    },
    openCompactPicker({anchor, canvas, sources, currentExpression, onSelect, onEditExpression, collectionOnly, allowStructured = false, target = {}}) {
        if (!anchor?.isConnected || !anchor.getClientRects().length || typeof onSelect !== 'function') return;
        if (this.pickerOpen && this.pickerAnchor === anchor) {
            this.closeCompactPicker(true);
            return;
        }
        this.closeCompactPicker(false);
        this.pickerAnchor = anchor; this.pickerSelect = onSelect; this.pickerEditExpression = onEditExpression;
        this.pickerTarget = target;
        this.setPickerSources(Array.isArray(sources) ? sources : [], {collectionOnly, allowStructured, target}, currentExpression);
        this.positionCompactPicker();
        this.pickerOpen = true;
        anchor.setAttribute('aria-expanded', 'true');
        this.$nextTick(() => {
            if (!this.pickerOpen || this.pickerAnchor !== anchor) return;
            copyCompactPickerIcons(this.$refs.compactPicker, canvas);
            this.$refs.pickerSearch?.focus({preventScroll: true});
            this.$refs.pickerList?.querySelector('[aria-pressed="true"]')?.scrollIntoView({block:'nearest'});
        });
        const onKey = event => {
            if (event.key !== 'Escape') return;
            event.preventDefault(); event.stopImmediatePropagation();
            this.closeCompactPicker(true);
        };
        const onPointer = event => {
            if (this.pickerAnchor?.contains(event.target) || this.$refs.compactPicker?.contains(event.target)) return;
            this.closeCompactPicker(false);
        };
        const onMove = () => this.positionCompactPicker();
        const onScroll = event => {
            if (event.target instanceof Element && this.$refs.compactPicker?.contains(event.target)) return;
            onMove();
        };
        window.addEventListener('keydown', onKey, true); document.addEventListener('pointerdown', onPointer, true);
        window.addEventListener('resize', onMove); document.addEventListener('scroll', onScroll, true);
        this.pickerCleanup = () => {
            window.removeEventListener('keydown', onKey, true); document.removeEventListener('pointerdown', onPointer, true);
            window.removeEventListener('resize', onMove); document.removeEventListener('scroll', onScroll, true);
        };
    },
    positionCompactPicker() {
        const anchor = this.pickerAnchor;
        if (!anchor?.isConnected || !anchor.getClientRects().length) {
            this.closeCompactPicker(false);
            return;
        }
        const triggerRect = anchor.getBoundingClientRect();
        const viewport = {width: document.documentElement.clientWidth, height: document.documentElement.clientHeight};
        const inspector = anchor.closest('.workflow-inspector')?.getBoundingClientRect();
        const {left, width, top, bottom, maxHeight} = compactPickerPosition(triggerRect, viewport, inspector);
        this.pickerPosition = {
            left: left + 'px',
            width: width + 'px',
            top: top === undefined ? 'auto' : top + 'px',
            bottom: bottom === undefined ? 'auto' : bottom + 'px',
            maxHeight: maxHeight + 'px',
        };
    },
    closeCompactPicker(restoreFocus = false) {
        this.pickerCleanup?.();
        this.pickerCleanup = null;
        this.pickerOpen = false;
        this.pickerAnchor?.setAttribute('aria-expanded', 'false');
        if (restoreFocus) this.pickerAnchor?.focus({preventScroll: true});
        this.pickerAnchor = null;
        this.pickerSelect = null;
        this.pickerEditExpression = null;
        this.searchPicker('');
        this.pickerGroups = [];
    },
    chooseCompactField(item) {
        if (!item?.expression) return;
        const select = this.pickerSelect;
        if (!this.pickerAnchor?.isConnected) {
            this.closeCompactPicker(false);
            return;
        }
        this.closeCompactPicker(true);
        select?.(item);
    },
    editCompactExpression() {
        const edit = this.pickerEditExpression;
        this.closeCompactPicker(true);
        edit?.();
    },
    compactPickerKey(event) {
        if (event.isComposing) return;
        const input = event.target === this.$refs.pickerSearch;
        if (input && event.key === 'Enter') {
            event.preventDefault();
            const rows = this.pickerRows;
            if (this.pickerSearching && rows.length === 1) this.chooseCompactField(rows[0].field);
            else this.$refs.pickerList.querySelector('[data-workflow-picker-row]')?.focus();
            return;
        }
        const direction = event.key === 'ArrowDown' ? 1 : event.key === 'ArrowUp' ? -1 : 0;
        if (!direction) return;
        const current = event.target.closest('[data-workflow-picker-row], [data-workflow-picker-source]');
        if (!input && !current) return;
        event.preventDefault();
        event.stopPropagation();
        const options = [...this.$refs.compactPicker.querySelectorAll('[data-workflow-picker-row], [data-workflow-picker-source]')]
            .filter(button => !button.disabled && button.getClientRects().length);
        const index = input ? (direction > 0 ? options.findIndex(button => button.hasAttribute('data-workflow-picker-row')) : options.length - 1)
            : (options.indexOf(current) + direction + options.length) % options.length;
        (options[index] ?? options[0])?.focus();
    },
    destroy() { this.closeCompactPicker(false); },
});

if (typeof window !== 'undefined') window.workflowCompactFieldPicker = workflowCompactFieldPicker;
