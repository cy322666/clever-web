function workflowErrorMessage(error, fallback) {
    return typeof error?.message === 'string' && /\p{Script=Cyrillic}/u.test(error.message) ? error.message : fallback;
}

// One in-flight request per account in this tab. The response contains only
// reusable, inert templates and form definitions, never a workflow document.
let workflowAssets;
function loadWorkflowAssets(url) {
    if (!url) return Promise.resolve(null);
    if (workflowAssets?.url === url) return workflowAssets.ready;
    const ready = fetch(url, {headers: {Accept:'application/json'}, credentials:'same-origin'})
        .then(async response => {
            if (!response.ok) throw new Error('Не удалось загрузить настройки редактора.');
            const {catalog, inspector, templates, library} = await response.json();
            const holder = document.createElement('template');
            holder.innerHTML = templates;
            const cards = Array.from(holder.content.querySelectorAll('template[data-workflow-draft-template]'));
            if (!catalog?.actions || !inspector?.schemas || !cards.length || !library) throw new Error('Не удалось загрузить редактор.');
            const menu = document.createElement('template');
            menu.innerHTML = library;
            if (workflowAssets?.ready === ready) workflowAssets.loaded = true;
            return {catalog, inspector, cards, library: menu.content};
        }).catch(error => {
            if (workflowAssets?.ready === ready) workflowAssets = null;
            throw error;
        });
    workflowAssets = {url, ready, loaded: false};
    return ready;
}

window.preloadWorkflowEditor = (url, list, wire) => {
    // A restored table already has rows, filters and scroll position. Let it
    // paint before asking Livewire for changed names, statuses and run times.
    if (list?.hasAttribute('data-workflow-restore')) {
        list.removeAttribute('data-workflow-restore');
        window.setTimeout(() => {
            if (list.isConnected && !document.hidden) wire.refreshWorkflowList();
        }, 250);
    }
    // Leave the table usable even if the connection drops. Opening an editor
    // can retry the request and always reuses a still-pending download.
    return Promise.all([
        loadWorkflowAssets(url),
        import('./workflow-editor-draft.mjs'),
        import('./workflow-local-inspector.mjs'),
    ]).catch(() => {});
};

function plainWorkflowClick(event) {
    return !event.defaultPrevented && event.button === 0 && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey;
}

window.visitWorkflowEditor = (event, listUrl) => {
    if (!plainWorkflowClick(event)) return;
    const link = event.target.closest('a[href]');
    if (!link || link.target || !link.href.startsWith(listUrl + '/') || !/^\d+\/edit$/.test(link.href.slice(listUrl.length + 1))) return;
    if (!window.Livewire?.navigate) return;
    event.preventDefault();
    window.Livewire.navigate(link.href);
};

// Only go back for an entry pushed from this tab's own list. A deep link,
// redirect, different account or another history entry must use the real URL.
let workflowListOrigin, workflowReturnEntry;
document.addEventListener('livewire:navigate', ({detail}) => {
    const list = !detail.history && document.querySelector('[data-workflow-list]');
    workflowListOrigin = list ? {list, destination: detail.url.href} : null;
});

window.returnToWorkflowList = event => {
    if (!plainWorkflowClick(event) || !window.Livewire?.navigate) return;
    event.preventDefault();
    const entry = workflowReturnEntry;
    if (entry && entry.index === window.history.state?.alpine?.snapshotIdx &&
        entry.destination === window.location.href && entry.url === event.currentTarget.href &&
        entry.scope === workflowAssets?.url) {
        if (entry.returning) return;
        entry.returning = true;
        window.history.back();
        return;
    }
    window.Livewire.navigate(event.currentTarget.href);
};

// Livewire snapshots the outgoing DOM for back/forward. These controls are
// created from the current draft and cannot be initialized before it exists.
document.addEventListener('livewire:navigating', event => {
    const origin = workflowListOrigin;
    workflowListOrigin = workflowReturnEntry = null;
    if (origin?.list.isConnected) {
        const {workflowAssets: scope, workflowList: url} = origin.list.dataset;
        origin.list.setAttribute('data-workflow-restore', '');
        event.detail.onSwap(() => {
            const index = window.history.state?.alpine?.snapshotIdx;
            const catalog = document.querySelector('[data-workflow-draft-catalog]');
            if (index && scope && scope === catalog?.dataset.workflowAssets && origin.destination === window.location.href) {
                workflowReturnEntry = {index, scope, url, destination: origin.destination};
            }
        });
    }
    document.querySelector?.('[data-workflow-draft-catalog]')?.setAttribute('data-workflow-history', '');
    const mounts = document.querySelectorAll(
        '.workflow-inspector [data-local-inspector-fields], .workflow-inspector [data-local-inspector-input], '
        + '.workflow-inspector [data-local-compact-picker-mount], .workflow-node-library [x-ref="sharedLibrary"]'
    );
    if (!mounts.length) return;
    window.Alpine.mutateDom(() => {
        for (const mount of mounts) {
            for (const child of mount.children) window.Alpine.destroyTree(child);
            mount.replaceChildren();
        }
    });
});

window.workflowJavascriptFormatting = (disabled = false) => ({
    formatDisabled: disabled,
    formatting: false,
    formatError: '',
    async formatCode() {
        if (this.formatDisabled || this.formatting || !this.editor) return;
        const editor = this.editor;
        this.formatting = true;
        this.formatError = '';
        try {
            const {formatEditor} = await import('./workflow-code-format.mjs');
            if (this.editor !== editor) return;
            const applied = await formatEditor(editor, () => this.editor === editor);
            if (!applied && this.editor === editor) this.formatError = 'Код изменился. Нажмите «Форматировать» ещё раз.';
        } catch (error) {
            if (this.editor === editor) this.formatError = error instanceof SyntaxError
                ? 'Код не изменён. Проверьте синтаксис JavaScript.'
                : 'Код не изменён. Не удалось загрузить форматирование. Попробуйте ещё раз.';
        } finally {
            this.formatting = false;
        }
    },
});

// Track the request from the click, not from the server response. Save buttons,
// modal and canvas share component-scoped state, including validation/network failures.
window.initializeWorkflowNodeLoading = () => {
    if (!window.Livewire?.interceptAction || !window.Alpine || window.Alpine.store('workflowNodeRuns')) return;
    window.Alpine.store('workflowNodeRuns', {pending: {}, saving: {}, adding: {}});
    window.Livewire.interceptAction(({action, onFinish}) => {
        const saving = ['save', 'create'].includes(action.name);
        const adding = ['selectTriggerType', 'selectActionType', 'selectReadOperation'].includes(action.name);
        const requestId = saving || adding ? action.name : action.name === 'runWorkflowCanvasNode' ? action.params[0]
            : action.name === 'nextWorkflowDebugStep' ? action.component.reactive.debugState?.next_id
            : action.name === 'runEditingWorkflowNode' ? (action.component.reactive.editingActionId || 'trigger') : null;
        if (!requestId) return;
        const pending = window.Alpine.store('workflowNodeRuns')[saving ? 'saving' : adding ? 'adding' : 'pending'];
        const componentId = action.component.id;
        pending[componentId] ??= {};
        pending[componentId][requestId] = (pending[componentId][requestId] || 0) + 1;
        let finished = false;
        onFinish(() => {
            if (finished) return;
            finished = true;
            if (--pending[componentId][requestId] <= 0) delete pending[componentId][requestId];
            if (!Object.keys(pending[componentId]).length) delete pending[componentId];
        });
    });
};
window.workflowNodeIsRunning = (wire, nodeId = null) => {
    const pending = window.Alpine?.store('workflowNodeRuns')?.pending[wire.$id] || {};
    const requested = nodeId === null ? Object.keys(pending).length > 0 : (pending[nodeId] || 0) > 0;
    // Queuing a loop ends the HTTP request, not the execution. Polling owns its end.
    const queued = Boolean(wire.nodePreviewTaskId) && (nodeId === null || wire.nodePreviewProgress?.node_id === nodeId);
    return requested || queued;
};
window.workflowIsSaving = wire => Object.keys(window.Alpine?.store('workflowNodeRuns')?.saving?.[wire.$id] || {}).length > 0;
window.workflowNodeIsAdding = wire => Object.keys(window.Alpine?.store('workflowNodeRuns')?.adding?.[wire.$id] || {}).length > 0;
document.addEventListener('livewire:init', window.initializeWorkflowNodeLoading);
window.initializeWorkflowNodeLoading();

window.workflowExpressionParts = (value) => String(value ?? '').split(/(\{\{[\s\S]*?\}\})/g).filter(Boolean).map(text => ({text, variable: text.startsWith('{{') && text.endsWith('}}')}));

// Keep native inputs (caret, selection, Livewire bindings) and paint only their text.
if (typeof document.querySelectorAll === 'function') {
    const painted = new Map();
    let queued = false;
    const refresh = () => {
        queued = false;
        for (const [field, state] of painted) {
            if (!field.isConnected) { state.layer.remove(); state.resize?.disconnect(); painted.delete(field); }
        }
        document.querySelectorAll('.workflow-node-settings input:not([type=hidden]):not([type=password]):not([type=search]):not([type=checkbox]):not([type=radio]):not([type=number]), .workflow-node-settings textarea').forEach(field => {
            if (!field.hasAttribute('data-workflow-value-input') && !Array.from(field.attributes).some(a => a.name.startsWith('wire:model'))) return;
            if (Array.from(field.attributes).some(a => a.name.startsWith('wire:model') && a.value.endsWith('.javascript_code'))) return;
            let state = painted.get(field);
            const parts = window.workflowExpressionParts(field.value);
            if (!parts.some(part => part.variable) || !field.offsetWidth) {
                if (field.classList.contains('workflow-expression-painted')) field.classList.remove('workflow-expression-painted');
                if (state) state.layer.hidden = true;
                return;
            }
            if (!state) {
                const layer = document.createElement('div'); layer.className = 'workflow-expression-paint'; layer.setAttribute('aria-hidden', 'true');
                const text = document.createElement('div'); layer.append(text);
                const parent = field.parentElement;
                if (getComputedStyle(parent).position === 'static') parent.style.position = 'relative';
                parent.append(layer);
                state = {layer, text, value: null}; painted.set(field, state);
                field.addEventListener('scroll', () => { layer.scrollTop = field.scrollTop; layer.scrollLeft = field.scrollLeft; });
                if (typeof ResizeObserver !== 'undefined') { state.resize = new ResizeObserver(schedule); state.resize.observe(field); }
            }
            if (state.layer.parentElement !== field.parentElement) {
                if (getComputedStyle(field.parentElement).position === 'static') field.parentElement.style.position = 'relative';
                field.parentElement.append(state.layer);
            }
            state.layer.hidden = false;
            // The native caret and painted text must use identical compact typography.
            if (!field.classList.contains('workflow-expression-painted')) field.classList.add('workflow-expression-painted');
            const style = getComputedStyle(field);
            Object.assign(state.layer.style, {left:field.offsetLeft+'px',top:field.offsetTop+'px',width:(field.clientWidth + parseFloat(style.borderLeftWidth || 0) + parseFloat(style.borderRightWidth || 0))+'px',height:(field.clientHeight + parseFloat(style.borderTopWidth || 0) + parseFloat(style.borderBottomWidth || 0))+'px',font:style.font,letterSpacing:style.letterSpacing,lineHeight:style.lineHeight,border:style.borderWidth+' solid transparent',padding:style.padding});
            state.text.style.whiteSpace = field.tagName === 'TEXTAREA' ? 'pre-wrap' : 'pre';
            state.text.style.overflowWrap = field.tagName === 'TEXTAREA' ? 'break-word' : 'normal';
            if (state.value !== field.value) {
                state.text.replaceChildren(...parts.map(part => { const span = document.createElement('span'); span.textContent = part.text; if (part.variable) span.className = 'workflow-expression-token'; return span; }));
                state.text.append(document.createTextNode('\u200b'));
                state.value = field.value;
            }
            state.layer.scrollTop = field.scrollTop; state.layer.scrollLeft = field.scrollLeft;
        });
    };
    // Alpine fills forms while hidden, then reveals them with hidden/x-show.
    // Flush after its DOM updates, before the browser paints the visible form.
    function schedule() { if (!queued) { queued = true; queueMicrotask(refresh); } }
    ['input','change','focusin','click','drop','livewire:navigated','alpine:initialized','DOMContentLoaded'].forEach(event => document.addEventListener(event, schedule));
    new MutationObserver(records => {
        if (records.some(record => {
            const target = record.target;
            // Our overlay updates and unrelated canvas movement must not cause
            // another paint pass. Ancestors matter when a whole tab is revealed.
            if (target.closest?.('.workflow-expression-paint')) return false;
            return target.closest?.('.workflow-node-settings') || target.querySelector?.('.workflow-node-settings')
                || Array.from(record.removedNodes || []).some(node => node.matches?.('.workflow-node-settings') || node.querySelector?.('.workflow-node-settings'));
        })) schedule();
    }).observe(document.documentElement,{childList:true,subtree:true,attributes:true,attributeFilter:['value','class','style','hidden','type']});
    schedule();
}

// The existing dock edits the loaded schema locally. PHP owns validation only
// when Save or Run is requested; old clients retain their mounted form fallback.
// Work in viewport coordinates so graph zoom never scales the form or its controls.
const workflowInspectorMinHeight = 116;
window.workflowInspectorPlacement = (anchor, bounds, width, height, expanded = false, controlsHeight = 0, reserved = null, minWidth = width, preferredSide = null) => {
    const gap = 15, margin = 10;
    const leftEdge = bounds.left + margin, topEdge = bounds.top + margin;
    const rightEdge = bounds.right - margin, bottomEdge = bounds.bottom - margin;
    const pin = (value, min, max) => Math.max(min, Math.min(value, Math.max(min, max)));
    const center = anchor ? (anchor.left + anchor.right) / 2 : (leftEdge + rightEdge) / 2;
    const left = pin(expanded ? (leftEdge + rightEdge - width) / 2 : center - width / 2, leftEdge, rightEdge - width);
    if (!anchor) {
        const maxHeight = Math.max(1, Math.min(height, bottomEdge - topEdge));
        return {left, top:pin((topEdge + bottomEdge - maxHeight) / 2,topEdge,bottomEdge-maxHeight), maxHeight, arrow:null};
    }
    // Reserve the card, its caption and its toolbar, including clamped or zoomed controls.
    const protectedBox = {
        left:Math.min(anchor.left,reserved?.left ?? anchor.left),
        right:Math.max(anchor.right,reserved?.right ?? anchor.right),
        top:Math.min(anchor.top-controlsHeight,reserved?.top ?? anchor.top),
        bottom:Math.max(anchor.bottom,reserved?.bottom ?? anchor.bottom),
    };
    const above = Math.max(0,protectedBox.top-gap-topEdge);
    const below = Math.max(0,bottomEdge-protectedBox.bottom-gap);
    // Opening extra fields keeps the edge next to the node fixed. Only a pan or
    // resize that leaves too little room should force a new placement.
    const minHeight = Math.min(height, workflowInspectorMinHeight);
    const keepSide = (preferredSide === 'above' && above >= minHeight)
        || (preferredSide === 'below' && below >= minHeight);
    // Keep a tall form beside the node when the canvas is wide enough.
    if (!keepSide && above < height && below < height) {
        const right = rightEdge-protectedBox.right-gap, leftSpace = protectedBox.left-gap-leftEdge;
        const sideWidth = Math.min(width, Math.max(right, leftSpace));
        if (sideWidth >= minWidth) {
            const maxHeight = Math.max(1,Math.min(height,bottomEdge-topEdge));
            return {left:right >= sideWidth ? protectedBox.right+gap : protectedBox.left-gap-sideWidth, width:sideWidth,
                top:pin((anchor.top+anchor.bottom-maxHeight)/2,topEdge,bottomEdge-maxHeight),maxHeight,arrow:null};
        }
    }
    const fitsAbove = above >= height || (below < height && above >= below);
    const placement = keepSide ? preferredSide : fitsAbove ? 'above' : 'below';
    const maxHeight = Math.max(1,Math.min(height,placement === 'above' ? above : below));
    const top = placement === 'above' ? protectedBox.top-gap-maxHeight : protectedBox.bottom+gap;
    return {left,top,maxHeight,arrow:placement,offset:pin(center-left,18,width-18)};
};

// This is a UI preflight, not an expression evaluator. Only simple generated
// references are checked; modifiers with defaults, calculations and raw code stay executable.
window.workflowCompactMissingInput = (sources, config) => {
    const token = expression => typeof expression === 'string' && expression.match(/^\{\{([\s\S]*?)\}\}$/)?.[1].trim();
    const unavailable = new Set();
    const emptyLists = new Set();
    for (const source of sources) {
        if (source.id === '$vars') continue;
        for (const field of source.fields) {
            const reference = token(field.expression);
            if (!reference) continue;
            if (!source.available || field.available === false) unavailable.add(reference);
            if (field.type === 'array' && (!source.available || field.available === false || field.count === 0)) emptyLists.add(reference);
        }
    }
    const missing = reference => {
        if (unavailable.has(reference)) return true;
        const list = reference.match(/^(.*?)\.(?:first|last)\(\)(?:(?:\.[\p{L}_][\p{L}\p{N}_]*|\["(?:[^"\\]|\\.)*"\]))*$/u);
        return Boolean(list && emptyLists.has(list[1]));
    };
    const visit = value => typeof value === 'string'
        ? [...value.matchAll(/\{\{([\s\S]*?)\}\}/g)].some(match => missing(match[1].trim()))
        : Boolean(value && typeof value === 'object' && Object.entries(value).some(([key, child]) =>
            !['javascript_code','true_actions','false_actions'].includes(key) && visit(child)));
    return visit(config);
};

// Keep the node controls in viewport pixels while the graph pans and zooms.
const workflowNodeButtonSize = 24;
const workflowNodeToolbarWidth = 4 * workflowNodeButtonSize + 3 * 2;
window.workflowNodeActionsPlacement = (anchor, bounds, width = workflowNodeToolbarWidth, height = workflowNodeButtonSize, toolbarTop) => {
    if (!anchor) return null;
    const pin = (value, min, max) => Math.max(min, Math.min(value, Math.max(min, max)));
    return {
        left: pin((anchor.left + anchor.right - width) / 2, bounds.left + 10, bounds.right - width - 10),
        top: pin(toolbarTop ?? anchor.top - height - 8, bounds.top + 8, bounds.bottom - height - 8),
    };
};

window.workflowInspector = () => ({
    opened: false, loading: false, title: '', tab: 'settings', error: '', position: {}, placement: null,
    actionPosition: {visibility:'hidden'}, selectedNodeDisabled: false,
    desired: undefined, processing: false, currentId: null, opener: null, dismissed: false,
    embedded: false, debugSlotId: null, local: null, localReady: null, inspectorRoot: null,
    expanded: false, triggerFullHeight: false, anchorId: null, panelFrame: null, runningTest: null, testResults: {}, deleting: false,
    init() {
        this.inspectorRoot=this.$el;
        const boot = this.$el.querySelector('[data-local-inspector-boot]');
        if (boot) this.localReady = Promise.all([import('./workflow-local-inspector.mjs'), loadWorkflowAssets(boot.dataset.workflowAssets), workflowEditorDraftReady.get(this.$wire.$id)]).then(([{installLocalInspector}, assets]) => {
            if (this.inspectorRoot.isConnected) this.local = installLocalInspector(this, JSON.parse(boot.textContent), this.inspectorRoot, false, assets?.inspector);
        }).catch(() => false);
        this.syncCanvasSpace();
        this.positionFrame = () => this.queueInspectorPosition();
        window.addEventListener('scroll', this.positionFrame, true);
        if (typeof ResizeObserver !== 'undefined') {
            this.inspectorResize = new ResizeObserver(this.positionFrame);
            this.inspectorResize.observe(this.inspectorElement());
            const viewport = this.editorPage()?.querySelector('.workflow-node-editor');
            if (viewport) this.inspectorResize.observe(viewport);
            const actions = this.inspectorElement().querySelector('.workflow-settings-actions');
            if (actions) this.inspectorResize.observe(actions);
            for (const pane of this.inspectorElement().querySelectorAll?.('.workflow-inspector__pane') || []) this.inspectorResize.observe(pane);
        }
        if (typeof MutationObserver !== 'undefined') {
            const canvas = this.editorPage()?.querySelector?.('.workflow-node-editor__stage') || this.editorPage()?.querySelector?.('#workflow-canvas');
            if (canvas) {
                this.inspectorCanvasObserver = new MutationObserver(this.positionFrame);
                this.inspectorCanvasObserver.observe(canvas, {subtree:true, attributes:true, attributeFilter:['style'], childList:true});
            }
        }
        this.releaseMorphHook = window.Livewire?.hook('morphed', ({component}) => {
            if (component?.id === this.$wire.$id) {this.syncCanvasSpace();this.local?.serverUpdated();this.queueInspectorPosition();}
        });
    },
    destroy() {
        this.releaseMorphHook?.();
        this.inspectorResize?.disconnect();
        this.inspectorCanvasObserver?.disconnect();
        window.removeEventListener?.('scroll', this.positionFrame, true);
        if (this.panelFrame !== null) window.cancelAnimationFrame?.(this.panelFrame);
        this.paintInspectorAnchor(null);
        this.syncTriggerDock(false);
        this.editorPage()?.removeAttribute('data-workflow-inspector-open');
    },
    inspectorElement() { return this.inspectorRoot || this.$el; },
    editorPage() {
        return this.inspectorElement().closest?.('[wire\\:partial="action-modals"]')?.parentElement?.querySelector('.workflow-editor-page')
            || document.querySelector('.workflow-editor-page');
    },
    get triggerDocked() {
        return this.opened && !this.embedded && !!this.local?.triggerReference?.(this.anchorId);
    },
    syncTriggerDock(visible = this.triggerDocked) {
        const dock = this.editorPage()?.querySelector?.('.workflow-trigger-dock');
        if (!dock) return null;
        const hidden = !visible;
        if (dock.hidden !== hidden) dock.hidden = hidden;
        return visible ? dock : null;
    },
    syncCanvasSpace() {
        this.inspectorElement().hidden = !this.opened;
        this.syncTriggerDock();
        this.editorPage()?.toggleAttribute('data-workflow-inspector-open', this.opened && !this.embedded);
        if (!this.opened || this.embedded) this.paintInspectorAnchor(null);
    },
    inspectorAnchor() {
        const canvas = this.editorPage()?.querySelector?.('#workflow-canvas');
        for (const node of canvas?.querySelectorAll('[data-workflow-node-id]') || []) {
            if (node.dataset.workflowNodeId === this.anchorId) return node.querySelector('[data-workflow-node-card]');
        }
        return null;
    },
    paintInspectorAnchor(card) {
        if (this.selectedCard === card) return;
        this.selectedCard?.removeAttribute?.('data-workflow-inspector-selected');
        this.selectedCard = card;
        card?.setAttribute('data-workflow-inspector-selected', 'true');
    },
    queueInspectorPosition() {
        if (!this.opened || this.panelFrame !== null) return;
        if (!window.requestAnimationFrame) return this.positionInspector();
        this.panelFrame = window.requestAnimationFrame(() => { this.panelFrame = null; this.positionInspector(); });
    },
    positionInspector() {
        if (this.embedded) {
            const slot = document.getElementById(this.debugSlotId)?.getBoundingClientRect();
            if (slot) this.position = {top: slot.top + 'px', left: slot.left + 'px', width: slot.width + 'px', bottom: Math.max(0, window.innerHeight - slot.bottom) + 'px'};
            return;
        }
        if (!this.opened) return;
        const panel = this.inspectorElement();
        const dock = this.syncTriggerDock()?.getBoundingClientRect();
        const canvas = this.editorPage()?.querySelector?.('.workflow-workbench__main') || document.querySelector('.workflow-node-editor');
        const area = (canvas?.querySelector?.('.workflow-node-editor') || canvas)?.getBoundingClientRect();
        const viewportWidth = window.innerWidth || 1280;
        const bounds = {left:Math.max(0, area?.left ?? 0), right:Math.min(viewportWidth, area?.right ?? viewportWidth),
            top:Math.max(0, area?.top ?? 0), bottom:Math.min(window.innerHeight, area?.bottom ?? window.innerHeight)};
        const card = this.inspectorAnchor();
        this.paintInspectorAnchor(card);
        const anchor = card?.getBoundingClientRect();
        const controls = panel.querySelector('.workflow-settings-actions')?.getBoundingClientRect?.();
        const toolbar = card?.querySelector?.('.workflow-node-card__tools')?.getBoundingClientRect?.();
        const controlsWidth = controls?.width || toolbar?.width || workflowNodeToolbarWidth;
        const controlsHeight = controls?.height || workflowNodeButtonSize;
        const actions = window.workflowNodeActionsPlacement(anchor, bounds, controlsWidth, controlsHeight, toolbar?.height ? toolbar.top : undefined);
        this.selectedNodeDisabled = card?.dataset?.workflowNodeDisabled === 'true';
        if (dock) {
            // Only the toolbar follows the node. The event fields occupy the left column.
            this.placement = null;
            this.position = {left:dock.left+'px',top:dock.top+'px',width:dock.width+'px',height:dock.height+'px',minHeight:'0'};
            this.actionPosition = actions && actions.left >= dock.right
                ? {left:(actions.left-dock.left)+'px',top:(actions.top-dock.top)+'px',visibility:'visible'}
                : {visibility:'hidden'};
            return;
        }
        const preferredWidth = this.expanded ? 820 : 428;
        const width = Math.max(1, Math.min(preferredWidth, bounds.right - bounds.left - 20));
        const availableHeight = Math.max(1, bounds.bottom - bounds.top - 20);
        const maxHeight = Math.min(window.innerHeight * (this.expanded ? .88 : .70), availableHeight);
        // Anchor forms with dynamic rows to the space they can grow into.
        // CSS still sizes the window to its content, up to that limit.
        const flexible = this.expanded || panel.querySelector('.workflow-inspector__primary :is(.fi-fo-repeater, textarea, .fi-select-input-ctn-multiple)');
        let height = maxHeight;
        if (!flexible) {
            const panelHeight = panel.getBoundingClientRect?.().height || 290;
            const fields = panel.querySelector('.workflow-inspector__fields');
            height = Math.min(maxHeight,panelHeight+Math.max(0,(fields?.scrollHeight || 0)-(fields?.clientHeight || 0)));
        }
        const controlsBox = actions ? {...actions,right:actions.left+controlsWidth,bottom:actions.top+controlsHeight} : null;
        const caption = card?.querySelector?.('.workflow-node-card__caption')?.getBoundingClientRect?.();
        const reserved = [controlsBox,caption].filter(rect=>rect && rect.right>rect.left && rect.bottom>rect.top)
            .reduce((box,rect)=>box ? {left:Math.min(box.left,rect.left),right:Math.max(box.right,rect.right),
                top:Math.min(box.top,rect.top),bottom:Math.max(box.bottom,rect.bottom)} : rect,null);
        // Only expanded settings of this node inherit the compact form's position.
        const keepSettingsSide = !flexible && this.currentId === this.anchorId
            && this.local?.extraSettings?.content.hidden === false;
        const placed = window.workflowInspectorPlacement(anchor,bounds,width,height,this.expanded,controlsHeight+8,reserved,
            width, keepSettingsSide ? this.placement : null);
        this.actionPosition = actions ? {left:(actions.left-placed.left-1)+'px',top:(actions.top-placed.top-1)+'px',visibility:'visible'} : {visibility:'hidden'};
        this.placement = placed.arrow;
        this.position = {left:placed.left+'px',top:placed.top+'px',width:(placed.width ?? width)+'px',maxHeight:placed.maxHeight+'px',minHeight:Math.min(workflowInspectorMinHeight,placed.maxHeight)+'px','--inspector-arrow-offset':(placed.offset || width / 2)+'px'};
        this.$nextTick(() => this.inspectorElement().dispatchEvent?.(new CustomEvent('workflow-compact-picker-position',{bubbles:true})));
    },
    toggleTriggerHeight() {
        this.triggerFullHeight = !this.triggerFullHeight;
        this.$nextTick(() => this.queueInspectorPosition());
    },
    toggleExpanded() {
        this.expanded = !this.expanded;
        if (!this.expanded) this.tab = 'settings';
        this.$nextTick(() => this.queueInspectorPosition());
    },
    inspectorNodeDisabled() {
        if (this.local) {
            void this.local.revision;
            return Boolean(this.local.node()?.disabled);
        }
        return this.selectedNodeDisabled;
    },
    toggleInspectorNode() {
        if (!this.opened || !this.currentId || this.currentId !== this.anchorId || this.embedded
            || this.loading || this.processing || this.deleting || this.runningTest) return;
        this.local?.flush();
        window.dispatchEvent(new CustomEvent('workflow-node-toggle', {
            detail:{componentId:this.$wire.$id,nodeId:this.currentId},
        }));
        this.$nextTick(() => { this.local?.synchronize(); this.queueInspectorPosition(); });
    },
    copyInspectorNode() {
        if (!this.opened || !this.currentId || this.currentId !== this.anchorId || this.embedded || this.loading || this.processing || this.deleting) return;
        this.local?.flush();
        window.dispatchEvent(new CustomEvent('workflow-node-copy', {
            detail:{componentId:this.$wire.$id,nodeId:this.currentId},
        }));
    },
    testAvailable() {
        const id = this.local?.id;
        if (!this.opened || this.embedded || this.$wire.debugOpen || !id?.startsWith('action:')
            || id !== this.anchorId || id !== this.currentId) return false;
        const node = this.local.node();
        return Boolean(node && !node.disabled);
    },
    testSummary() {
        const id = this.local?.id;
        if (!id) return null;
        if (this.runningTest === id || window.workflowNodeIsRunning(this.$wire,id.slice(7))) return {text:'Тест выполняется…', error:false};
        const state = this.testResults[id];
        if (!state) return null;
        if (state.error) return {text:state.error,error:true};
        const result = state.result;
        if (!result) return null;
        if (['error','failed','validation_error'].includes(result.status)) return {text:result.error || 'Не удалось выполнить ноду.', error:true};
        if (result.real === false || result.status === 'simulated') return {text:'Действие не выполнено',error:true};
        const detail = typeof result.condition_result === 'boolean' ? (result.condition_result ? 'Да' : 'Нет')
            : Number.isInteger(result.display_count) ? 'Строк: ' + result.display_count : '';
        return {text:detail ? 'Тест выполнен · ' + detail : 'Тест выполнен', error:false};
    },
    async runInspectorTest() {
        if (!this.testAvailable() || this.deleting || this.runningTest || window.workflowNodeIsRunning(this.$wire)) return;
        const id = this.local.id;
        this.local.sourceCache = null;
        if (window.workflowCompactMissingInput(this.local.sources(), this.local.config)) {
            this.testResults[id] = {error:'Нет данных из предыдущей ноды'};
            return;
        }
        this.local.flush();
        this.runningTest = id;
        this.testResults[id] = {};
        try {
            const result = await this.$wire.runWorkflowCanvasNode(id.slice(7), true);
            this.testResults[id] = result ? {result}
                : {error:'Результат теста недоступен. Проверьте настройки ноды.'};
        } catch {
            this.testResults[id] = {error:'Не удалось выполнить тест. Проверьте настройки ноды.'};
        } finally {
            this.runningTest = null;
            this.local.sourceCache = null;
            if (this.local.id) this.local.renderInput();
        }
    },
    announce() {
        this.syncCanvasSpace();
        const draft=window.workflowDraftFor?.(this.$wire);
        if (draft) draft.inspectorOpened=this.opened;
        window.dispatchEvent(new CustomEvent('workflow-inspector-state', {detail: {componentId: this.$wire.$id, open: this.opened}}));
    },
    inspectorMounted(element) {
        const changed = this.currentId !== element.dataset.inspectorNode;
        this.currentId = this.anchorId = element.dataset.inspectorNode;
        if (!this.processing && (!this.dismissed || changed)) {
            this.dismissed = false;
            this.title = element.dataset.inspectorTitle;
            this.opened = true;
            this.positionInspector();
            this.announce();
        }
    },
    syncInspectorActions(detail) {
        if (this.local) return;
        if (this.processing || detail.id !== this.$wire.$id || detail.newActionNestingIndex !== null) return;
        // Adding a schedule unmounts the catalog and mounts its settings in one
        // response. Ignore the earlier close event when the final draft is open.
        if (['configureWorkflowAction', 'configureTrigger'].includes(this.$wire.mountedActions?.[0]?.name)) return;
        this.opened = false;
        this.currentId = null;
        this.announce();
    },
    showLocalValidation(detail) {
        if (!this.local || detail.componentId!==this.$wire.$id) return;
        this.local.errors[detail.nodeId]=detail.errors;
        const node=this.local.node(detail.nodeId);
        this.error=Object.values(detail.errors).flat().join(' ');
        this.openInspector({componentId:this.$wire.$id,nodeId:detail.nodeId,name:node?.name || 'Настройки ноды'});
        this.local.refresh();
    },
    nextTab(direction) {
        const tabs = ['settings', 'input', 'output'];
        this.tab = tabs[(tabs.indexOf(this.tab) + direction + tabs.length) % tabs.length];
        this.$nextTick(() => this.inspectorElement().querySelector('[role=tab][aria-selected=true]')?.focus());
    },
    openInspector(detail) {
        if (this.$wire.debugOpen && !detail.embedded) {
            window.dispatchEvent(new CustomEvent('workflow-debug-settings-request', {detail: {...detail, componentId:this.$wire.$id}}));
            return;
        }
        const embeddingChanged = this.embedded !== Boolean(detail.embedded);
        this.embedded = Boolean(detail.embedded);
        this.debugSlotId = detail.slotId || null;
        if (!this.opened || detail.nodeId !== this.anchorId) this.triggerFullHeight = false;
        if (this.embedded || detail.nodeId !== this.anchorId) {
            this.tab = 'settings'; this.expanded = false;
            this.inspectorElement().dispatchEvent?.(new CustomEvent('workflow-compact-picker-dismiss',{bubbles:true}));
        }
        this.anchorId = detail.nodeId;
        if (detail.nodeId === this.currentId && this.opened && !this.processing && !embeddingChanged &&
            (!this.local || this.local.type === this.local.node(detail.nodeId)?.type)) {
            if (detail.runTest === true) return this.runInspectorTest();
            return;
        }
        this.opener = document.activeElement;
        this.dismissed = false;
        this.opened = true;
        this.title = detail.name;
        this.error = '';
        this.announce();
        this.positionInspector();
        this.queueInspectorPosition();
        // Outside clicks only hide the panel. Reuse its mounted draft, even if
        // incomplete, without validation, a request or a flash of loading.
        if (detail.nodeId === this.currentId && !this.processing && this.$wire.mountedActions?.length && !detail.runTest) return;
        this.desired = detail;
        return this.flushInspector();
    },
    dismissInspector(event) {
        if (this.embedded) return;
        if (!this.opened || this.inspectorElement().contains(event.target)) return;
        // Panning the canvas or choosing a replacement must not move the dock under the pointer.
        if (this.triggerDocked && event.target.closest?.('.workflow-node-editor__viewport, .workflow-node-library__panel')) return;
        // Let node clicks switch the active form without discarding its draft.
        if (event.target.closest?.('[data-workflow-node-card], .workflow-canvas-controls, .workflow-canvas-execution-controls')) return;
        // Filament widgets may teleport their options or a nested dialog.
        if (event.target.closest?.('.fi-modal, .fi-dropdown-panel, .fi-select-input-options-ctn, [role="listbox"], .tippy-box, [data-workflow-reference-toggle], [data-workflow-reference-panel], .workflow-compact-picker')) return;
        this.hideInspector();
    },
    hideInspector() {
        this.local?.flush();
        this.local?.extraSettings?.setOpen(false);
        this.inspectorElement().dispatchEvent?.(new CustomEvent('workflow-compact-picker-dismiss',{bubbles:true}));
        if (this.embedded && this.opened) window.dispatchEvent(new CustomEvent('workflow-debug-settings-dismissed', {detail:{componentId:this.$wire.$id}}));
        this.opened = false;
        this.dismissed = true;
        this.desired = undefined;
        this.announce();
    },
    showValidationErrors() {
        if (!['configureWorkflowAction', 'configureTrigger'].includes(this.$wire.mountedActions?.[0]?.name)) return;
        this.tab = 'settings';
        this.dismissed = false;
        this.opened = true;
        this.positionInspector();
        this.announce();
        if (this.embedded) window.dispatchEvent(new CustomEvent('workflow-debug-settings-request', {detail:{componentId:this.$wire.$id, nodeId:this.currentId}}));
    },
    syncDebugSettings(detail) {
        if (detail.componentId !== this.$wire.$id) return;
        if (!detail.open) { if (this.embedded || this.$wire.debugOpen) this.hideInspector(); return; }
        return this.openInspector({...detail, embedded:true});
    },
    async deleteInspectorNode() {
        const id = this.currentId;
        if (!id || this.embedded || this.loading || this.processing || this.deleting || this.runningTest) return;
        const localId = this.local?.id;
        this.deleting = true;
        this.error = '';
        try {
            this.local?.flush();
            // Do not merge the deleted draft into a promoted primary start.
            if (this.local) this.local.id = null;
            await window.workflowEditorCall(this.$wire,
                id.startsWith('trigger') ? 'removeTriggerNode' : 'removeWorkflowAction',
                id.startsWith('trigger') ? id : id.replace(/^action:/, ''));
            this.hideInspector();
            this.currentId = this.anchorId = null;
        } catch {
            if (this.local && localId && this.local.node(localId)) this.local.id = localId;
            this.error = 'Не удалось удалить ноду. Повторите попытку.';
        } finally {
            this.deleting = false;
        }
    },
    closeInspector(save = true) {
        this.desired = {close: true, save};
        return this.flushInspector();
    },
    async flushInspector() {
        if (this.processing) return;
        this.processing = this.loading = true;
        try {
            while (this.desired) {
                const target = this.desired;
                this.desired = undefined;
                if (this.localReady && await this.localReady === false) {
                    this.error = 'Не удалось загрузить настройки. Обновите страницу.';
                    return;
                }
                if (this.local) {
                    if (target.close) {
                        if (!target.save) this.local.cancel(); else this.local.flush();
                        this.opened = false;
                        this.currentId = null;
                    } else {
                        await this.local.prepareWidgets(target.nodeId);
                        if (this.desired || this.dismissed) continue;
                        this.local.begin(target.nodeId);
                        this.currentId = target.nodeId;
                        const wire = window.workflowEditorWire(this.$wire);
                        if (target.nodeId.startsWith('action:')) wire.$set('editingActionId',target.nodeId.slice(7),false);
                        else wire.$set('editingTriggerNodeId',target.nodeId,false);
                        this.local.render();
                        this.local.renderInput();
                        // Position the new form before it replaces the loading indicator.
                        this.positionInspector();
                        // Only an explicit play click may run the freshly prepared draft.
                        if (target.runTest === true && !this.desired) return this.runInspectorTest();
                    }
                    continue;
                }
                if (target.close) {
                    if (this.$wire.mountedActions?.length) {
                        if (target.save) await this.$wire.callMountedAction();
                        else await this.$wire.unmountAction();
                    }
                    if (!this.$wire.mountedActions?.length) {
                        this.opened = false;
                        this.currentId = null;
                        this.opener?.isConnected && this.opener.focus();
                    } else this.tab = 'settings';
                } else {
                    await this.$wire.openWorkflowInspector(target.nodeId);
                    const action = this.$wire.mountedActions?.[0];
                    this.currentId = action?.name === 'configureTrigger' ? this.$wire.editingTriggerNodeId
                        : action?.name === 'configureWorkflowAction' ? 'action:' + this.$wire.editingActionId : null;
                    if (this.currentId !== target.nodeId) {
                        this.desired = undefined;
                        this.tab = 'settings';
                        this.error = 'Проверьте настройки текущей ноды перед переходом.';
                    }
                }
            }
        } catch {
            this.error = 'Не удалось загрузить или применить настройки. Повторите попытку.';
            this.desired = undefined;
        } finally {
            this.processing = this.loading = false;
            this.$nextTick(() => {
                const form = this.inspectorElement().querySelector('[data-inspector-node]');
                if (form && !this.local) this.title = form.dataset.inspectorTitle;
            });
            this.announce();
            this.queueInspectorPosition();
        }
    },
});

window.workflowNodeLibrary = () => ({
    open: false, mode: 'all', view: 'logic', query: '', replaceTrigger: false, anchor: null,
    eventVariables: [],
    viewport: {width: window.innerWidth, height: window.innerHeight},
    referenceStyle: {},
    positionReference() {
        if (!this.open || this.mode !== 'variables') return;
        this.referenceStyle = {};
        const inspector = document.querySelector('.workflow-inspector:not([hidden])')?.getBoundingClientRect();
        const area = this.$refs.panel.closest?.('.workflow-workbench__main')?.getBoundingClientRect();
        if (!inspector?.width || !area) return;

        // On narrow canvases the inspector can occupy both sides.
        const left = inspector.left - area.left, right = area.right - inspector.right;
        const width = this.$refs.panel.offsetWidth;
        if (left >= width + 24 && left > right) {
            this.referenceStyle = {left: '1rem', right: 'auto'};
        } else if (right < width + 68 && area.bottom - inspector.bottom > inspector.top - area.top) {
            const top = Math.min(inspector.bottom + 8, area.bottom - this.$refs.panel.offsetHeight - 8);
            this.referenceStyle = {'--reference-top': Math.max(8, top - area.top) + 'px'};
        }
    },
    floatingStyle() {
        if (this.mode === 'variables') return this.referenceStyle;
        const width = Math.min(530, this.viewport.width - 24);
        const height = Math.min(360, this.viewport.height - 24);
        const anchor = this.anchor || {x: (this.viewport.width - width) / 2, y: Math.max(100, (this.viewport.height - height) / 2)};
        return {position: 'fixed', left: `${Math.max(12, Math.min(anchor.x, this.viewport.width-width-12))}px`, top: `${Math.max(12, Math.min(anchor.y, this.viewport.height-height-12))}px`, width: `${width}px`, maxHeight: `${height}px`};
    },
    normalize(value) { return String(value ?? '').toLocaleLowerCase('ru-RU').trim(); },
    matches(value) {
        const query = this.normalize(this.query);
        const source = this.normalize(value);
        return query === '' || query.split(/\s+/).every(token => source.includes(token));
    },
    matchesAny(values) { return values.some(value => this.matches(value)); },
    resetView(nextMode = this.mode) {
        this.mode = ['query', 'service'].includes(nextMode) ? 'action' : nextMode;
        this.view = nextMode === 'trigger' ? 'trigger:system'
            : nextMode === 'query' ? 'amocrm' : nextMode === 'service' ? 'service' : 'logic';
        this.query = '';
    },
    selectCategory(category) {
        this.view = category;
        this.query = '';
    },
    selectEntity(entity) {
        this.view = `amocrm:${entity}`;
        this.query = '';
    },
    openFor(detail = {}) {
        // Only mount the pre-parsed menu if the user actually opens it.
        const host = this.$refs.sharedLibrary;
        if (host) {
            if (detail.mode === 'variables') {
                const masks = JSON.parse(this.$el.dataset.workflowMasks);
                this.eventVariables = Object.entries(masks).flatMap(([group, entries]) =>
                    Object.entries(entries).map(([value, label]) => ({value, label, group, id: null, options: []})));
            }
            if (!host.childElementCount) {
                const library = window.workflowDraftFor(this.$wire)?.library;
                if (!library) return;
                window.Alpine.mutateDom(() => {
                    host.append(library.cloneNode(true));
                    window.Alpine.initTree(host);
                });
            }
        }
        this.open = true;
        this.anchor = detail.anchor || null;
        this.replaceTrigger = Boolean(detail.replace);
        this.resetView(detail.mode || 'all');
        this.$nextTick(() => {
            if (this.mode === 'variables') {
                this.positionReference();
                this.$refs.panel.querySelector?.('[data-workflow-reference-search]')?.focus({preventScroll: true});
            } else this.$refs.search?.focus();
        });
    },
    closeLibrary() {
        this.open = false;
        this.anchor = null;
        window.dispatchEvent(new CustomEvent('workflow-node-library-closed'));
        if (this.mode === 'variables') return;
        // Keep the insertion context while browsing categories and searching.
        ['insertConnection', 'insertActionPath', 'insertActionIndex', 'targetPath'].forEach(key => window.workflowEditorWire(this.$wire).$set(key, null, false));
    },
    dismissLibrary(event) {
        if (!this.open || this.$refs.panel.contains(event.target)) return;
        // Keep browsing/copying while the user pastes into the mounted form.
        if (this.mode === 'variables' && event.target.closest?.('.workflow-inspector, [data-workflow-reference-toggle]')) return;
        this.closeLibrary();
    },
});

window.workflowInlineNodeName = (nodeId, initialName) => ({
    renaming: false, nameDraft: '', renameError: '', renamingBusy: false, optimisticName: null,
    get nodeName() {
        if (this.optimisticName !== null) return this.optimisticName;
        const wire = window.workflowEditorWire(this.$wire);
        if (nodeId === 'trigger') return wire.trigger?.name || initialName;
        if (nodeId.startsWith('trigger:')) return wire.definition?.additional_triggers?.find(node => node.id === nodeId)?.name || initialName;
        const find = steps => (steps || []).flatMap(step => [step, ...find(step.config?.true_actions), ...find(step.config?.false_actions)]);
        return find(wire.workflowActions).find(node => node.id === nodeId)?.name || initialName;
    },
    startRename() {
        if (this.renamingBusy) return;
        this.nameDraft = this.nodeName;
        this.renameError = '';
        this.renaming = true;
        this.$nextTick(() => { this.$refs.nodeNameInput.focus(); this.$refs.nodeNameInput.select(); });
    },
    async commitRename() {
        if (!this.renaming || this.renamingBusy) return;
        const name = this.nameDraft.trim();
        if (!name || [...name].length > 100) { this.renameError = 'От 1 до 100 символов'; return; }
        if (name === this.nodeName) { this.renaming = false; return; }
        this.optimisticName = name;
        this.renaming = false;
        this.renamingBusy = true;
        try {
            const savedName = await window.workflowEditorCall(this.$wire, 'renameWorkflowNode', nodeId, name, true);
            if (savedName !== name) throw new Error('Название не подтверждено сервером.');
            // The server snapshot may arrive without a canvas morph.
            this.optimisticName = window.workflowDraftFor(this.$wire) ? null : name;
        } catch (error) {
            this.optimisticName = null;
            this.nameDraft = name;
            this.renaming = true;
            this.renameError = error?.message === 'Название не подтверждено сервером.'
                ? error.message : 'Не удалось сохранить название. Проверьте, что оно уникально.';
            this.$nextTick(() => this.$refs.nodeNameInput?.focus());
        }
        finally { this.renamingBusy = false; }
    },
});

window.workflowInlineWorkflowName = () => ({
    editing: false, nameDraft: '', originalName: '', renameError: '',
    get workflowNameWire() { return window.workflowEditorWire(this.$wire); },
    get workflowName() { return this.workflowNameWire.data?.name || 'Новый процесс'; },
    startRename() {
        this.originalName = this.workflowNameWire.data?.name ?? '';
        this.nameDraft = this.workflowName;
        this.renameError = '';
        this.editing = true;
        this.focusRename(true);
    },
    focusRename(select = false) {
        this.$nextTick(() => {
            if (!this.editing) return;
            this.$refs.name?.focus();
            if (select) this.$refs.name?.select();
        });
    },
    updateRename(value) {
        this.nameDraft = value;
        this.renameError = '';
        // The title is part of the same browser draft as the graph. Save always
        // sees the latest keystroke, even before blur or while a form is open.
        if (this.workflowNameWire.data.name !== value) this.workflowNameWire.$set('data.name', value, false);
    },
    commitRename() {
        if (!this.editing) return true;
        const name = this.nameDraft.trim();
        if (!name || [...name].length > 255) {
            this.renameError = 'Введите название от 1 до 255 символов.';
            return false;
        }
        if (this.workflowNameWire.data.name !== name) this.workflowNameWire.$set('data.name', name, false);
        this.nameDraft = name;
        this.renameError = '';
        this.editing = false;
        return true;
    },
    cancelRename() {
        if (!this.editing) return;
        if (this.workflowNameWire.data.name !== this.originalName) this.workflowNameWire.$set('data.name', this.originalName, false);
        this.nameDraft = this.originalName;
        this.renameError = '';
        this.editing = false;
        this.$nextTick(() => this.$refs.title?.focus());
    },
    finishBeforeSave(event) {
        if (this.commitRename()) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        this.focusRename();
    },
});

const workflowEditorDrafts = new Map();
const workflowEditorDraftReady = new Map();
const workflowEditorCanvases = new WeakMap();
let workflowEditorMounted;
window.workflowDraftFor = wire => workflowEditorMounted?.[wire?.$id] ? workflowEditorDrafts.get(wire.$id) : undefined;
window.workflowEditorWire = wire => window.workflowDraftFor(wire)?.wire || wire;
window.workflowEditorCall = (wire, method, ...params) => {
    if (!window.workflowDraftFor(wire) && workflowEditorDraftReady.has(wire?.$id)) {
        return workflowEditorDraftReady.get(wire.$id).then(() => window.workflowEditorCall(wire,method,...params));
    }
    const draft = window.workflowDraftFor(wire);
    try { return Promise.resolve(draft?.[method] ? draft[method](...params) : wire[method](...params)); }
    catch (error) { return Promise.reject(error); }
};

window.workflowWorkbench = () => ({
    preparingEditor: false,
    editorLoadFailed: false,
    get hasUnsavedChanges() {
        const saved = this.$wire?.savedWorkflowEditorState;
        if (!saved) return true;
        const wire = window.workflowEditorWire(this.$wire);
        const state = {
            name: wire.data?.name ?? '',
            definition: {...wire.definition, trigger: wire.trigger, actions: wire.workflowActions},
        };
        // These two fields are dictionaries. PHP serializes an empty dictionary
        // as [], while canvas layout refreshes create {}. They are the same state.
        // Do not coerce node payloads: arrays and objects there mean different things.
        const absoluteLayout = Boolean(saved.definition?.canvas_positions);
        const editorState = value => ({...value, definition: {...value.definition,
            // Absolute card coordinates survive local deletion and later DOM
            // flattening. Relative translations are derived once this is saved.
            canvas_layout: absoluteLayout ? undefined : {...value.definition?.canvas_layout},
            canvas_positions: absoluteLayout ? value.definition?.canvas_positions : undefined,
            canvas_edge_routes: {...value.definition?.canvas_edge_routes},
        }});
        // Ignore object key ordering, but preserve action/branch order and values.
        const stable = value => Array.isArray(value) ? value.map(stable)
            : value && typeof value === 'object' ? Object.fromEntries(Object.keys(value).sort().map(key => [key, stable(value[key])])) : value;
        const mounted = this.$wire.mountedActions?.[0];
        if (Object.keys(this.$wire.workflowInspectorDrafts || {}).length) return true;
        if (['configureWorkflowAction', 'configureTrigger'].includes(mounted?.name) && this.$wire.workflowInspectorInitialData !== null
            && JSON.stringify(stable(mounted.data)) !== JSON.stringify(stable(this.$wire.workflowInspectorInitialData))) return true;
        return JSON.stringify(stable(editorState(state))) !== JSON.stringify(stable(editorState(saved)));
    },

    initWorkbench() {
        this.$nextTick(() => this.syncEditorHeight());
        const root = this.$el;
        const catalog = root.querySelector('[data-workflow-draft-catalog]');
        if (catalog) {
            const wire = this.$wire;
            this.preparingEditor = !!catalog.dataset.workflowAssets &&
                !(workflowAssets?.url === catalog.dataset.workflowAssets && workflowAssets.loaded);
            workflowEditorMounted ??= window.Alpine.reactive({});
            const ready = Promise.all([import('./workflow-editor-draft.mjs'), loadWorkflowAssets(catalog.dataset.workflowAssets)])
                .then(([{installWorkflowEditorDraft}, assets]) => {
                    if (!root.isConnected) return;
                    const draft = installWorkflowEditorDraft(wire, root, () => workflowEditorCanvases.get(root), assets);
                    workflowEditorDrafts.set(wire.$id, draft);
                    workflowEditorMounted[wire.$id] = true;
                    // A cached canvas may still contain cards added or removed
                    // locally. Reconcile it with the signed Livewire snapshot.
                    if (catalog.hasAttribute('data-workflow-history')) draft.render();
                }).catch(() => {
                    if (root.isConnected) this.editorLoadFailed = true;
                }).finally(() => {
                    if (workflowEditorDraftReady.get(wire.$id) === ready) workflowEditorDraftReady.delete(wire.$id);
                    this.preparingEditor = false;
                });
            workflowEditorDraftReady.set(wire.$id, ready);
        }
    },

    destroy() {
        const id = this.$wire?.$id;
        workflowEditorDrafts.get(id)?.destroy?.();
        if (workflowEditorMounted) delete workflowEditorMounted[id];
        workflowEditorDrafts.delete(id);
        workflowEditorDraftReady.delete(id);
    },

    syncEditorHeight() {
        const page = this.$el.closest('.workflow-editor-page');

        if (page) {
            page.style.setProperty('--workflow-page-top', `${Math.max(0, page.getBoundingClientRect().top)}px`);
        }
    },
});

const workflowCanvasMorphLayouts = new WeakMap();
const isSwitchPort = port => port === 'fallback' || /^case_[\w-]+$/.test(port);
const switchPortSelected = (source, port) => source?.status === 'skipped' ? port === 'fallback'
    : ['completed', 'success'].includes(source?.status) && port === source.output?.port;

window.workflowNodeCanvas = (layoutKey = 'clever.workflow.layout.v2:draft', initialLayout = null, initialEdgeRoutes = null, initialCoordinates = null, initialAreas = null, readOnly = false) => ({
    // The routed editor and replay views share canvas geometry.
    clientWire: null,
    get editorWire() { return this.clientWire || window.workflowDraftFor?.(this.$wire)?.adapter || this.$wire; },
    layoutKey,
    initialLayout,
    initialEdgeRoutes,
    initialCoordinates,
    initialAreas,
    readOnly,
    areaDrag: null,
    positions: {},
    edgeRoutes: {},
    routeDrag: null,
    scale: 1,
    translateX: 0,
    translateY: 0,
    canvasPan: null,
    pointerId: null,
    pointerStartX: 0,
    pointerStartY: 0,
    draggingNodeId: null,
    draggingNodeElement: null,
    nodeStartX: 0,
    nodeStartY: 0,
    nodeDragMoved: false,
    suppressClickUntil: 0,
    suppressedNodeId: null,
    refreshFrame: null,
    settleFrame: null,
    mutationObserver: null,
    resizeObserver: null,
    observedGeometry: null,
    observedStage: null,
    releaseMorphHook: null,
    releaseBeforeMorphHook: null,
    pendingCardPositions: {},
    layoutSavePending: false,
    pasting: false,
    executionState: null,
    connecting: null,
    connectionTargetId: null,
    pendingConnections: [],
    nextConnectionId: 0,
    connectionError: '',
    connectionCursor: null,
    connectionDragOrigin: null,
    selectedEdge: null,
    pendingEdgeDrag: null,
    suppressEdgeClickUntil: 0,
    selectedNodeIds: [],
    selectionBox: null,
    selectionOrigin: null,
    groupDragOrigins: {},
    groupDragPoints: {},
    pendingInsertion: null,
    pendingDropPosition: null,
    pendingTriggerPosition: null,
    draftPositions: null,
    initialized: false,

    // Areas are canvas annotations, never nodes or execution graph members.
    canvasAreas() {
        const areas = this.initialAreas ?? this.editorWire?.definition?.canvas_areas ?? [];
        if (!Array.isArray(areas)) return [];
        const ids = new Set();
        return areas.slice(0, 100).filter(area => {
            if (!area || typeof area.id !== 'string' || !/^[a-zA-Z0-9_-]{1,100}$/.test(area.id) || ids.has(area.id)
                || typeof area.title !== 'string' || !['x','y','width','height'].every(key => Number.isFinite(area[key]))
                || Math.abs(area.x) > 100000 || Math.abs(area.y) > 100000
                || area.width < 240 || area.height < 160 || area.width > 20000 || area.height > 20000) return false;
            ids.add(area.id);
            return true;
        }).map(area => ({id:area.id, title:area.title.slice(0, 120), x:area.x, y:area.y, width:area.width, height:area.height}));
    },

    setCanvasAreas(areas) {
        if (this.initialAreas !== null || !this.editorWire?.definition) return;
        // Update the local Livewire draft immediately, send only on normal Save.
        this.editorWire.$set('definition.canvas_areas', areas, false);
    },

    addCanvasArea() {
        const areas = this.canvasAreas();
        const stage = this.$refs.stage?.getBoundingClientRect();
        const viewport = this.$refs.viewport?.getBoundingClientRect();
        if (!stage || !viewport || areas.length >= 100) return;
        const bounded = value => Math.max(-100000, Math.min(100000, this.snapCoordinate(value)));
        const id = 'area_' + (window.crypto?.randomUUID?.() || Date.now().toString(36) + Math.random().toString(36).slice(2));
        this.setCanvasAreas([...areas, {id, title:'Новый этап',
            x:bounded((viewport.left + viewport.width / 2 - stage.left) / this.scale - 320),
            y:bounded((viewport.top + viewport.height / 2 - stage.top) / this.scale - 180), width:640, height:360}]);
        this.$nextTick(() => {
            const input = this.$refs.stage.querySelector(`[data-workflow-area-id="${id}"] input`);
            input?.focus({preventScroll:true});
            input?.select();
        });
    },

    renameCanvasArea(id, title, finish = true) {
        const value = finish ? title.trim().slice(0, 120) || 'Новый этап' : title.slice(0, 120);
        this.setCanvasAreas(this.canvasAreas().map(area => area.id === id ? {...area, title:value} : area));
    },

    removeCanvasArea(id) {
        this.setCanvasAreas(this.canvasAreas().filter(area => area.id !== id));
    },

    areaStyle(area) {
        return `left:${area.x}px;top:${area.y}px;width:${area.width}px;height:${area.height}px`;
    },

    startAreaDrag(id, event, resize = false) {
        if (this.initialAreas !== null || event.button !== 0 || this.connecting || this.routeDrag) return;
        const area = this.canvasAreas().find(item => item.id === id);
        if (!area) return;
        event.preventDefault();
        this.areaDrag = {id, resize, original:{...area}, x:event.clientX, y:event.clientY, pointerId:event.pointerId};
        this.$refs.viewport?.setPointerCapture?.(event.pointerId);
    },

    moveAreaDrag(event) {
        const drag = this.areaDrag;
        if (!drag || drag.pointerId !== event.pointerId) return;
        const dx = (event.clientX - drag.x) / this.scale, dy = (event.clientY - drag.y) / this.scale;
        const clamp = (value, min, max) => Math.max(min, Math.min(max, this.snapCoordinate(value)));
        const geometry = drag.resize
            ? {width:clamp(drag.original.width + dx, 240, 20000), height:clamp(drag.original.height + dy, 160, 20000)}
            : {x:clamp(drag.original.x + dx, -100000, 100000), y:clamp(drag.original.y + dy, -100000, 100000)};
        this.setCanvasAreas(this.canvasAreas().map(area => area.id === drag.id ? {...area, ...geometry} : area));
    },

    stopAreaDrag(cancel = false) {
        const drag = this.areaDrag;
        if (!drag) return;
        if (cancel) this.setCanvasAreas(this.canvasAreas().map(area => area.id === drag.id ? {...area,
            x:drag.original.x, y:drag.original.y, width:drag.original.width, height:drag.original.height} : area));
        this.areaDrag = null;
        this.$refs.viewport?.releasePointerCapture?.(drag.pointerId);
    },

    areaKeyboard(id, event, resize = false) {
        const directions = {ArrowLeft:[-1,0], ArrowRight:[1,0], ArrowUp:[0,-1], ArrowDown:[0,1]};
        if (!directions[event.key] || this.initialAreas !== null) return;
        event.preventDefault();
        event.stopPropagation();
        const [dx,dy] = directions[event.key].map(value => value * (event.shiftKey ? 80 : 8));
        this.setCanvasAreas(this.canvasAreas().map(area => area.id !== id ? area : {...area, ...(resize
            ? {width:Math.max(240, Math.min(20000, area.width + dx)), height:Math.max(160, Math.min(20000, area.height + dy))}
            : {x:Math.max(-100000, Math.min(100000, area.x + dx)), y:Math.max(-100000, Math.min(100000, area.y + dy))})}));
    },

    canvasActions(steps = this.editorWire?.workflowActions || []) {
        return steps.flatMap(step => [step, ...this.canvasActions(step.config?.true_actions || []), ...this.canvasActions(step.config?.false_actions || [])]);
    },

    canvasAction(id) {
        return this.canvasActions().find(step => String(step.id) === String(id));
    },

    switchOutputs(node) {
        if (node?.type !== 'workflow_switch') return [];
        const labels = window.workflowDraftFor?.(this.$wire)?.switchLabels(node) ?? {};
        return Object.entries(labels).map(([id, label]) => ({id, label, sourceId:'action:' + node.id}));
    },

    canvasTrigger(id) {
        return id === 'trigger' ? this.editorWire?.trigger
            : this.editorWire?.definition?.additional_triggers?.find(start => start.id === id);
    },

    toggleCanvasTrigger(id) {
        const start = this.canvasTrigger(id);
        if (!start) return;
        const updated = {...JSON.parse(JSON.stringify(start)), disabled: !start.disabled};
        if (id === 'trigger') {
            this.editorWire.$set('trigger', updated, false);
            if (!window.workflowDraftFor?.(this.$wire)) this.editorWire.$set('definition.trigger', updated, false);
        } else {
            this.editorWire.$set('definition.additional_triggers', this.editorWire.definition.additional_triggers.map(node => node.id === id ? updated : node), false);
        }
    },

    toggleCanvasAction(id) {
        const actions = JSON.parse(JSON.stringify(this.editorWire.workflowActions));
        const action = this.canvasActions(actions).find(step => String(step.id) === String(id));
        if (!action) return;
        action.disabled = !action.disabled;
        this.editorWire.$set('workflowActions', actions, false);
        if (!window.workflowDraftFor?.(this.$wire)) this.editorWire.$set('definition.actions', actions, false);
    },

    async removeCanvasAction(id) {
        if (!this.canvasAction(id)) return;
        await window.workflowEditorCall(this.$wire, 'removeWorkflowAction', id);
        const nodeId = 'action:' + id;
        delete this.positions[nodeId];
        this.selectedNodeIds = this.selectedNodeIds.filter(selected => selected !== nodeId);
        this.cancelConnection();
        this.$nextTick(() => this.scheduleGraphRefreshAfterPaint());
    },

    canvasEdges(initialEdges, startIds) {
        if (window.workflowDraftFor?.(this.$wire)) startIds = [
            ...(this.editorWire.trigger ? ['trigger'] : []), ...(this.editorWire.definition.additional_triggers || []).map(node => node.id),
        ];
        let connections = this.editorWire?.definition?.connections;
        if (!Array.isArray(connections) && !this.pendingConnections.length) return initialEdges.filter(edge => !edge.branch);
        connections = Array.isArray(connections) ? [...connections] : initialEdges.filter(edge => edge.targetId && !edge.branch);
        for (const pending of this.pendingConnections) {
            connections = connections.filter(edge => !(edge.sourceId === pending.sourceId && edge.sourcePort === pending.sourcePort && [pending.targetId, pending.replaceTarget].includes(edge.targetId)));
            connections.push({sourceId:pending.sourceId, sourcePort:pending.sourcePort, targetId:pending.targetId});
        }
        const nodes = Object.fromEntries(this.canvasActions().map(step => ['action:' + step.id, step]));
        const returns = new Set();
        const isLoop = id => nodes[id]?.type === 'workflow_loop';
        const reach = (pending, edges, stop = null, opaqueLoops = false) => {
            const seen = new Set();
            while (pending.length) {
                const id = pending.pop();
                if (id === stop || seen.has(id)) continue;
                seen.add(id);
                edges.filter(edge => edge.sourceId === id && (!opaqueLoops || !isLoop(id) || edge.sourcePort === 'done')).forEach(edge => pending.push(edge.targetId));
            }
            return seen;
        };
        Object.keys(nodes).filter(isLoop).forEach(id => {
            const body = reach(connections.filter(edge => edge.sourceId === id && edge.sourcePort === 'each').map(edge => edge.targetId), connections, id, true);
            connections.forEach((edge, index) => {
                if (edge.targetId === id && body.has(edge.sourceId) && (!isLoop(edge.sourceId) || edge.sourcePort === 'done')) returns.add(index);
            });
        });
        const forward = connections.filter((_, index) => !returns.has(index));
        const edges = connections.map((edge, index) => {
            const loopReturn = returns.has(index);
            let loopFeedback = false;
            if (!loopReturn && isLoop(edge.sourceId) && edge.sourcePort === 'done') {
                const next = reach([edge.targetId], forward.filter(item => item !== edge));
                loopFeedback = next.has(edge.sourceId) || connections.some((item, i) => returns.has(i) && item.targetId === edge.sourceId && next.has(item.sourceId))
                    || connections.some(item => item.sourceId === edge.sourceId && item.sourcePort === 'each' && item.targetId === edge.targetId);
            }
            return {...edge, loopReturn, loopFeedback};
        });
        const allNodes = {...Object.fromEntries(startIds.map(id => [id, {type:'trigger'}])), ...nodes};
        Object.entries(allNodes).forEach(([id, node]) => {
            const ports = node.type === 'workflow_switch' ? this.switchOutputs(node).map(branch => branch.id)
                : node.type === 'workflow_error' ? [] : node.type === 'workflow_loop' ? ['each','done']
                : ['condition','control-condition'].includes(node.type) ? ['yes','no'] : ['output'];
            ports.forEach(port => {
                if (!edges.some(edge => edge.sourceId === id && edge.sourcePort === port)) edges.push({sourceId:id,sourcePort:port,targetId:null});
            });
        });
        return edges;
    },

    // Both placement and the backdrop use canvas coordinates, not screen pixels.
    gridSpacing: 20,
    snapCoordinate(value) {
        const step = this.gridSpacing / 2;
        return Math.round(value / step) * step;
    },

    snapEdgeCoordinate(value) {
        // Route handles land on the actual visible dots. Leave the existing
        // half-cell node and area placement grid unchanged.
        return Math.max(-100000, Math.min(100000, Math.round(value / this.gridSpacing) * this.gridSpacing)) || 0;
    },

    gridTransform() {
        const scale = this.scale || 1;
        const x = (this.$refs.stage?.offsetLeft || 0) + this.translateX;
        const y = (this.$refs.stage?.offsetTop || 0) + this.translateY;
        // Keep vector dots in world coordinates. Resizing CSS background tiles
        // rounds fractional pitches independently of the transformed node layer.
        // The tile-centred dot represents world (0, 0); never wrap the pan offset.
        return `translate(${x} ${y}) scale(${scale}) translate(${-this.gridSpacing / 2} ${-this.gridSpacing / 2})`;
    },

    gridOpacity() {
        return Math.min(1, ((this.scale || 1) / 0.35) ** 2);
    },

    cardPositions() {
        const rect = this.$refs.stage?.getBoundingClientRect?.();
        if (!rect || rect.width === 0 || rect.height === 0) return {};
        return Object.fromEntries(this.nodeElements().flatMap(node => {
            const card = node.querySelector('[data-workflow-node-card]') || node;
            const box = card.getBoundingClientRect?.();
            if (!box || box.width === 0 || box.height === 0) return [];
            // A card's hover/focus lift is decoration, not a saved coordinate.
            const matrix = card !== node ? window.getComputedStyle?.(card).transform?.match(/^matrix\(([^)]+)\)$/)?.[1].split(',').map(Number) : null;
            const x = (box.left - rect.left) / this.scale - (matrix?.[4] || 0);
            const y = (box.top - rect.top) / this.scale - (matrix?.[5] || 0);
            return Number.isFinite(x) && Number.isFinite(y) ? [[node.dataset.workflowNodeId, {x, y}]] : [];
        }));
    },

    captureCardPositions() {
        // Recover client-owned styles if a preceding update removed them.
        this.applyNodePositions();
        return {
            ...(this.initialCoordinates ?? this.editorWire?.definition?.canvas_positions),
            ...this.cardPositions(),
            ...this.pendingCardPositions,
        };
    },

    restoreCardPositions(desired = this.pendingCardPositions) {
        const actual = this.cardPositions();
        const expected = this.draftNodeIds();
        const pending = {};
        let changed = false;
        Object.entries(desired || {}).forEach(([id, point]) => {
            if (!Number.isFinite(point?.x) || !Number.isFinite(point?.y)) return;
            if (!actual[id]) {
                if (!expected || expected.has(id)) pending[id] = point;
                return;
            }
            const dx = point.x - actual[id].x, dy = point.y - actual[id].y;
            if (Math.abs(dx) < 0.01 && Math.abs(dy) < 0.01) return;
            const offset = this.positions[id] || {x:0,y:0};
            this.positions[id] = {x:offset.x+dx,y:offset.y+dy};
            changed = true;
        });
        this.pendingCardPositions = pending;
        if (changed) this.applyNodePositions();
        if (changed || this.layoutSavePending) this.saveNodeLayout();
        return changed;
    },

    canvasClipboardTarget(event) {
        return !event.defaultPrevented && this.$el?.isConnected && this.$el.getClientRects?.().length !== 0 &&
            !this.layoutKey.includes(':replay:') && !this.$wire?.debugOpen &&
            !event.target?.closest?.('input, textarea, select, [contenteditable]:not([contenteditable="false"]), [role="textbox"], [role="dialog"]');
    },

    undoShortcut(event) {
        if (!(event.ctrlKey || event.metaKey) || event.altKey || event.shiftKey || event.repeat || !this.canvasClipboardTarget(event)) return;
        const key = (event.code || event.key).toLowerCase();
        if (key !== 'keyz' && key !== 'z') return;
        const draft = window.workflowDraftFor?.(this.$wire);
        if (!draft || this.draggingNodeId || this.pasting || this.areaDrag || this.routeDrag || this.connecting || !draft.undoStack.length) return;
        event.preventDefault();
        try { draft.undo(); }
        catch (error) { this.connectionError = workflowErrorMessage(error, 'Не удалось отменить действие.'); }
    },

    clipboardNotice(title, failure = false) {
        if (!window.FilamentNotification) {
            if (failure) this.connectionError = title;
            return;
        }
        const notice = new window.FilamentNotification().title(title);
        if (failure) notice.danger();
        else notice.success().body('Вставьте на полотне через Ctrl+V или ⌘V. Подключения и секреты не переносятся.');
        notice.send();
    },

    async copyCanvasNode(id) {
        if (this.layoutKey.includes(':replay:') || this.$wire?.debugOpen) return;
        const draft = window.workflowDraftFor?.(this.$wire);
        try {
            const text = draft?.exportClipboard([id], this.cardPositions());
            if (!text) return;
            await window.navigator.clipboard.writeText(text);
            this.clipboardNotice('Нода скопирована');
        } catch { this.clipboardNotice('Не удалось скопировать ноду в буфер.', true); }
    },

    copyCanvasSelection(event) {
        if (!this.canvasClipboardTarget(event) || !event.clipboardData || !this.selectedNodeIds.length || window.getSelection?.()?.isCollapsed === false) return;
        try {
            const text = window.workflowDraftFor?.(this.$wire)?.exportClipboard(this.selectedNodeIds, this.cardPositions());
            if (!text) return;
            event.clipboardData.setData('text/plain', text);
            event.preventDefault();
            this.clipboardNotice(this.selectedNodeIds.length === 1 ? 'Нода скопирована' : 'Ноды скопированы');
        } catch (error) { this.clipboardNotice(workflowErrorMessage(error, 'Не удалось скопировать ноды.'), true); }
    },

    async pasteCanvasClipboard(event) {
        if (!this.canvasClipboardTarget(event) || !event.clipboardData || this.pasting) return;
        const draft = window.workflowDraftFor?.(this.$wire);
        if (!draft) return;
        try {
            const clipboard = draft.readClipboard(event.clipboardData.getData('text/plain'));
            if (!clipboard) return;
            event.preventDefault();
            this.pasting = true;
            const map = draft.pasteClipboard(clipboard);
            await this.$nextTick();
            await new Promise(resolve => window.requestAnimationFrame(resolve));
            this.applyNodePositions();
            this.centerCopiedNodes(map, clipboard.positions);
        } catch (error) {
            event.preventDefault();
            this.clipboardNotice(workflowErrorMessage(error, 'Не удалось вставить ноды.'), true);
        } finally {
            this.pasting = false;
        }
    },

    placeCopiedNodes(detail) {
        this.$nextTick(() => window.requestAnimationFrame(() => {
            this.centerCopiedNodes(detail.map, this.cardPositions());
        }));
    },

    centerCopiedNodes(map, sourcePositions) {
        const points = Object.fromEntries(Object.entries(map || {}).filter(([id]) => sourcePositions[id])
            .map(([oldId, newId]) => [newId, sourcePositions[oldId]]));
        this.centerNodeGroup(points);
    },

    centerNodeGroup(points) {
        const viewport = this.$refs.viewport?.getBoundingClientRect();
        const stage = this.$refs.stage?.getBoundingClientRect();
        const measurable = this.nodeElements().map(node => ({
            id:node.dataset.workflowNodeId, point:points[node.dataset.workflowNodeId],
            box:node.querySelector('[data-workflow-node-card]')?.getBoundingClientRect(),
        })).filter(card => card.box);
        const cards = measurable.filter(card => card.point);
        if (!viewport || !stage || !cards.length) return;
        const left = Math.min(...cards.map(c => c.point.x)), top = Math.min(...cards.map(c => c.point.y));
        const right = Math.max(...cards.map(c => c.point.x+c.box.width/this.scale));
        const bottom = Math.max(...cards.map(c => c.point.y+c.box.height/this.scale));
        const dx = this.snapCoordinate((viewport.left+viewport.width/2-stage.left)/this.scale - (right-left)/2) - left;
        const dy = this.snapCoordinate((viewport.top+viewport.height/2-stage.top)/this.scale - (bottom-top)/2) - top;
        // Repeated paste and detached creation share the viewport center. Move
        // the whole new group to a nearby free slot, never the existing cards.
        const occupied = measurable.filter(c => !c.point).map(({box}) => ({
            x:(box.left-stage.left)/this.scale, y:(box.top-stage.top)/this.scale,
            width:box.width/this.scale, height:box.height/this.scale,
        }));
        const overlaps = (x,y) => cards.some(c => occupied.some(other =>
            c.point.x+dx+x < other.x+other.width+16 && c.point.x+dx+x+c.box.width/this.scale+16 > other.x &&
            c.point.y+dy+y < other.y+other.height+16 && c.point.y+dy+y+c.box.height/this.scale+16 > other.y));
        let offsetX = 0, offsetY = 0;
        if (overlaps(0,0)) {
            const roomX = (viewport.width/this.scale - (right-left))/2;
            const roomY = (viewport.height/this.scale - (bottom-top))/2;
            search: for (let n = 1; n <= 3; n++) {
                for (const [x,y] of [[160,0],[-160,0],[0,180],[0,-180],[160,180],[-160,180],[160,-180],[-160,-180]]) {
                    if (Math.abs(n*x) > roomX || Math.abs(n*y) > roomY || overlaps(n*x,n*y)) continue;
                    offsetX = n*x;
                    offsetY = n*y;
                    break search;
                }
            }
        }
        this.restoreCardPositions(Object.fromEntries(cards.map(c => [c.id, {x:c.point.x+dx+offsetX,y:c.point.y+dy+offsetY}])));
        this.selectedNodeIds = cards.map(c => c.id);
        this.applyNodeSelection();
        this.scheduleGraphRefreshAfterPaint();
    },

    captureTriggerAdd() {
        const stage = this.$refs.stage?.getBoundingClientRect();
        const slot = this.$refs.stage?.querySelector?.('[data-workflow-start-add] [data-workflow-empty-start]')?.getBoundingClientRect();
        if (!stage || !slot) return;
        this.pendingTriggerPosition = {x:(slot.left-stage.left)/this.scale,y:(slot.top-stage.top)/this.scale};
    },

    nextTriggerPosition(excludeId = null, positions = this.cardPositions()) {
        const starts = this.nodeElements().filter(node => node.dataset.workflowNodeId?.startsWith('trigger')
            && node.dataset.workflowNodeId !== excludeId && node.querySelector('[data-workflow-node-card]'));
        const last = starts.map(node => positions[node.dataset.workflowNodeId]).filter(Boolean)
            .sort((a, b) => b.y - a.y)[0];
        return last ? {x:last.x,y:last.y+220} : null;
    },

    freeTriggerPosition(point, excludeId = null, positions = this.cardPositions()) {
        const candidate = {x:this.snapCoordinate(point.x),y:this.snapCoordinate(point.y)};
        for (let attempt = 0; attempt < 100; attempt++) {
            const occupied = Object.entries(positions).some(([id, other]) => id !== excludeId
                && Math.abs(other.x-candidate.x) < 216 && Math.abs(other.y-candidate.y) < 190);
            if (!occupied) break;
            candidate.y += 220;
        }
        return candidate;
    },

    separateOverlappingTriggers() {
        const positions = this.cardPositions();
        const starts = this.nodeElements().filter(node => node.dataset.workflowNodeId?.startsWith('trigger')
            && node.querySelector('[data-workflow-node-card]'));
        const occupied = Object.fromEntries(Object.entries(positions).filter(([id]) => !id.startsWith('trigger')));
        const desired = {...positions};
        let changed = false;
        starts.forEach((node, index) => {
            const id = node.dataset.workflowNodeId;
            if (!positions[id]) return;
            // Keep the first start in place, then repair only overlapping starts.
            const collision = Object.values(occupied).some(other => Math.abs(other.x-positions[id].x) < 216
                && Math.abs(other.y-positions[id].y) < 190);
            const point = index === 0 || !collision ? positions[id] : this.freeTriggerPosition(positions[id], id, occupied);
            desired[id] = point;
            occupied[id] = point;
            if (point.x !== positions[id].x || point.y !== positions[id].y) changed = true;
        });
        if (changed) this.restoreCardPositions(desired);
    },

    captureInsertion(sourceId, targetId, dropPosition = null) {
        const stage = this.$refs.stage;
        if (!stage) return;
        const nodes = this.cardPositions();
        const controls = Array.from(stage.querySelectorAll('[data-workflow-edge-target]'));
        const backward = e => e.dataset.workflowLoopReturn === 'true' || e.dataset.workflowLoopFeedback === 'true';
        const connection = controls.filter(e => e.dataset.workflowEdgeSource === sourceId && e.dataset.workflowEdgeTarget === targetId);
        const loopReturn = connection.some(e => e.dataset.workflowLoopReturn === 'true');
        const feedback = connection.some(backward);
        const edges = controls.filter(e => !backward(e)).map(e => ({source:e.dataset.workflowEdgeSource,target:e.dataset.workflowEdgeTarget}));
        this.pendingInsertion = {sourceId,targetId,nodes,edges,dropPosition,feedback,loopReturn};
    },

    placeInsertedNode(detail) {
        const before = this.pendingInsertion;
        this.pendingInsertion = null;
        if (!before || before.sourceId !== detail.sourceId || before.targetId !== detail.targetId) return;
        this.$nextTick(() => window.requestAnimationFrame(() => {
            const draft = window.workflowDraftFor?.(this.$wire);
            if (draft && !this.canvasAction(detail.nodeId.slice(7))) return;
            const source = before.nodes[detail.sourceId];
            if (!source) return;
            const desired = {...before.nodes};
            // Shorten default connector gaps by 20%; the 96px cards keep their size.
            const spacing = 96+(288-96)*.8;
            let branchDirection = ['yes','done'].includes(detail.sourcePort) ? -1 : ['no'].includes(detail.sourcePort) ? 1 : 0;
            if (isSwitchPort(detail.sourcePort)) {
                const outputs = this.switchOutputs(this.canvasAction(detail.sourceId.slice(7)));
                const index = outputs.findIndex(branch => branch.id === detail.sourcePort);
                if (index >= 0) branchDirection = index - (outputs.length - 1) / 2;
            }
            // A return-edge insertion extends the body; only its final node returns to the loop.
            const inserted = before.loopReturn
                ? {x:source.x+spacing,y:source.y+branchDirection*240*.8}
                : before.feedback
                    ? {x:(source.x + (before.nodes[detail.targetId]?.x ?? source.x)) / 2,y:Math.max(...Object.values(desired).map(p=>p.y))+180}
                : !before.nodes[detail.targetId] && branchDirection
                    ? {x:source.x+spacing,y:source.y+branchDirection*240*.8}
                    : {x:source.x+spacing,y:before.nodes[detail.targetId]?.y ?? source.y};
            if (before.dropPosition) {
                const node = this.nodeElements().find(node => node.dataset.workflowNodeId === detail.nodeId);
                const box = node?.querySelector('[data-workflow-node-card]')?.getBoundingClientRect();
                inserted.x = before.dropPosition.x - (box?.width ?? 96 * this.scale) / this.scale / 2;
                inserted.y = before.dropPosition.y - (box?.height ?? 96 * this.scale) / this.scale / 2;
            }
            const downstream = new Set();
            const queue = detail.targetId && !before.feedback ? [detail.targetId] : [];
            while (queue.length) {
                const id = queue.shift();
                if (downstream.has(id) || id === detail.sourceId) continue;
                downstream.add(id);
                before.edges.filter(e=>e.source===id).forEach(e=>queue.push(e.target));
            }
            // Keep unrelated nodes where the user put them; make room downstream.
            const target = desired[detail.targetId];
            const shift = target && !before.dropPosition ? Math.max(0, inserted.x+spacing-target.x) : 0;
            downstream.forEach(id => { if(desired[id]) desired[id] = {...desired[id],x:desired[id].x+shift}; });
            while (!before.dropPosition && Object.values(desired).some(p=>Math.abs(p.x-inserted.x)<144 && Math.abs(p.y-inserted.y)<144)) {
                if (before.loopReturn) inserted.x += spacing;
                else inserted.y += !before.nodes[detail.targetId] && branchDirection < 0 ? -180 : 180;
            }
            inserted.x = this.snapCoordinate(inserted.x);
            inserted.y = this.snapCoordinate(inserted.y);
            desired[detail.nodeId] = inserted;
            draft?.rememberInsertionPlacement(detail.nodeId, before.nodes, desired);
            this.restoreCardPositions(desired);
            this.scheduleGraphRefreshAfterPaint();
        }));
    },

    placeCreatedNode(detail) {
        this.pendingInsertion = null;
        const point = this.pendingDropPosition;
        this.pendingDropPosition = null;
        const triggerPosition = this.pendingTriggerPosition;
        this.pendingTriggerPosition = null;
        this.$nextTick(() => window.requestAnimationFrame(() => {
            const draft = window.workflowDraftFor?.(this.$wire);
            if (draft && !(detail.nodeId.startsWith('trigger') ? this.canvasTrigger(detail.nodeId) : this.canvasAction(detail.nodeId.slice(7)))) return;
            if (detail.nodeId?.startsWith('trigger')) {
                const card = this.nodeElements().find(node => node.dataset.workflowNodeId === detail.nodeId)
                    ?.querySelector('[data-workflow-node-card]')?.getBoundingClientRect();
                const positions = this.cardPositions();
                const desired = triggerPosition || (point ? {
                    x:point.x-(card?.width ?? 96*this.scale)/this.scale/2,
                    y:point.y-(card?.height ?? 96*this.scale)/this.scale/2,
                } : this.nextTriggerPosition(detail.nodeId, positions));
                if (!desired) return this.centerNodeGroup({[detail.nodeId]:{x:0,y:0}});
                this.restoreCardPositions({...positions,
                    [detail.nodeId]:this.freeTriggerPosition(desired, detail.nodeId, positions)});
                this.selectedNodeIds = [detail.nodeId];
                this.applyNodeSelection();
                this.scheduleGraphRefreshAfterPaint();
                return;
            }
            if (!point) return this.centerNodeGroup({[detail.nodeId]:{x:0,y:0}});
            const card = this.nodeElements().find(node => node.dataset.workflowNodeId === detail.nodeId)?.querySelector('[data-workflow-node-card]')?.getBoundingClientRect();
            this.restoreCardPositions({...this.cardPositions(), [detail.nodeId]: {
                x: this.snapCoordinate(point.x - (card?.width ?? 96 * this.scale) / this.scale / 2),
                y: this.snapCoordinate(point.y - (card?.height ?? 96 * this.scale) / this.scale / 2),
            }});
            this.scheduleGraphRefreshAfterPaint();
        }));
    },

    openCanvasPalette(event) {
        if (event.target.closest('button, input, textarea, select, a, [data-workflow-node-card], .workflow-node-edge')) return;
        const stage = this.$refs.stage?.getBoundingClientRect();
        if (!stage) return;
        event.preventDefault();
        this.pendingInsertion = null;
        this.pendingDropPosition = {x: (event.clientX - stage.left) / this.scale, y: (event.clientY - stage.top) / this.scale};
        this.preparePalette(null, {x: event.clientX, y: event.clientY});
    },
    preparePalette(connection, anchor = null) {
        // Keep the draft on the client; browsing and opening the menu do not
        // round-trip or morph the canvas. The insertion request validates it.
        this.editorWire.$set('insertConnection', connection, false);
        ['insertActionPath', 'insertActionIndex', 'targetPath'].forEach(key => this.editorWire.$set(key, null, false));
        window.dispatchEvent(new CustomEvent('workflow-node-library-open', {detail: {mode: 'action', anchor}}));
    },

    selectionStyle() {
        const b = this.selectionBox;
        return b ? `left:${b.x}px;top:${b.y}px;width:${b.width}px;height:${b.height}px` : '';
    },

    clearNodeSelection() {
        this.selectedNodeIds = [];
        this.selectionBox = null;
        this.selectionOrigin = null;
        this.applyNodeSelection();
    },

    applyNodeSelection() {
        this.nodeElements().forEach(node => {
            const selected = this.selectedNodeIds.includes(node.dataset.workflowNodeId);
            const card = node.querySelector('[data-workflow-node-card]');
            if (card && card.classList.contains('workflow-node-card--selected') !== selected) card.classList.toggle('workflow-node-card--selected', selected);
        });
    },

    startEdgeControlDrag(sourceId, sourcePort, targetId, event) {
        if (event.button !== 0) return;
        event.preventDefault();
        this.$refs.viewport?.setPointerCapture?.(event.pointerId);
        this.pendingEdgeDrag = {sourceId, sourcePort, targetId, pointerId: event.pointerId, x: event.clientX, y: event.clientY, moved: false};
    },
    openEdgePalette(sourceId, sourcePort, targetId) {
        if (Date.now() <= this.suppressEdgeClickUntil) return;
        this.captureInsertion(sourceId, targetId);
        this.preparePalette({sourceId, sourcePort, targetId});
    },
    openPaletteAtDrop(event) {
        const viewport = this.$refs.viewport?.getBoundingClientRect?.();
        const stage = this.$refs.stage?.getBoundingClientRect?.();
        if (!viewport || !stage || event.clientX < viewport.left || event.clientX > viewport.right
            || event.clientY < viewport.top || event.clientY > viewport.bottom) return false;
        const hit = document.elementFromPoint?.(event.clientX, event.clientY);
        if (hit?.closest('button, input, select, textarea, a, [data-workflow-node-card]')) return false;
        const connection = this.connecting;
        // Releasing a new branch does not replace any existing outgoing edges.
        // When reconnecting an existing edge, insertion keeps its old target.
        this.captureInsertion(connection.sourceId, connection.replaceTarget ?? null, {
            x: (event.clientX - stage.left) / this.scale,
            y: (event.clientY - stage.top) / this.scale,
        });
        this.cancelConnection();
        this.preparePalette({sourceId: connection.sourceId, sourcePort: connection.sourcePort, targetId: connection.replaceTarget ?? null}, {x: event.clientX, y: event.clientY});
        return true;
    },
    connectionTargetAt(event) {
        const {clientX: x, clientY: y} = event;
        const valid = id => id?.startsWith('action:') && id !== this.connecting?.sourceId && id !== this.connecting?.replaceTarget;
        // A drawn edge/control can be above the input under the pointer. Inspect
        // the whole hit stack, not just the SVG path returned by elementFromPoint.
        const elements = document.elementsFromPoint?.(x, y) || [document.elementFromPoint?.(x, y)];
        for (const element of elements) {
            if (element?.closest('.workflow-node-card__tools, .workflow-node-port--output')) return null;
            const card = element?.closest('[data-workflow-node-card]');
            if (!card || !this.$refs.stage?.contains(card)) continue;
            const id = card.closest('[data-workflow-node-id]')?.dataset.workflowNodeId;
            if (valid(id)) return id;
        }
        // Keep the input usable when zoomed out: a 10px port must not require
        // pixel-perfect release. Only inputs get tolerance, not node wrappers.
        const viewport = this.$refs.viewport?.getBoundingClientRect?.();
        if (viewport && (x < viewport.left || x > viewport.right || y < viewport.top || y > viewport.bottom)) return null;
        const candidates = this.nodeElements().filter(node => valid(node.dataset.workflowNodeId)).flatMap(node => {
            const inputs = node.querySelectorAll?.('.workflow-node-port--input') || [node.querySelector('.workflow-node-port--input')];
            return Array.from(inputs).map(port => {
                const box = port?.getBoundingClientRect?.();
                return {id:node.dataset.workflowNodeId,distance:box ? Math.hypot(x-(box.left+box.width/2),y-(box.top+box.height/2)) : Infinity};
            });
        }).filter(node => node.distance <= 14).sort((a, b) => a.distance - b.distance);
        return candidates[0]?.id || null;
    },

    startConnection(sourceId, sourcePort, event) {
        if (event.button !== undefined && event.button !== 0) return;
        event.preventDefault();
        if (event.pointerId !== undefined) this.$refs.viewport?.setPointerCapture?.(event.pointerId);
        this.connecting = {sourceId, sourcePort, replaceTarget: null};
        this.connectionError = '';
        this.connectionTargetId = null;
        this.connectionDragOrigin = Number.isFinite(event.clientX) ? {x: event.clientX, y: event.clientY} : null;
        this.selectedEdge = null;
        this.connectionCursor = Number.isFinite(event.clientX) ? {x: event.clientX, y: event.clientY} : null;
        this.scheduleGraphRefresh();
    },
    finishConnection(targetId, event) {
        if (!this.connecting) return;
        event.preventDefault();
        if (this.pendingEdgeDrag?.moved) this.suppressEdgeClickUntil = Date.now() + 350;
        this.suppressedNodeId = targetId;
        this.suppressClickUntil = Date.now() + 350;
        this.completeConnection(targetId);
    },
    async completeConnection(targetId) {
        if (!this.connecting) return;
        const connection = {...this.connecting, targetId, pendingId: ++this.nextConnectionId};
        this.cancelConnection();
        this.pendingConnections.push(connection);
        this.$nextTick(() => this.scheduleGraphRefreshAfterPaint());
        try {
            await this.editorWire.connectWorkflowNodes(connection.sourceId, connection.sourcePort, targetId, connection.replaceTarget);
        } catch {
            this.connectionError = 'Не удалось сохранить связь. Повторите соединение.';
        } finally {
            this.pendingConnections = this.pendingConnections.filter(pending => pending.pendingId !== connection.pendingId);
            this.$nextTick(() => this.scheduleGraphRefreshAfterPaint());
        }
    },
    cancelConnection() { this.cancelEdgeRouteDrag(); this.connecting = null; this.connectionTargetId = null; this.connectionError = ''; this.pendingEdgeDrag = null; this.connectionCursor = null; this.connectionDragOrigin = null; this.selectedEdge = null; this.scheduleGraphRefresh(); },
    beginEdgeReconnect(edge, event = {}) {
        event.preventDefault?.();
        if (event.pointerId !== undefined) this.$refs.viewport?.setPointerCapture?.(event.pointerId);
        this.connecting = {...edge, replaceTarget: edge.targetId};
        this.connectionDragOrigin = Number.isFinite(event.clientX) ? {x: event.clientX, y: event.clientY} : null;
        this.selectedEdge = edge;
        this.connectionCursor = Number.isFinite(event.clientX) ? {x: event.clientX, y: event.clientY} : null;
        this.scheduleGraphRefresh();
    },
    startIncomingConnection(targetId, event, returnOnly = false) {
        if (this.connecting || (event.button !== undefined && event.button !== 0)) return;
        const controls = this.$refs.stage?.querySelector?.('.workflow-node-edge-controls') || this.$refs.edgeControls;
        const edges = Array.from(controls?.querySelectorAll('[data-workflow-edge-target]') || [])
            .filter(el => el.dataset.workflowEdgeTarget === targetId
                && (el.dataset.workflowLoopReturn === 'true') === returnOnly);
        if (edges.length !== 1) return;
        const data = edges[0].dataset;
        this.beginEdgeReconnect({sourceId: data.workflowEdgeSource, sourcePort: data.workflowEdgePort, targetId}, event);
    },
    async removeSelectedEdge() {
        if (!this.selectedEdge) return;
        const edge = this.selectedEdge;
        this.cancelConnection();
        await this.editorWire.disconnectWorkflowNodes(edge.sourceId, edge.sourcePort, edge.targetId);
        delete this.edgeRoutes[this.edgeRouteKey(edge)];
        this.saveNodeLayout();
        this.scheduleGraphRefreshAfterPaint();
    },
    edgeRouteKey(edge) {
        return JSON.stringify([edge.sourceId, edge.sourcePort || 'output', edge.targetId]);
    },
    normalizeEdgeRoutes(routes) {
        return Object.fromEntries(Object.entries(routes || {}).slice(0, 2000).flatMap(([key, route]) => {
            try {
                const ids = JSON.parse(key);
                if (!Array.isArray(ids) || ids.length !== 3 || !ids.every(id => typeof id === 'string')
                    || !/^(trigger(?::[\w-]+)?|action:[\w-]+)$/.test(ids[0])
                    || (!/^(output|yes|no|each|done)$/.test(ids[1]) && !isSwitchPort(ids[1])) || !/^action:[\w-]+$/.test(ids[2])) return [];
                const fields = route?.kind === 'loop' ? ['exitX', 'entryX', 'y'] : route?.kind === 'curve' ? ['x', 'y'] : [];
                if (!fields.length || !fields.every(field => Number.isFinite(route[field]) && Math.abs(route[field]) <= 100000)) return [];
                return [[JSON.stringify(ids), {kind:route.kind, ...Object.fromEntries(fields.map(field => [field, route[field]]))}]];
            } catch { return []; }
        }));
    },
    startEdgeRouteDrag(edge, route, event, part = null) {
        if (event.button !== 0 || this.connecting) return;
        event.preventDefault();
        event.stopPropagation?.();
        const key = this.edgeRouteKey(edge);
        this.selectedEdge = edge;
        this.routeDrag = {key, route:{...route}, previous:this.edgeRoutes[key] ? {...this.edgeRoutes[key]} : null,
            part:part || (route.kind === 'curve' ? 'spine' : 'lane'), axis:null, x:event.clientX, y:event.clientY, pointerId:event.pointerId, changed:false};
        const group = this.inputRouteGroups?.get(key);
        this.routeDrag.shared = (part === 'spine' || (!part && route.kind === 'curve')) && group && !group.compact
            ? group.routes.filter(item=>item.key!==key).map(item=>({...item,previous:this.edgeRoutes[item.key] ? {...this.edgeRoutes[item.key]} : null})) : [];
        this.$refs.viewport?.setPointerCapture?.(event.pointerId);
        this.scheduleGraphRefresh();
    },
    cancelEdgeRouteDrag() {
        const drag = this.routeDrag;
        if (!drag) return;
        if (drag.previous) this.edgeRoutes[drag.key] = drag.previous;
        else delete this.edgeRoutes[drag.key];
        for (const item of drag.shared || []) {
            if (item.previous) this.edgeRoutes[item.key] = item.previous;
            else delete this.edgeRoutes[item.key];
        }
        this.routeDrag = null;
        this.$refs.viewport?.releasePointerCapture?.(drag.pointerId);
        this.scheduleGraphRefresh();
    },
    edgeControlButtons(add) {
        const remove = add?.nextElementSibling;
        return [add, remove?.hasAttribute?.('data-workflow-edge-delete') ? remove : null].filter(Boolean);
    },
    showEdgeControls(add) {
        if (!add) return;
        window.clearTimeout(add._workflowEdgeHideTimer);
        this.edgeControlButtons(add).forEach(button => button.setAttribute('data-workflow-edge-visible', 'true'));
    },
    hideEdgeControls(add) {
        if (!add) return;
        window.clearTimeout(add._workflowEdgeHideTimer);
        add._workflowEdgeHideTimer = window.setTimeout(() => {
            const buttons = this.edgeControlButtons(add);
            if (buttons.some(button => button.matches?.(':hover') || button.matches?.(':focus-visible'))) return;
            buttons.forEach(button => button.removeAttribute('data-workflow-edge-visible'));
        }, 120);
    },

    initializeCanvas() {
        if (this.initialized) return;
        this.initialized = true;
        const workbench = this.$el?.closest?.('.workflow-workbench');
        if (workbench) workflowEditorCanvases.set(workbench, this);
        const root = this.$el?.closest?.('[wire\\:id]');
        const handoff = workflowCanvasMorphLayouts.get(root);
        const inheritedLayout = handoff?.key === this.layoutKey ? handoff : null;
        if (inheritedLayout) workflowCanvasMorphLayouts.delete(root);
        this.restoreNodeLayout();
        if (inheritedLayout) {
            this.positions = inheritedLayout.offsets;
            this.edgeRoutes = inheritedLayout.routes;
            this.layoutSavePending = true;
        }
        this.applyNodePositions();
        this.restoreCardPositions(inheritedLayout?.points ?? this.initialCoordinates ?? this.editorWire?.definition?.canvas_positions);
        this.separateOverlappingTriggers();
        this.observeCanvas();
        let before = null;
        this.releaseBeforeMorphHook = window.Livewire?.hook('morph', ({el}) => {
            if (el !== this.$el && !el?.contains(this.$el)) return;
            const points = this.captureCardPositions();
            before = {key: this.layoutKey, points, offsets: {...this.positions}, routes: {...this.edgeRoutes}};
            // A replacement canvas can restore the same draft even if Alpine
            // destroys this instance before the matching morphed hook.
            if (root && this.initialCoordinates === null && this.editorWire?.definition) workflowCanvasMorphLayouts.set(root, before);
        });
        this.releaseMorphHook = window.Livewire?.hook('morphed', ({el}) => {
            if (el === this.$el || el?.contains(this.$el)) {
                const layout = before;
                before = null;
                this.$nextTick(() => {
                    if (!this.$el.isConnected) return;
                    if (layout && workflowCanvasMorphLayouts.get(root) === layout) workflowCanvasMorphLayouts.delete(root);
                    if (this.observedStage !== this.$refs.stage) this.observeCanvas();
                    this.applyNodePositions();
                    // Flex/tree bases change when nodes are inserted, removed or
                    // flattened. Retain card coordinates, not stale translations.
                    this.restoreCardPositions(layout?.points);
                    this.observeNodeGeometry();
                    this.scheduleGraphRefreshAfterPaint();
                });
            }
        });
        this.scheduleGraphRefresh();
        if (!this.restoreViewport()) this.centerView();
        document.fonts?.ready?.then(() => {
            if (this.$el?.isConnected) this.scheduleGraphRefreshAfterPaint();
        });
    },

    destroy() {
        const workbench = this.$el?.closest?.('.workflow-workbench');
        if (workflowEditorCanvases.get(workbench) === this) workflowEditorCanvases.delete(workbench);
        this.stopCanvasPan(true);
        this.saveViewport();
        this.mutationObserver?.disconnect();
        this.resizeObserver?.disconnect();
        this.releaseMorphHook?.();
        this.releaseBeforeMorphHook?.();

        if (this.refreshFrame !== null) {
            window.cancelAnimationFrame(this.refreshFrame);
        }

        if (this.settleFrame !== null) {
            window.cancelAnimationFrame(this.settleFrame);
        }

    },

    restoreNodeLayout() {
        // The saved workflow is authoritative. Browser-only positions are a
        // migration fallback for older workflows that have no saved layout yet.
        let nodes = this.initialLayout, routes = this.initialEdgeRoutes;
        try {
            const stored = JSON.parse(window.localStorage.getItem(this.layoutKey) || '{}');
            if (nodes === null) nodes = stored?.version === 1 ? stored.nodes : {};
            if (routes === null) routes = stored?.version === 1 ? stored.edges : {};
        } catch { /* Use the saved layout when browser storage is unavailable. */ }
        this.edgeRoutes = this.normalizeEdgeRoutes(routes);
        this.positions = Object.fromEntries(Object.entries(nodes || {}).flatMap(([nodeId, position]) => {
                const x = Number(position?.x);
                const y = Number(position?.y);
                return Number.isFinite(x) && Number.isFinite(y)
                    ? [[nodeId, {x, y}]]
                    : [];
        }));
    },

    saveNodeLayout() {
        if (this.readOnly) return;
        // Defer the network request, not the state update, so an immediate Save
        // includes the final drag position and the dirty indicator updates now.
        this.edgeRoutes = this.normalizeEdgeRoutes(this.edgeRoutes);
        if (this.editorWire?.definition) this.editorWire.$set('definition.canvas_edge_routes', this.edgeRoutes, false);
        const cards = this.cardPositions();
        const expected = this.draftNodeIds() ?? new Set(this.nodeElements().map(node => node.dataset.workflowNodeId));
        // An empty or partially rebuilt canvas says nothing about which nodes
        // still exist. Keep the last layout until every current card is measurable.
        this.layoutSavePending = !expected.size || [...expected].some(id => !Object.hasOwn(cards, id) || this.pendingCardPositions[id]);
        if (this.layoutSavePending) return;
        const nodes = Object.fromEntries(Object.entries(this.positions).filter(([id]) => expected.has(id)));
        if (this.editorWire?.definition) {
            this.editorWire.$set('definition.canvas_layout', nodes, false);
            const points = Object.fromEntries(Object.entries(cards).filter(([id]) => expected.has(id)).map(([id, point]) => [id, {
                x:Math.round(point.x * 1000) / 1000, y:Math.round(point.y * 1000) / 1000,
            }]));
            this.editorWire.$set('definition.canvas_positions', points, false);
        }
        try {
            window.localStorage.setItem(this.layoutKey, JSON.stringify({version: 1, nodes, edges:this.edgeRoutes}));
        } catch { /* Server saving still works when browser storage is unavailable. */ }
        this.positions = nodes;
    },

    resetNodeLayout() {
        const controls = this.$refs.stage?.querySelector('.workflow-node-edge-controls') || this.$refs.edgeControls;
        const edges = Array.from(controls?.querySelectorAll('[data-workflow-edge-target]') || []).map(el => ({
            source: el.dataset.workflowEdgeSource, target: el.dataset.workflowEdgeTarget, port: el.dataset.workflowEdgePort,
            loopReturn: el.dataset.workflowLoopReturn === 'true',
            loopFeedback: el.dataset.workflowLoopFeedback === 'true',
        }));
        const desired = this.graphLayout(this.nodeElements().map(node => node.dataset.workflowNodeId), edges);
        if (!desired) return; // Never destroy a saved layout for an invalid cyclic graph.
        this.edgeRoutes = {};
        this.restoreCardPositions(desired);
        this.saveNodeLayout();
        this.scheduleGraphRefreshAfterPaint();
        this.$nextTick(() => this.fitView());
    },

    graphLayout(ids, edges) {
        const nodes = new Map(ids.map(id => [id, {id, incoming: [], outgoing: [], rank: 0, children: []}]));
        const seen = new Set();
        edges.forEach(edge => {
            if (edge.loopReturn || edge.loopFeedback) return;
            const key = JSON.stringify([edge.source, edge.target]);
            if (!nodes.has(edge.source) || !nodes.has(edge.target) || seen.has(key)) return;
            seen.add(key);
            nodes.get(edge.source).outgoing.push(edge);
            nodes.get(edge.target).incoming.push(edge);
        });
        const pending = new Map([...nodes].map(([id, node]) => [id, node.incoming.length]));
        const queue = [...nodes.values()].filter(node => !node.incoming.length);
        const ordered = [];
        for (let index = 0; index < queue.length; index++) {
            const node = queue[index];
            ordered.push(node);
            node.outgoing.forEach(edge => {
                const target = nodes.get(edge.target);
                target.rank = Math.max(target.rank, node.rank + 1);
                pending.set(target.id, pending.get(target.id) - 1);
                if (!pending.get(target.id)) queue.push(target);
            });
        }
        if (ordered.length !== nodes.size) return null;
        // A shared continuation has one layout parent, but retains all real edges.
        ordered.forEach(node => {
            const parent = [...node.incoming].sort((a, b) => nodes.get(b.source).rank - nodes.get(a.source).rank)[0];
            if (parent) nodes.get(parent.source).children.push({node, port: parent.port});
        });
        const portOrder = {yes: 0, done: 0, output: 1, no: 2, each: 2};
        nodes.forEach(node => {
            const order = node.children.some(child => isSwitchPort(child.port))
                ? Object.fromEntries(this.switchOutputs(this.canvasAction(node.id.slice(7))).map(({id}, index) => [id, index]))
                : portOrder;
            node.children.sort((a, b) => (order[a.port] ?? 1) - (order[b.port] ?? 1));
        });
        // Post-order leaf lanes keep both short and nested branches apart.
        let lane = 0;
        const points = {};
        const stack = [...nodes.values()].filter(node => !node.incoming.length).reverse().map(node => ({node, visited: false}));
        while (stack.length) {
            const {node, visited} = stack.pop();
            if (!visited && node.children.length) {
                stack.push({node, visited: true});
                [...node.children].reverse().forEach(child => stack.push({node: child.node, visited: false}));
                continue;
            }
            const loopBody = node.children.find(child => child.port === 'each');
            const y = loopBody ? points[loopBody.node.id].y : node.children.length
                ? (points[node.children[0].node.id].y + points[node.children.at(-1).node.id].y) / 2
                : 48 + lane++ * (96+(208-96)*.8);
            points[node.id] = {x: 48 + node.rank * (96+(248-96)*.8), y};
        }
        return points;
    },

    draftNodeIds() {
        if (!Array.isArray(this.editorWire?.workflowActions)) return null;
        return new Set(['trigger', ...(this.editorWire.definition?.additional_triggers || []).map(node => node.id),
            ...this.canvasActions().map(step => 'action:' + step.id)]);
    },

    nodeElements() {
        const ids = Array.isArray(this.editorWire?.workflowActions)
            ? new Set(this.canvasActions().map(step => 'action:' + step.id)) : null;
        return Array.from(this.$refs.stage?.querySelectorAll('[data-workflow-node-id]') || [])
            .filter(node => !ids || !node.dataset.workflowNodeId.startsWith('action:') || ids.has(node.dataset.workflowNodeId));
    },

    nodeStyle(nodeId) {
        const position = this.positions[nodeId] || {x: 0, y: 0};

        return `transform: translate3d(${position.x}px, ${position.y}px, 0);`;
    },

    applyNodePositions() {
        this.nodeElements().forEach((node) => {
            const nodeId = node.dataset.workflowNodeId;
            if (!this.positions[nodeId] && node.dataset.workflowDetached === 'true') {
                this.positions[nodeId] = {x: 0, y: 180};
            }
            const position = this.positions[nodeId] || {x: 0, y: 0};

            this.applyNodePosition(node, position);
        });
        this.applyExecutionState();
        this.applyNodeSelection();
    },

    setExecutionState(state) {
        this.executionState = state;
        this.applyExecutionState();
        this.scheduleGraphRefresh();
    },

    edgeCompleted(edge, active) {
        if (!edge?.targetId) return false;
        if (active !== undefined) return active === 'true';
        const results = new Map((this.executionState?.results || []).map(result => ['action:' + result.id, result]));
        const target = results.get(edge.targetId), source = results.get(edge.sourceId);
        const completed = result => ['completed', 'success'].includes(result?.status);
        if (isSwitchPort(edge.sourcePort)) return switchPortSelected(source, edge.sourcePort);
        if (edge.sourcePort === 'yes' || edge.sourcePort === 'no') {
            if (!completed(source) && source?.status !== 'skipped') return false;
            const passed = source.status === 'skipped' ? true : source.output?.passed ?? source.condition_result;
            if (passed === undefined || passed === null) return false;
            // The condition has already selected its route, even if the next node is still running.
            return edge.sourcePort === ([true, 1, '1', 'true'].includes(passed) ? 'yes' : 'no');
        }
        if (!completed(target)) return false;
        if (edge.sourceId.startsWith('trigger')) {
            const starts = this.nodeElements().filter(node => node.dataset.workflowNodeId.startsWith('trigger'));
            return edge.sourceId === (target.input?._workflow_start_node_id || this.executionState?.start_node_id || (starts.length === 1 ? starts[0].dataset.workflowNodeId : null));
        }
        if (!completed(source)) return false;
        return true;
    },

    edgeRunning(edge, active, runningNodes, results) {
        if (!edge?.targetId || !runningNodes.has(edge.targetId) || active === 'false') return false;
        if (active === 'true') return true;
        const source = results.get(edge.sourceId);
        if (isSwitchPort(edge.sourcePort)) return switchPortSelected(source, edge.sourcePort);
        if (edge.sourcePort === 'yes' || edge.sourcePort === 'no') {
            if (!['completed', 'success', 'skipped'].includes(source?.status)) return false;
            const passed = source.status === 'skipped' ? true : source.output?.passed ?? source.condition_result;
            return passed !== undefined && passed !== null
                && edge.sourcePort === ([true, 1, '1', 'true'].includes(passed) ? 'yes' : 'no');
        }
        if (edge.sourceId.startsWith('trigger')) {
            const starts = this.nodeElements().filter(node => node.dataset.workflowNodeId.startsWith('trigger'));
            return edge.sourceId === (this.executionState?.start_node_id || this.$wire?.debugStartNodeId
                || (starts.length === 1 ? starts[0].dataset.workflowNodeId : null));
        }
        return ['completed', 'success', 'skipped'].includes(source?.status);
    },

    applyExecutionState() {
        if (!this.executionState) return;
        const results = new Map((this.executionState.results || []).map((r) => [r.id.startsWith('trigger') ? r.id : 'action:' + r.id, r]));
        this.nodeElements().forEach((node) => {
            const card = node.querySelector('[data-workflow-node-card]');
            if (!card) return;
            const result = results.get(node.dataset.workflowNodeId);
            card.dataset.executionStatus = result?.status || (node.dataset.workflowNodeId === 'action:' + this.executionState.next_id ? 'next' : 'pending');
            const badge = card.querySelector('[data-workflow-node-result]');
            if (badge) {
                badge.hidden = !result;
                const count = String(result?.display_count ?? (['completed', 'success'].includes(result?.status) ? 1 : 0));
                if (badge.textContent !== count) badge.textContent = count;
                const title = result?.count_kind === 'iterations' ? 'Итераций цикла' : 'Сущностей';
                if (badge.title !== title) badge.title = title;
            }
        });
    },

    applyNodePosition(node, position) {
        this.applyNodeTranslation(node, position.x, position.y);

        // Branches share the tree markup, but each card moves independently.
        const branches = Array.from(node.children).find((child) => child.classList.contains('workflow-condition-split'));
        if (branches) {
            this.applyNodeTranslation(branches, -position.x, -position.y);
        }
    },

    applyNodeTranslation(node, x, y) {
        const current = (node.style.transform || '').match(/^translate3d\(([-\d.e+]+)px,\s*([-\d.e+]+)px,\s*0(?:px)?\)$/i);
        if (!current || Math.abs(Number(current[1]) - x) > 0.01 || Math.abs(Number(current[2]) - y) > 0.01) {
            node.style.transform = `translate3d(${x}px, ${y}px, 0px)`;
        }
    },

    observeCanvas() {
        const stage = this.$refs.stage;

        if (!stage) {
            return;
        }

        this.mutationObserver?.disconnect();
        this.mutationObserver = new MutationObserver((mutations) => {
            const edgeLayer = stage.querySelector('.workflow-node-edge-layer');
            const areaLayer = stage.querySelector('.workflow-canvas-areas');
            // Moving annotations cannot change ports or routes. Avoid rebuilding
            // every edge on every area drag frame or title keystroke.
            const canvasChanged = mutations.some((mutation) => !edgeLayer?.contains(mutation.target) && !areaLayer?.contains(mutation.target));

            if (!canvasChanged) {
                return;
            }

            this.applyNodePositions();
            if (this.layoutSavePending || Object.keys(this.pendingCardPositions).length) this.restoreCardPositions();
            this.observeNodeGeometry();
            this.scheduleGraphRefreshAfterPaint();
        });
        // Livewire can remove client-owned inline positions without replacing a node.
        // Observe that reset too; position writes below are idempotent to avoid a loop.
        this.mutationObserver.observe(stage, {
            childList: true, subtree: true, attributes: true,
            attributeFilter: ['style', 'class', 'data-workflow-node-id', 'data-workflow-detached', 'data-node-running',
                'data-workflow-edge-source', 'data-workflow-edge-port', 'data-workflow-edge-target', 'data-workflow-loop-return', 'data-workflow-loop-feedback'],
        });

        this.resizeObserver?.disconnect();
        this.resizeObserver = new ResizeObserver(() => {
            if (this.layoutSavePending || Object.keys(this.pendingCardPositions).length) this.restoreCardPositions();
            this.scheduleGraphRefreshAfterPaint();
        });
        this.observedGeometry = new Set();
        this.observedStage = stage;
        this.resizeObserver.observe(stage);

        if (this.$refs.viewport) {
            this.resizeObserver.observe(this.$refs.viewport);
        }
        this.observeNodeGeometry();
    },

    observeNodeGeometry() {
        if (!this.resizeObserver || !this.observedGeometry) return;
        const elements = new Set(this.$refs.stage?.querySelectorAll('[data-workflow-node-card], .workflow-node-port, .workflow-node-card__caption') || []);
        this.observedGeometry.forEach(element => {
            if (!elements.has(element)) {
                this.resizeObserver.unobserve(element);
                this.observedGeometry.delete(element);
            }
        });
        elements.forEach(element => {
            if (!this.observedGeometry.has(element)) {
                this.resizeObserver.observe(element);
                this.observedGeometry.add(element);
            }
        });
    },

    stageStyle() {
        // Keep the SVG in the vector paint path instead of caching a 3D bitmap.
        return `transform: translate(${this.translateX}px, ${this.translateY}px) scale(${this.scale}); --workflow-canvas-inverse-scale: ${1 / this.scale};`;
    },

    saveViewport() {
        try {
            window.sessionStorage.setItem(this.layoutKey + ':viewport', JSON.stringify({
                x: this.translateX, y: this.translateY, scale: this.scale,
            }));
        } catch { /* Navigation still works when browser storage is unavailable. */ }
    },

    restoreViewport() {
        try {
            const view = JSON.parse(window.sessionStorage.getItem(this.layoutKey + ':viewport'));
            if (!view || ![view.x, view.y, view.scale].every(Number.isFinite) || view.scale < 0.01 || view.scale > 2) return false;
            this.translateX = view.x;
            this.translateY = view.y;
            this.scale = view.scale;
            return true;
        } catch { return false; }
    },

    onCanvasWheel(event) {
        if (event.target.closest('input, textarea, select, [contenteditable="true"], .workflow-canvas-note')) return;
        event.preventDefault();
        if (this.canvasPan || this.draggingNodeId !== null || this.selectionOrigin || this.pendingEdgeDrag || this.routeDrag || this.areaDrag) return;
        const viewport = this.$refs.viewport;
        const unit = event.deltaMode === 1 ? 16 : event.deltaMode === 2 ? viewport.clientHeight : 1;
        const dx = event.deltaX * unit;
        const dy = event.deltaY * unit;
        if (event.ctrlKey || event.metaKey) {
            const rect = viewport.getBoundingClientRect();
            this.zoomCanvas(Math.exp(-dy * 0.01), {x: event.clientX - rect.left, y: event.clientY - rect.top});
            return;
        }
        this.translateX -= event.shiftKey && dx === 0 ? dy : dx;
        this.translateY -= event.shiftKey && dx === 0 ? 0 : dy;
        this.saveViewport();
        this.scheduleGraphRefresh();
    },

    fitView() {
        const viewport = this.$refs.viewport;
        const stage = this.$refs.stage;
        if (!viewport || !stage) return;
        const stageRect = stage.getBoundingClientRect();
        const currentScale = this.scale || 1;
        const boxes = this.nodeElements().flatMap((node) => [
            node.querySelector('[data-workflow-node-card]') || node,
            node.querySelector('.workflow-node-card__caption'),
        ].filter(Boolean).map((el) => el.getBoundingClientRect()));
        const edgeLayer = stage.querySelector?.('.workflow-node-edge-layer') || this.$refs.edgeLayer;
        boxes.push(...Array.from(edgeLayer?.querySelectorAll?.('.workflow-node-edge') || []).map(el => el.getBoundingClientRect()));
        const edgeControls = stage.querySelector?.('.workflow-node-edge-controls') || this.$refs.edgeControls;
        boxes.push(...Array.from(edgeControls?.querySelectorAll?.('.workflow-node-edge-add[data-workflow-edge-source]:not([data-workflow-edge-target])') || [])
            .filter(button=>!button.dataset?.workflowEdgeTarget && button.style?.visibility!=='hidden')
            .map(button=>button.getBoundingClientRect?.()).filter(rect=>rect && rect.width>0 && rect.height>0));
        boxes.push(...this.canvasAreas().map(area => ({left:stageRect.left + area.x * currentScale,
            top:stageRect.top + area.y * currentScale, right:stageRect.left + (area.x + area.width) * currentScale,
            bottom:stageRect.top + (area.y + area.height) * currentScale})));
        if (!boxes.length) return;
        const left = (Math.min(...boxes.map((r) => r.left)) - stageRect.left) / currentScale;
        const top = (Math.min(...boxes.map((r) => r.top)) - stageRect.top) / currentScale;
        const right = (Math.max(...boxes.map((r) => r.right)) - stageRect.left) / currentScale;
        const bottom = (Math.max(...boxes.map((r) => r.bottom)) - stageRect.top) / currentScale;
        const width = Math.max(1, right - left);
        const height = Math.max(1, bottom - top);
        this.scale = Math.max(0.01, Math.min(1, Math.max(1, viewport.clientWidth - 96) / width, Math.max(1, viewport.clientHeight - 96) / height));
        this.translateX = (viewport.clientWidth - width * this.scale) / 2 - left * this.scale;
        this.translateY = (viewport.clientHeight - height * this.scale) / 2 - top * this.scale;
        viewport.scrollTo?.({left: 0, top: 0});
        this.saveViewport();
        this.scheduleGraphRefreshAfterPaint();
    },

    zoomCanvas(factor, anchor = null) {
        const viewport = this.$refs.viewport;
        if (!viewport || !Number.isFinite(factor) || factor <= 0) return;
        const oldScale = this.scale || 1;
        const nextScale = Math.min(2, Math.max(0.01, oldScale * factor));
        const x = (anchor?.x ?? viewport.clientWidth / 2) + (viewport.scrollLeft || 0);
        const y = (anchor?.y ?? viewport.clientHeight / 2) + (viewport.scrollTop || 0);
        this.translateX = x - (x - this.translateX) * nextScale / oldScale;
        this.translateY = y - (y - this.translateY) * nextScale / oldScale;
        this.scale = nextScale;
        this.saveViewport();
        this.scheduleGraphRefreshAfterPaint();
    },

    resetView() {
        this.scale = 1;
        this.translateX = 0;
        this.translateY = 0;
        this.saveViewport();
        this.$refs.viewport?.scrollTo?.({left: 0, top: 0, behavior: 'smooth'});
        this.scheduleGraphRefresh();
    },

    centerView() {
        const viewport = this.$refs.viewport;
        const stage = this.$refs.stage;

        if (!viewport || !stage) {
            return;
        }

        const nodes = this.nodeElements();

        if (nodes.length === 0) {
            this.resetView();

            return;
        }

        const stageRect = stage.getBoundingClientRect();
        const currentScale = this.scale || 1;
        const bounds = nodes.reduce((result, node) => {
            const rect = (node.querySelector('[data-workflow-node-card]') || node).getBoundingClientRect();
            const left = (rect.left - stageRect.left) / currentScale;
            const top = (rect.top - stageRect.top) / currentScale;
            const right = left + rect.width / currentScale;
            const bottom = top + rect.height / currentScale;

            return {
                left: Math.min(result.left, left),
                top: Math.min(result.top, top),
                right: Math.max(result.right, right),
                bottom: Math.max(result.bottom, bottom),
            };
        }, {left: Infinity, top: Infinity, right: -Infinity, bottom: -Infinity});
        const contentHeight = bounds.bottom - bounds.top;

        this.scale = 1;
        this.translateX = 48 - bounds.left;
        this.translateY = Math.max(56, (viewport.clientHeight - contentHeight) / 2) - bounds.top;
        this.saveViewport();
        viewport.scrollTo?.({left: 0, top: 0, behavior: 'smooth'});
        this.scheduleGraphRefreshAfterPaint();
    },

    startCanvasInteraction(event) {
        if (this.canvasPan || this.connecting || this.routeDrag || this.areaDrag || this.pendingEdgeDrag || this.selectionOrigin || this.draggingNodeId !== null) return;
        const target = event.target instanceof Element ? event.target : null;
        const card = target?.closest('[data-workflow-node-card]');
        const node = card?.closest('[data-workflow-node-id]');

        if (this.readOnly) {
            if (!node) this.startCanvasPan(event);
            return;
        }

        if (node && this.$refs.stage?.contains(node)) {
            if ((event.shiftKey || event.ctrlKey || event.metaKey) && event.button === 0 && !target.closest('button, input, a')) {
                const id = node.dataset.workflowNodeId;
                this.selectedNodeIds = this.selectedNodeIds.includes(id) ? this.selectedNodeIds.filter(value=>value!==id) : [...this.selectedNodeIds,id];
                this.applyNodeSelection();
                this.suppressedNodeId = id;
                this.suppressClickUntil = Date.now()+350;
                event.preventDefault();
                return;
            }
            this.startNodeDrag(event, node);

            return;
        }

        if (event.ctrlKey || event.metaKey || event.shiftKey) this.startBoxSelection(event);
        else this.startCanvasPan(event);
    },

    startCanvasPan(event) {
        const target = event.target instanceof Element ? event.target : null;
        if (event.button !== 0 || !target || event.isPrimary === false
            || target.closest('button, a, input, textarea, select, [role="button"], [contenteditable="true"], [draggable="true"], [data-workflow-node-card], .workflow-node-port, .workflow-canvas-note, .workflow-canvas-area__header, .workflow-canvas-area__resize')) return;

        this.canvasPan = {pointerId:event.pointerId, x:event.clientX, y:event.clientY,
            translateX:this.translateX, translateY:this.translateY, moved:false};
        this.$refs.viewport?.setPointerCapture?.(event.pointerId);
        this.$refs.viewport?.classList.add('is-panning');
        event.preventDefault();
    },

    stopCanvasPan(cancel = false, pointerId = null) {
        const pan = this.canvasPan;
        if (!pan || (pointerId !== null && pointerId !== pan.pointerId)) return;
        this.canvasPan = null;
        this.$refs.viewport?.classList.remove('is-panning');
        if (this.$refs.viewport?.hasPointerCapture?.(pan.pointerId)) {
            this.$refs.viewport.releasePointerCapture(pan.pointerId);
        }
        if (pan.moved) this.saveViewport();
        else if (!cancel) this.clearNodeSelection();
    },

    startNodeDrag(event, node = null) {
        if (event.button !== undefined && event.button !== 0) {
            return;
        }

        const target = event.target instanceof Element ? event.target : null;

        if (!target || !target.closest('[data-workflow-node-card]') || target.closest('button, a, input, textarea, select, [role="button"], .workflow-order-handle, .workflow-node-port')) {
            return;
        }

        node ??= target.closest('[data-workflow-node-id]');

        if (!node || target.closest('[data-workflow-node-id]') !== node) {
            return;
        }

        const nodeId = node.dataset.workflowNodeId;

        if (!nodeId) {
            return;
        }

        const position = this.positions[nodeId] || {x: 0, y: 0};
        if (!this.selectedNodeIds.includes(nodeId)) this.selectedNodeIds = [nodeId];
        this.applyNodeSelection();
        this.groupDragOrigins = Object.fromEntries(this.selectedNodeIds.map(id=>[id,{...(this.positions[id] || {x:0,y:0})}]));

        this.draggingNodeId = nodeId;
        this.draggingNodeElement = node;
        this.pointerId = event.pointerId;
        this.pointerStartX = event.clientX;
        this.pointerStartY = event.clientY;
        // Layout offsets are relative to the DOM, not to the visible grid.
        const points = this.cardPositions();
        this.groupDragPoints = Object.fromEntries(this.selectedNodeIds.filter(id => points[id]).map(id => [id, points[id]]));
        const anchor = points[nodeId] || position;
        this.nodeStartX = Number(anchor.x) || 0;
        this.nodeStartY = Number(anchor.y) || 0;
        this.nodeDragMoved = false;
    },

    startBoxSelection(event) {
        if (event.button !== 0 || this.connecting || this.pendingEdgeDrag) {
            return;
        }

        if (event.target.closest('button, a, input, textarea, select, [role="button"], [draggable="true"], [data-workflow-node-card]')) {
            return;
        }

        const rect = this.$refs.viewport.getBoundingClientRect();
        const additive = event.ctrlKey || event.metaKey || event.shiftKey;
        this.selectionOrigin = {x:event.clientX,y:event.clientY,rect,previous:additive ? [...this.selectedNodeIds] : []};
        if (!additive) this.selectedNodeIds = [];
        this.applyNodeSelection();
        this.selectionBox = {x:event.clientX-rect.left,y:event.clientY-rect.top,width:0,height:0};
        this.pointerId = event.pointerId;
        this.$refs.viewport?.setPointerCapture?.(event.pointerId);
        event.preventDefault();
    },

    moveCanvas(event) {
        if (this.canvasPan) {
            const pan = this.canvasPan;
            if (event.pointerId !== pan.pointerId) return;
            if (event.buttons === 0) return this.stopCanvasPan(true);
            const dx = event.clientX - pan.x, dy = event.clientY - pan.y;
            if (!pan.moved && Math.hypot(dx, dy) < 4) return;
            pan.moved = true;
            // Viewport pixels, not node/world coordinates: the gesture stays 1:1 at any zoom.
            this.translateX = pan.translateX + dx;
            this.translateY = pan.translateY + dy;
            event.preventDefault();
            this.scheduleGraphRefresh();
            return;
        }
        if (this.areaDrag) return this.moveAreaDrag(event);
        if (this.routeDrag && this.routeDrag.pointerId === event.pointerId) {
            const drag = this.routeDrag;
            const dx = (event.clientX-drag.x)/this.scale, dy = (event.clientY-drag.y)/this.scale;
            if (!drag.axis) {
                if (Math.hypot(event.clientX-drag.x,event.clientY-drag.y) < 4) return;
                // Pick the intended axis once. Diagonal pointer drift during a
                // gesture cannot bend the edge in a second direction.
                drag.axis = drag.route.kind === 'curve' ? (drag.part === 'lane' ? 'y' : 'x')
                    : (drag.part === 'exit' || drag.part === 'entry' ? 'x' : 'y');
            }
            event.preventDefault();
            const field = drag.route.kind === 'curve' ? drag.axis
                : drag.axis === 'y' ? 'y' : drag.part === 'exit' ? 'exitX' : 'entryX';
            const delta = drag.axis === 'x' ? dx : dy;
            if (Math.abs(delta * this.scale) < 4) {
                if (!drag.changed) return;
                if (drag.previous) this.edgeRoutes[drag.key] = drag.previous;
                else delete this.edgeRoutes[drag.key];
                drag.changed = false;
            } else {
                const coordinate = this.snapEdgeCoordinate(drag.route[field] + delta);
                const changed = coordinate !== drag.route[field];
                if (!changed) {
                    if (!drag.changed) return;
                    if (drag.previous) this.edgeRoutes[drag.key] = drag.previous;
                    else delete this.edgeRoutes[drag.key];
                } else {
                    if (drag.changed && this.edgeRoutes[drag.key]?.[field] === coordinate) return;
                    this.edgeRoutes[drag.key] = {...drag.route,[field]:coordinate};
                }
                drag.changed = changed;
            }
            for (const item of drag.shared || []) {
                if (drag.changed && field === 'x') this.edgeRoutes[item.key] = {...item.route,x:this.edgeRoutes[drag.key].x};
                else if (item.previous) this.edgeRoutes[item.key] = item.previous;
                else delete this.edgeRoutes[item.key];
            }
            this.scheduleGraphRefresh();
            return;
        }
        if (this.selectionOrigin && event.pointerId === this.pointerId) {
            const origin = this.selectionOrigin;
            const left = Math.min(origin.x,event.clientX), top = Math.min(origin.y,event.clientY);
            const right = Math.max(origin.x,event.clientX), bottom = Math.max(origin.y,event.clientY);
            this.selectionBox = {x:left-origin.rect.left,y:top-origin.rect.top,width:right-left,height:bottom-top};
            const ids = this.nodeElements().filter(node=>{
                const box = (node.querySelector('[data-workflow-node-card]') || node).getBoundingClientRect();
                return box.right>=left && box.left<=right && box.bottom>=top && box.top<=bottom;
            }).map(node=>node.dataset.workflowNodeId);
            this.selectedNodeIds = [...new Set([...origin.previous,...ids])];
            this.applyNodeSelection();
            event.preventDefault();
            return;
        }
        const pending = this.pendingEdgeDrag;
        if (pending && !pending.moved && pending.pointerId === event.pointerId && Math.hypot(event.clientX - pending.x, event.clientY - pending.y) >= 4) {
            pending.moved = true;
            if (pending.targetId) this.beginEdgeReconnect({sourceId: pending.sourceId, sourcePort: pending.sourcePort, targetId: pending.targetId}, event);
            else this.startConnection(pending.sourceId, pending.sourcePort, {
                button: 0, clientX: event.clientX, clientY: event.clientY,
                preventDefault: () => event.preventDefault(),
            });
            this.connectionDragOrigin = {x: pending.x, y: pending.y};
        }
        if (this.connecting) {
            this.connectionTargetId = this.connectionTargetAt(event);
            const target = this.connectionTargetId ? this.nodeElements().find(node => node.dataset.workflowNodeId === this.connectionTargetId) : null;
            const bottom = target?.querySelector('.workflow-node-port--loop-return')?.getBoundingClientRect?.();
            const returning = bottom && Math.hypot(event.clientX-(bottom.left+bottom.width/2),event.clientY-(bottom.top+bottom.height/2)) <= 16;
            const box = returning ? bottom : target?.querySelector('.workflow-node-port--input')?.getBoundingClientRect?.();
            this.connectionCursor = box ? {x:box.left+box.width/2, y:box.top+box.height/2,...(returning ? {loopReturn:true} : {})} : {x:event.clientX, y:event.clientY};
            this.scheduleGraphRefresh();
            return;
        }
        if (this.draggingNodeId !== null && event.pointerId === this.pointerId) {
            const deltaX = this.snapCoordinate(this.nodeStartX + (event.clientX - this.pointerStartX) / this.scale) - this.nodeStartX;
            const deltaY = this.snapCoordinate(this.nodeStartY + (event.clientY - this.pointerStartY) / this.scale) - this.nodeStartY;

            if (!this.nodeDragMoved) {
                if (Math.hypot(event.clientX - this.pointerStartX, event.clientY - this.pointerStartY) < 4) {
                    return;
                }

                this.nodeDragMoved = true;
                // Capturing on pointerdown retargets even a click to the viewport.
                this.$refs.viewport?.setPointerCapture?.(event.pointerId);
                this.$refs.viewport?.classList.add('is-node-dragging');
                this.draggingNodeElement?.classList.add('workflow-node--dragging');
            }

            event.preventDefault();

            Object.entries(this.groupDragOrigins).forEach(([id, origin]) => {
                this.positions[id] = {x:Math.round((origin.x+deltaX)*10)/10,y:Math.round((origin.y+deltaY)*10)/10};
            });
            this.applyNodePositions();

            this.scheduleGraphRefresh();

            return;
        }

    },

    stopCanvasInteraction(event) {
        if (this.canvasPan?.pointerId === event.pointerId) {
            this.stopCanvasPan(event.type === 'pointercancel');
            return;
        }
        if (this.areaDrag?.pointerId === event.pointerId) return this.stopAreaDrag(event.type === 'pointercancel');
        if (this.routeDrag?.pointerId === event.pointerId) {
            if (event.type === 'pointercancel') this.cancelEdgeRouteDrag();
            else {
                const changed = this.routeDrag.changed;
                this.routeDrag = null;
                this.$refs.viewport?.releasePointerCapture?.(event.pointerId);
                if (changed) this.saveNodeLayout();
            }
            this.scheduleGraphRefresh();
            return;
        }
        if (this.selectionOrigin && event.pointerId === this.pointerId) {
            this.selectionOrigin = null;
            this.selectionBox = null;
            this.pointerId = null;
            this.$refs.viewport?.releasePointerCapture?.(event.pointerId);
            return;
        }
        if (this.pendingEdgeDrag?.pointerId === event.pointerId) {
            if (this.pendingEdgeDrag.moved) this.suppressEdgeClickUntil = Date.now() + 350;
            else if (event.type !== 'pointercancel') {
                // Capturing the pointer retargets the click; explicitly open on a tap.
                const edge = this.pendingEdgeDrag;
                this.openEdgePalette(edge.sourceId, edge.sourcePort, edge.targetId);
                this.suppressEdgeClickUntil = Date.now() + 350;
            }
            this.pendingEdgeDrag = null;
        }
        if (this.$refs.viewport?.hasPointerCapture?.(event.pointerId) && this.draggingNodeId === null) {
            this.$refs.viewport.releasePointerCapture(event.pointerId);
        }
        if (this.connecting) {
            if (event.type === 'pointercancel') this.cancelConnection();
            else {
                // Pointer capture can retarget release to the source control.
                // Resolve the actual drop position, including a detached card.
                const targetId = this.connectionTargetAt(event);
                if (targetId) this.finishConnection(targetId, event);
                else if (this.connectionDragOrigin && Math.hypot(event.clientX - this.connectionDragOrigin.x, event.clientY - this.connectionDragOrigin.y) >= 4) {
                    if (!this.openPaletteAtDrop(event)) this.cancelConnection();
                }
            }
        }
        if (this.draggingNodeId !== null && event.pointerId === this.pointerId) {
            const draggedNodeId = this.draggingNodeId;
            const draggedNodeElement = this.draggingNodeElement;
            const moved = this.nodeDragMoved;

            this.draggingNodeId = null;
            this.draggingNodeElement = null;
            this.nodeDragMoved = false;
            this.pointerId = null;
            this.$refs.viewport?.releasePointerCapture?.(event.pointerId);
            this.$refs.viewport?.classList.remove('is-node-dragging');
            draggedNodeElement?.classList.remove('workflow-node--dragging');

            if (moved) {
                this.suppressedNodeId = draggedNodeId;
                this.suppressClickUntil = Date.now() + 350;
                if (event.type === 'pointercancel') {
                    Object.assign(this.positions, this.groupDragOrigins);
                    this.applyNodePositions();
                } else {
                    window.workflowDraftFor?.(this.$wire)?.rememberMove(this.groupDragPoints, this.cardPositions());
                    this.saveNodeLayout();
                }
            }
            this.groupDragPoints = {};

            this.scheduleGraphRefresh();
            this.scheduleGraphRefreshAfterPaint();

            return;
        }

    },

    suppressNodeClick(event) {
        const target = event.target instanceof Element ? event.target : null;
        const nodeId = target?.closest('[data-workflow-node-id]')?.dataset.workflowNodeId;
        if (nodeId && (event.shiftKey || event.ctrlKey || event.metaKey)
            && target.closest('[data-workflow-node-card]') && !target.closest('button, a, input, textarea, select')) {
            event.preventDefault();
            event.stopImmediatePropagation();
            event.stopPropagation();
            return;
        }
        if (Date.now() > this.suppressClickUntil) {
            return;
        }

        if (!nodeId || nodeId !== this.suppressedNodeId) {
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();
        event.stopPropagation();
        this.suppressClickUntil = 0;
        this.suppressedNodeId = null;
    },

    scheduleGraphRefresh() {
        if (this.refreshFrame !== null) {
            return;
        }

        this.refreshFrame = window.requestAnimationFrame(() => {
            this.refreshFrame = null;
            this.drawConnections();
        });
    },

    scheduleGraphRefreshAfterPaint() {
        if (this.settleFrame !== null) {
            window.cancelAnimationFrame(this.settleFrame);
        }

        this.settleFrame = window.requestAnimationFrame(() => {
            this.settleFrame = window.requestAnimationFrame(() => {
                this.settleFrame = null;
                this.drawConnections();
            });
        });
    },

    orthogonalEdgeRoute(raw) {
        const points = [];
        for (const point of raw) {
            const last = points.at(-1), before = points.at(-2);
            if (last && point.x === last.x && point.y === last.y) continue;
            if (before && ((before.x === last.x && last.x === point.x) || (before.y === last.y && last.y === point.y))
                && (last.x-before.x)*(point.x-last.x)+(last.y-before.y)*(point.y-last.y) >= 0) points.pop();
            points.push(point);
        }
        return {d:points.map((point,index) => `${index ? 'L' : 'M'} ${point.x} ${point.y}`).join(' '),
            right:Math.max(...points.map(point=>point.x)),bottom:Math.max(...points.map(point=>point.y))};
    },

    connectionRoute(start, end, loopReturn, saved = null, sourceVector = {x:1,y:0}, targetVector = {x:-1,y:0}, lane = 0, sharedSpine = null) {
        // Route only from endpoints and a single movable middle segment. Nearby
        // cards never introduce extra bends or move a route when they change.
        if (targetVector.y > 0) {
            const old = saved?.kind === 'loop' ? saved : null;
            const y = Math.max(start.y+160,end.y+112,old?.y ?? saved?.y ?? -Infinity)+(!saved ? lane*24 : 0);
            const exitX = Math.max(start.x+24,old?.exitX ?? start.x+32);
            const points = sourceVector.y > 0 ? [start,{x:start.x,y},{x:end.x,y},end]
                : sourceVector.y < 0 ? [start,{x:start.x,y:start.y-64},{x:exitX,y:start.y-64},{x:exitX,y},{x:end.x,y},end]
                : [start,{x:exitX,y:start.y},{x:exitX,y},{x:end.x,y},end];
            const x = ((sourceVector.y > 0 ? start.x : exitX)+end.x)/2;
            return {...this.orthogonalEdgeRoute(points),x,y,
                route:{kind:'loop',exitX,entryX:end.x,y},handles:[{part:'lane',x,y}]};
        }
        if (sourceVector.y) {
            const direction = sourceVector.y < 0 ? -1 : 1;
            const gap = end.x - start.x;
            const towardInput = (end.y - start.y) * direction >= 24;
            const shortApproach = sharedSpine === null && !saved && gap < 24;
            const onSharedSpine = sharedSpine !== null && Math.abs(sharedSpine - start.x) < 0.000001;
            // An automatic branch can turn at input height when a short
            // horizontal segment is enough or its output is on the merge line.
            if (!loopReturn && !targetVector.y && targetVector.x < 0 && gap > 0 && towardInput && (shortApproach || onSharedSpine)) {
                const x = (start.x + end.x) / 2, y = end.y;
                return {...this.orthogonalEdgeRoute([start,{x:start.x,y},end]),x,y,
                    route:{kind:'curve',x:start.x,y},handles:[{part:'lane',x,y}]};
            }
            const forward = gap >= 24 && towardInput;
            const old = saved?.kind === 'loop' ? {x:saved.entryX,y:saved.y} : saved;
            const entryX = Math.min(end.x-24,sharedSpine ?? (old ? old.x : end.x-24));
            let y = old ? old.y : forward ? end.y : start.y+direction*64;
            y = direction < 0 ? Math.min(y,start.y-24) : Math.max(y,start.y+24);
            if (gap < 24) y = direction < 0 ? Math.min(y,end.y-64) : Math.max(y,end.y+64);
            if (sharedSpine !== null && Math.abs(y-end.y)<24) {
                y = start.y+direction*64;
                if (Math.abs(y-end.y)<24) y += direction*24;
            }
            // A near-target lane should meet the input directly, without a tiny final step.
            if (sharedSpine === null && forward && Math.abs(y-end.y) <= 4) y = end.y;
            const x = (start.x+entryX)/2;
            return {...this.orthogonalEdgeRoute([start,{x:start.x,y},{x:entryX,y},{x:entryX,y:end.y},end]),x,y,
                route:{kind:'curve',x:entryX,y},handles:[{part:'lane',x,y}]};
        }
        if (loopReturn || end.x <= start.x) {
            const route = saved?.kind === 'loop' ? {...saved}
                : {kind:'loop',exitX:start.x+24,entryX:end.x-24,
                    y:saved?.kind === 'curve' ? saved.y : Math.max(start.y,end.y)+144+lane*24};
            const x = (route.exitX+route.entryX)/2;
            return {...this.orthogonalEdgeRoute([start,{x:route.exitX,y:start.y},{x:route.exitX,y:route.y},
                {x:route.entryX,y:route.y},{x:route.entryX,y:end.y},end]),x,y:route.y,route,
                handles:[{part:'lane',x,y:route.y}]};
        }
        // Keep the existing persisted route format so saved workflows require
        // no migration. The old curve waypoint becomes the orthogonal spine.
        if (saved?.kind === 'loop') saved = {kind:'curve',x:(saved.exitX+saved.entryX)/2,y:saved.y};
        const margin = Math.min(24,(end.x-start.x)/2);
        const x = Math.max(start.x+margin,Math.min(end.x-margin,saved?.kind === 'curve' ? saved.x : (start.x+end.x)/2));
        if (Math.abs(start.y-end.y) <= 4) {
            // The 10px port dots cover this small visual correction. Keep the
            // nodes and their saved positions intact, with no subpixel staircase.
            const baseline = (start.y+end.y)/2;
            const requestedY = saved?.kind === 'curve' ? saved.y : baseline;
            const y = Math.abs(requestedY-baseline) <= 4 ? baseline : requestedY;
            const route = {kind:'curve',x,y};
            const from = {x:start.x,y:baseline}, to = {x:end.x,y:baseline};
            // Explicitly dragged lanes still form one rectangular detour.
            const points = y === baseline ? [from,to]
                : [from,{x:start.x+margin,y:baseline},{x:start.x+margin,y},
                    {x:end.x-margin,y},{x:end.x-margin,y:baseline},to];
            return {...this.orthogonalEdgeRoute(points),x,y,route,handles:[{part:'lane',x,y}]};
        }
        const y = (start.y+end.y)/2;
        return {...this.orthogonalEdgeRoute([start,{x,y:start.y},{x,y:end.y},end]),x,y,
            route:{kind:'curve',x,y},handles:[{part:'spine',x,y}]};
    },

    sharedInputSpines(connections) {
        const groups = new Map(), membership = new Map();
        const isCompact = item => item.endX - item.startX < 48;
        for (const item of connections) {
            if (item.loopReturn || item.button.dataset.workflowLoopFeedback === 'true'
                || item.targetVector.y || item.targetVector.x >= 0) continue;
            // A short vertical output can join at its own x without the
            // horizontal exit clearance required by an ordinary output.
            if (isCompact(item) && (item.saved || !item.sourceVector.y || item.endX - item.startX < 24
                || (item.endY - item.startY) * item.sourceVector.y < 24)) continue;
            // Keep a deliberately dragged horizontal detour independent.
            if (!item.sourceVector.y && Math.abs(item.startY-item.endY)<=4
                && item.saved?.kind === 'curve' && Math.abs(item.saved.y-item.endY)>4) continue;
            if (!groups.has(item.edge.targetId)) groups.set(item.edge.targetId,[]);
            groups.get(item.edge.targetId).push(item);
        }
        for (const candidates of groups.values()) {
            // Keep existing manually placed merge lines independent of compact branches.
            const items = candidates.some(item => item.saved) ? candidates.filter(item => !isCompact(item)) : candidates;
            if (items.length < 2) continue;
            const compact = items.some(isCompact);
            const left = Math.max(...items.map(item => item.startX + (isCompact(item) ? 0 : 24)));
            const right = Math.min(...items.map(item=>item.endX))-24;
            if (left > right) continue;
            const active = items.find(item=>this.routeDrag?.key === item.key);
            const pinned = items.flatMap(item=>item.saved?.kind === 'curve' ? [item.saved.x]
                : item.saved?.kind === 'loop' ? [(item.saved.exitX+item.saved.entryX)/2] : []);
            const desired = active?.saved?.x ?? (pinned.length ? Math.max(...pinned) : compact ? left : (left+right)/2);
            const group = {x:Math.max(left,Math.min(right,desired)),routes:[],compact};
            items.forEach(item=>membership.set(item.key,group));
        }
        return membership;
    },

    alignEdgeLayerPixels(layer) {
        const matrix = layer.getScreenCTM?.();
        const ratio = window.devicePixelRatio || 1;
        if (!matrix || !matrix.a || !matrix.d || matrix.b || matrix.c) return;
        const previous = layer.workflowPixelOffset || {x:0,y:0,scale:1};
        const scale = matrix.a*previous.scale;
        const left = matrix.e-scale*previous.x, top = matrix.f-scale*previous.y;
        const x = (Math.round(left*ratio)/ratio-left)/scale;
        const y = (Math.round(top*ratio)/ratio-top)/scale;
        // Paint SVG in screen units. An inverse scale prevents the browser from
        // stretching a cached one-pixel stroke when the graph zoom is fractional.
        const transform = `translate(${x}px, ${y}px) scale(${1/scale})`;
        if (layer.style.transform !== transform) layer.style.transform = transform;
        layer.workflowPixelOffset = {x,y,scale};
        const painted = layer.getScreenCTM();
        return {a:painted.a,b:painted.b,c:painted.c,d:painted.d,e:painted.e,f:painted.f,worldScale:scale};
    },
    pixelAlignedEdgePath(d, matrix, strokeWidth = 1) {
        if (!matrix || !matrix.a || !matrix.d || matrix.b || matrix.c) return d;
        const ratio = window.devicePixelRatio || 1;
        const phase = Math.round(strokeWidth*ratio)%2 ? .5 : 0;
        const snap = (value,scale,offset) => ((Math.round((value*scale+offset)*ratio-phase)+phase)/ratio-offset)/scale;
        return d.replace(/([ML])\s+([-\d.e+]+)\s+([-\d.e+]+)/g,(_,command,x,y) =>
            `${command} ${snap(Number(x)*(matrix.worldScale||1),matrix.a,matrix.e)} ${snap(Number(y)*(matrix.worldScale||1),matrix.d,matrix.f)}`);
    },

    edgeArrowPoints(pixelD, scale) {
        // Read the same snapped M/L segments as the line. A tight turn may
        // leave too little room at the port, so back up to the previous leg.
        const tokens = pixelD.split(' ');
        const clearance = 5 * scale + 2; // visible port radius + screen gap
        const size = Math.max(4, Math.min(9, 7 * scale));
        for (let i = tokens.length - 1; i >= 5; i -= 3) {
            const x = Number(tokens[i-1]), y = Number(tokens[i]);
            const dx = x - Number(tokens[i-4]), dy = y - Number(tokens[i-3]);
            const length = Math.hypot(dx, dy);
            const width = Math.min(size, length - clearance - (i === 5 ? clearance : 0));
            if (width < 4) continue;
            const ux = dx / length, uy = dy / length;
            const tipX = x - ux * clearance, tipY = y - uy * clearance;
            const baseX = tipX - ux * width, baseY = tipY - uy * width;
            const half = width * .45;
            return `${tipX},${tipY} ${baseX-uy*half},${baseY+ux*half} ${baseX+uy*half},${baseY-ux*half}`;
        }
        return null;
    },

    drawConnections() {
        const stage = this.$refs.stage;
        const edgeLayer = stage?.querySelector('.workflow-node-edge-layer') || this.$refs.edgeLayer;

        if (!stage || !edgeLayer) {
            return;
        }

        const pixelMatrix = this.alignEdgeLayerPixels(edgeLayer);
        const renderScale = pixelMatrix?.worldScale || 1;
        const nodes = this.nodeElements();
        const nodeById = new Map(nodes.map((node) => [node.dataset.workflowNodeId, node]));
        const runningNodes = new Set(nodes.filter(node => node.querySelector('[data-workflow-node-card]')?.dataset?.nodeRunning === 'true').map(node => node.dataset.workflowNodeId));
        const liveResults = new Map();
        if (runningNodes.size) {
            for (const result of this.$wire?.debugState?.results || this.executionState?.results || []) liveResults.set('action:' + result.id, result);
            for (const result of Object.values(this.$wire?.nodeRunResults || {})) liveResults.set('action:' + result.id, result);
        }
        const stageRect = stage.getBoundingClientRect();
        const scale = this.scale || 1;
        const paths = [];
        const controlLayer = stage.querySelector('.workflow-node-edge-controls') || this.$refs.edgeControls;
        const controls = Array.from(controlLayer?.querySelectorAll('[data-workflow-edge-source]') || []);
        const positionedControls = new Set();

        const positionControl = (button, x, y) => {
            if (!button) return;

            const remove = button.nextElementSibling;
            const paired = remove?.hasAttribute('data-workflow-edge-delete');
            // Centre the whole pair on the actual path, in canvas coordinates.
            const halfGap = paired ? ((button.getBoundingClientRect?.().width / scale || 16) + 4) / 2 : 0;
            const addX = x - halfGap;
            // Compare numeric coordinates: browsers normalize CSS decimal precision.
            if (Math.abs(parseFloat(button.style.left) - addX) > 0.01 || !button.style.left) button.style.left = `${addX}px`;
            if (Math.abs(parseFloat(button.style.top) - y) > 0.01 || !button.style.top) button.style.top = `${y}px`;
            if (button.style.visibility !== 'visible') button.style.visibility = 'visible';
            positionedControls.add(button);
            if (paired) {
                if (Math.abs(parseFloat(remove.style.left) - (x + halfGap)) > 0.01 || !remove.style.left) remove.style.left = `${x + halfGap}px`;
                if (Math.abs(parseFloat(remove.style.top) - y) > 0.01 || !remove.style.top) remove.style.top = `${y}px`;
                if (remove.style.visibility !== 'visible') remove.style.visibility = 'visible';
            }
        };
        const sourceSelector = (port) => isSwitchPort(port) ? '[data-switch-port="' + port + '"]'
            : ['yes', 'no', 'each', 'done'].includes(port)
            ? `.workflow-node-port--output-${port}`
            : '.workflow-node-port--output:not(.workflow-node-port--output-yes):not(.workflow-node-port--output-no):not(.workflow-node-port--output-each):not(.workflow-node-port--output-done)';

        const portVector = (portRect, cardRect, fallback) => {
            if (!portRect || !cardRect) {
                return fallback;
            }

            const x = portRect.left + portRect.width / 2;
            const y = portRect.top + portRect.height / 2;
            const sides = [
                {distance: Math.abs(x - cardRect.left), x: -1, y: 0},
                {distance: Math.abs(x - cardRect.right), x: 1, y: 0},
                {distance: Math.abs(y - cardRect.top), x: 0, y: -1},
                {distance: Math.abs(y - cardRect.bottom), x: 0, y: 1},
            ];

            return sides.sort((a, b) => a.distance - b.distance)[0];
        };
        let maxX = stage.clientWidth;
        let maxY = stage.clientHeight;
        let returnLane = 0;

        const connections = controls.filter((button) => button.dataset.workflowEdgeTarget).map((button) => {
            const sourceId = button.dataset.workflowEdgeSource;
            const sourcePort = button.dataset.workflowEdgePort || 'output';
            const sourceNode = nodeById.get(sourceId);
            const targetNode = nodeById.get(button.dataset.workflowEdgeTarget);

            if (!sourceNode || !targetNode) {
                return;
            }

            const sourcePortSelector = sourceSelector(sourcePort);
            const sourceCard = sourceNode.querySelector('[data-workflow-node-card]');
            const targetCard = targetNode.querySelector('[data-workflow-node-card]');
            const sourcePortElement = sourceCard?.querySelector(sourcePortSelector);
            const loopReturn = button.dataset.workflowLoopReturn === 'true';
            const targetPortElement = targetCard?.querySelector(loopReturn ? '.workflow-node-port--loop-return' : '.workflow-node-port--input');
            const sourceRect = (sourcePortElement || sourceCard || sourceNode).getBoundingClientRect();
            const targetRect = (targetPortElement || targetCard || targetNode).getBoundingClientRect();
            const sourceCardRect = sourceCard?.getBoundingClientRect();
            const targetCardRect = targetCard?.getBoundingClientRect();
            const branchDirection = ['yes','done'].includes(sourcePort) ? -1 : ['no'].includes(sourcePort) ? 1 : 0;
            const startX = ((sourcePortElement || branchDirection ? sourceRect.left + sourceRect.width / 2 : sourceRect.right) - stageRect.left) / scale;
            const sourceRatio = sourcePortElement ? 0.5 : branchDirection < 0 ? 0 : branchDirection > 0 ? 1 : 0.5;
            const startY = (sourceRect.top + sourceRect.height * sourceRatio - stageRect.top) / scale;
            const endX = ((targetPortElement || loopReturn ? targetRect.left + targetRect.width / 2 : targetRect.left) - stageRect.left) / scale;
            const endY = ((loopReturn && !targetPortElement ? targetRect.bottom ?? targetRect.top+targetRect.height : targetRect.top + targetRect.height / 2) - stageRect.top) / scale;
            // Angular routing belongs to semantic loop returns, not the position
            // of a node or an ordinary connection passing near a caption.
            const edge = {sourceId,sourcePort,targetId:button.dataset.workflowEdgeTarget};
            const sourceVector = branchDirection ? {x:0,y:branchDirection} : portVector(sourcePortElement ? sourceRect : null, sourceCardRect, {x:1,y:0});
            const targetVector = loopReturn ? {x:0,y:1} : portVector(targetPortElement ? targetRect : null, targetCardRect, {x:-1,y:0});
            const key = this.edgeRouteKey(edge);
            return {button,sourcePort,edge,key,loopReturn,startX,startY,endX,endY,sourceVector,targetVector,saved:this.edgeRoutes[key]};
        }).filter(Boolean);
        this.inputRouteGroups = this.sharedInputSpines(connections);
        connections.forEach(({button,sourcePort,edge,key,loopReturn,startX,startY,endX,endY,sourceVector,targetVector,saved}) => {
            const shared = this.inputRouteGroups.get(key);
            const level = shared && !sourceVector.y && Math.abs(startY-endY)<=4;
            const routeState = shared ? {kind:'curve',x:shared.x,y:level ? endY : saved?.y ?? (sourceVector.y ? startY+sourceVector.y*64 : (startY+endY)/2)} : saved;
            const route = this.connectionRoute({x:startX,y:level ? endY : startY},{x:endX,y:endY},loopReturn,
                routeState,sourceVector,targetVector,loopReturn ? returnLane++ : 0,shared?.x ?? null);
            if (shared) shared.routes.push({key,route:route.route});
            paths.push({d:route.d,port:sourcePort,active:button.dataset.workflowEdgeActive,loopReturn,
                edge,control:button,route:route.route,handles:route.handles});
            positionControl(button,route.x,route.y);
            maxX = Math.max(maxX,route.right);
            maxY = Math.max(maxY,route.bottom+24);
        });

        controls.filter((button) => !button.dataset.workflowEdgeTarget).forEach((button) => {
            const sourceNode = nodeById.get(button.dataset.workflowEdgeSource);

            if (!sourceNode) return;

            const port = button.dataset.workflowEdgePort || 'output';
            const card = sourceNode.querySelector('[data-workflow-node-card]') || sourceNode;
            const portElement = card.querySelector(sourceSelector(port));
            const rect = (portElement || card).getBoundingClientRect();
            const branchDirection = ['yes','done'].includes(port) ? -1 : ['no'].includes(port) ? 1 : 0;
            const startX = ((portElement || branchDirection ? rect.left + rect.width / 2 : rect.right) - stageRect.left) / scale;
            const sourceRatio = portElement ? 0.5 : branchDirection < 0 ? 0 : branchDirection > 0 ? 1 : 0.5;
            const startY = (rect.top + rect.height * sourceRatio - stageRect.top) / scale;
            // This is an affordance for another connection, not an existing edge.
            // Keep it near the card without drawing a misleading, undeletable tail.
            if (button.dataset.workflowEdgeBranch) {
                positionControl(button, startX + 12, startY + 28);
                maxX = Math.max(maxX, startX + 24);
                maxY = Math.max(maxY, startY + 40);
                return;
            }
            const loopPlaceholder = port === 'each' && button.dataset.workflowEdgeActive === undefined;
            const cardRect = loopPlaceholder ? card.getBoundingClientRect() : null;
            const buttonRadius = loopPlaceholder ? 48 : (button.getBoundingClientRect?.().width || 22 * scale) / scale / 2;
            // An adjacent card may start just 96px away on a neighbouring Switch branch.
            const distance = isSwitchPort(port) ? 78 : buttonRadius+(192-buttonRadius)*.8;
            const buttonX = loopPlaceholder ? this.snapCoordinate((cardRect.left-stageRect.left)/scale+96+(288-96)*.8)+48 : startX + (branchDirection ? 0 : distance);
            const buttonY = loopPlaceholder ? this.snapCoordinate((cardRect.top-stageRect.top)/scale)+48 : startY + branchDirection*distance;
            const endX = buttonX - (branchDirection ? 0 : buttonRadius);
            const endY = buttonY - branchDirection*buttonRadius;

            paths.push({
                d: loopPlaceholder ? this.connectionRoute({x:startX,y:startY},{x:endX,y:endY},false).d : `M ${startX} ${startY} L ${endX} ${endY}`,
                port,
                active: button.dataset.workflowEdgeActive,
                edge: {sourceId: button.dataset.workflowEdgeSource, sourcePort: port, targetId: null},
            });
            if (loopPlaceholder) {
                const returnPort = card.querySelector('.workflow-node-port--loop-return');
                const rect = returnPort?.getBoundingClientRect();
                const end = rect ? {x:(rect.left+rect.width/2-stageRect.left)/scale,y:(rect.top+rect.height/2-stageRect.top)/scale}
                    : {x:(cardRect.left+cardRect.width/2-stageRect.left)/scale,y:((cardRect.bottom ?? cardRect.top+cardRect.height)-stageRect.top)/scale};
                const feedback = this.connectionRoute({x:buttonX+48,y:buttonY},end,true,null,{x:1,y:0},{x:0,y:1});
                // The replace tile is an editor affordance, never a stored or executed action.
                paths.push({d:feedback.d,port:'output',loopReturn:true});
                maxX = Math.max(maxX,feedback.right);
                maxY = Math.max(maxY,feedback.bottom+24);
            }
            positionControl(button, buttonX, buttonY);
            maxX = Math.max(maxX, buttonX + buttonRadius);
            maxY = Math.max(maxY, buttonY + buttonRadius);
        });

        controls.forEach((button) => {
            if (!positionedControls.has(button)) {
                if (button.style.visibility !== 'hidden') button.style.visibility = 'hidden';
                const remove = button.nextElementSibling;
                if (remove?.hasAttribute('data-workflow-edge-delete') && remove.style.visibility !== 'hidden') remove.style.visibility = 'hidden';
            }
        });

        if (this.connecting && this.connectionCursor) {
            const source = nodeById.get(this.connecting.sourceId);
            const port = source?.querySelector(sourceSelector(this.connecting.sourcePort));
            if (port) {
                const rect = port.getBoundingClientRect();
                const x = (rect.left + rect.width / 2 - stageRect.left) / scale;
                const y = (rect.top + rect.height / 2 - stageRect.top) / scale;
                const endX = (this.connectionCursor.x - stageRect.left) / scale;
                const endY = (this.connectionCursor.y - stageRect.top) / scale;
                const branchDirection = ['yes','done'].includes(this.connecting.sourcePort) ? -1 : ['no'].includes(this.connecting.sourcePort) ? 1 : 0;
                const sourceVector = branchDirection ? {x:0,y:branchDirection} : {x:1,y:0};
                const returning = Boolean(this.connectionCursor.loopReturn);
                paths.push({d:this.connectionRoute({x,y},{x:endX,y:endY},returning,null,sourceVector,returning ? {x:0,y:1} : {x:-1,y:0}).d, port:this.connecting.sourcePort, preview:true});
            }
        }
        const namespace = 'http://www.w3.org/2000/svg';
        const edgePaths = paths.flatMap(({d, port, active, edge, preview, control, loopReturn, route, handles}) => {
            const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
            const completed = !preview && this.edgeCompleted(edge, active);
            const running = !preview && this.edgeRunning(edge, active, runningNodes, liveResults);

            const selected = Boolean(edge && active === undefined && this.selectedEdge && this.edgeRouteKey(edge) === this.edgeRouteKey(this.selectedEdge));
            const pixelD = this.pixelAlignedEdgePath(d,pixelMatrix,selected ? 2 : 1);
            path.setAttribute('d', pixelD);
            path.setAttribute('class', `workflow-node-edge${completed ? ' workflow-node-edge--completed' : ''}${running ? ' workflow-node-edge--running' : ''}`);
            if (loopReturn) path.setAttribute('data-workflow-loop-return', 'true');
            path.dataset.workflowEdgePort = port;
            if (active !== undefined) path.dataset.workflowEdgeActive = active;
            if (preview) path.classList.add('workflow-node-edge--preview');
            const line = [path];
            const points = edge?.targetId && this.edgeArrowPoints(pixelD, renderScale);
            if (points) {
                const arrow = document.createElementNS(namespace, 'polygon');
                arrow.setAttribute('class', 'workflow-node-edge-arrow');
                arrow.setAttribute('points', points);
                line.push(arrow);
            }
            if (!this.readOnly && edge && active === undefined) {
                const hit = document.createElementNS(namespace, 'path');
                hit.setAttribute('d', pixelD);
                hit.setAttribute('class', 'workflow-node-edge-hit');
                if (renderScale !== 1) hit.setAttribute('style', `stroke-width:${16*renderScale}px`);
                hit.dataset.source = edge.sourceId;
                hit.dataset.target = edge.targetId || '';
                hit.addEventListener('pointerdown', (event) => {
                    event.stopPropagation();
                    if (event.button !== 0) return;
                    if (edge.targetId) this.startEdgeRouteDrag(edge, route, event, handles?.[0]?.part);
                    else this.startConnection(edge.sourceId, edge.sourcePort, event);
                });
                hit.addEventListener('click', (event) => event.stopPropagation());
                if (edge.targetId && control) {
                    hit.addEventListener('pointerenter', () => this.showEdgeControls(control));
                    hit.addEventListener('pointerleave', () => this.hideEdgeControls(control));
                }
                if (selected) path.classList.add('is-selected');
                const grips = selected && route ? (handles || []).map(handle => {
                    const grip = document.createElementNS(namespace, 'circle');
                    grip.setAttribute('cx',handle.x*renderScale);
                    grip.setAttribute('cy',handle.y*renderScale);
                    grip.setAttribute('r',Math.min(20,5/scale)*renderScale);
                    grip.setAttribute('class','workflow-edge-route-handle');
                    grip.dataset.routePart = handle.part;
                    grip.addEventListener('pointerdown',event => this.startEdgeRouteDrag(edge,route,event,handle.part));
                    grip.addEventListener('click',event => event.stopPropagation());
                    return grip;
                }) : [];
                return [hit, ...line, ...grips];
            }
            return line;
        });

        edgeLayer.replaceChildren(...edgePaths);
        edgeLayer.setAttribute('width', String(Math.ceil((maxX + 96)*renderScale)));
        edgeLayer.setAttribute('height', String(Math.ceil((maxY + 96)*renderScale)));
        edgeLayer.style.overflow = 'visible';
        edgeLayer.style.pointerEvents = 'none';
    },
});

window.workflowDebugPanel = (historicalSettings = {}, replay = false) => ({
    selectedIndex: -1, selectedDebugId: null, playing: false, busy: false,
    debugTab: 'output', debugError: '', debugRequestName: null, followDebug: true,
    historyOptions: null, historyLoading: false, historyError: '',
    historyStatus: '', historyDate: '', historyFilteredOptions: null,
    replaySettingsOpen: false, replaySettingsPosition: {}, replaySettingsPlacement: null,
    replayAnchor: null, replayFrame: null,
    replayValue: null, replayValueAnchor: null, replayValuePosition: {},
    initDebugPanel() {
        this.updateDebugSelection();
        this.$watch('$wire.debugOpen', open => {
            if (!open) this.playing = false;
            this.publishDebugInspection(); this.syncDebugSettings();
        });
        this.$watch('$wire.debugState.status', () => { this.syncDebugTabs(); this.syncDebugSettings(); });
    },
    destroy() { this.playing = false; this.closeReplaySettings(); },
    debugResults() {
        const recorded = this.$wire.debugState.results || [];
        const previews = Object.values(this.$wire.nodeRunResults || {}).filter(result => result?.id && !result.historical);
        // Keep every recorded loop pass. A new test is an additional local result.
        return [...recorded, ...previews.map(result => ({...result, preview:true}))];
    },
    debugConfigured() { return Boolean(this.$wire.debugState.status); },
    openDebug() { this.$wire.$set('debugOpen',true,false); this.publishDebugInspection(); this.syncDebugSettings(); },
    debugSelectedTrigger() { return typeof this.selectedDebugId === 'string' && (this.selectedDebugId === 'trigger' || this.selectedDebugId.startsWith('trigger:')); },
    debugCurrent() {
        if (!this.debugSelectedTrigger()) return this.debugResults()[this.selectedIndex] || {};
        const active = this.selectedDebugId === (this.$wire.debugState.start_node_id || 'trigger');
        const value = active ? (this.$wire.debugState.display_trigger_data ?? []) : {message:'Этот запуск начался от другого триггера.'};
        return {id:this.selectedDebugId, name:this.debugNodeName(this.selectedDebugId), status:active ? 'completed' : 'pending',
            display_input:value, display_output:value,
            explanation:{title:active ? 'Данные запуска' : 'Триггер не участвовал в запуске', details:[], note:''}};
    },
    debugNodes() {
        const nodes = [];
        const wire = window.workflowEditorWire(this.$wire);
        const definition = wire.definition || {};
        const primary = wire.trigger || definition.trigger;
        if (primary) nodes.push({id:'trigger',name:primary.name || 'Запуск',type:primary.type});
        for (const start of definition.additional_triggers || []) nodes.push({id:start.id,name:start.name || 'Запуск',type:start.type});
        const visit = actions => (actions || []).forEach(action => {
            nodes.push({id: action.id, name: action.name || action.type, type: action.type});
            visit(action.config?.true_actions); visit(action.config?.false_actions);
        });
        visit(wire.workflowActions);
        for (const result of this.debugResults()) if (!nodes.some(node => node.id === result.id)) nodes.push({id: result.id, name: result.name || result.id, historical:true});
        return nodes;
    },
    debugNodeName(id) { return this.debugNodes().find(node => node.id === id)?.name || id || ''; },
    debugOccurrences() { return this.debugResults().map((result, index) => ({...result, index})).filter(result => result.id === this.selectedDebugId); },
    debugOccurrenceLabel(result, index) {
        const rounds = (result.iteration || []).map(round => this.debugNodeName(round.node) + ': ' + (Number(round.index) + (round.kind === 'feedback' ? 0 : 1))).join(' / ');
        return (rounds || 'Проход ' + (index + 1)) + ' · ' + this.debugStatusLabel(result.status);
    },
    selectDebugNode(id) {
        this.followDebug = false;
        this.selectedDebugId = id;
        this.selectedIndex = this.debugResults().findLastIndex(result => result.id === id);
        this.deferDebugRecord();
        this.publishDebugInspection();
        if (!replay && this.debugTab === 'settings') this.openDebugSettings();
    },
    selectDebugResult(index) {
        this.followDebug = false;
        this.selectedIndex = Number(index);
        this.selectedDebugId = this.debugCurrent().id || null;
        this.deferDebugRecord();
        this.publishDebugInspection();
        if (replay && this.replaySettingsOpen) {
            this.closeReplayValue();
            return this.renderReplaySettings();
        }
    },
    moveDebugOccurrence(direction) {
        const results = this.debugOccurrences();
        const index = results.findIndex(result => result.index === this.selectedIndex) + direction;
        if (results[index]) this.selectDebugResult(results[index].index);
    },
    updateDebugSelection(update = null) {
        if (update?.preview_node_id) {
            this.selectedDebugId = update.preview_node_id;
            this.selectedIndex = this.debugResults().findLastIndex(result => result.id === this.selectedDebugId);
            this.followDebug = false;
            this.setDebugTab('output');
        }
        if (this.followDebug) {
            this.selectedIndex = this.debugResults().length - 1;
            this.selectedDebugId = this.debugCurrent().id || this.$wire.debugState.next_id || null;
        }
        this.deferDebugRecord();
        this.publishDebugInspection();
    },
    deferDebugRecord() {
        const current = this.debugCurrent();
        this.$wire.$set?.('debugSelectedResultIndex', this.selectedIndex >= 0 && !current.preview ? this.selectedIndex : null, false);
    },
    debugOccurrencePosition() { return this.debugOccurrences().findIndex(result => result.index === this.selectedIndex); },
    canMoveDebugNode(direction) { const index = this.debugNodes().findIndex(node => node.id === this.selectedDebugId) + direction; return index >= 0 && index < this.debugNodes().length; },
    moveDebugNode(direction) { if (this.canMoveDebugNode(direction)) this.selectDebugNode(this.debugNodes()[this.debugNodes().findIndex(node => node.id === this.selectedDebugId) + direction].id); },
    debugHistoryView() { return this.$wire.debugState.status === 'historical' || this.$wire.replayRecordedOnly === true; },
    debugTabs() { return replay ? ['output'] : this.debugHistoryView() ? ['settings', 'output'] : ['settings', 'input', 'output']; },
    syncDebugTabs() {
        if (!this.debugTabs().includes(this.debugTab)) this.setDebugTab('output');
    },
    setDebugTab(tab) {
        this.debugTab = this.debugTabs().includes(tab) ? tab : 'output';
        this.syncDebugSettings();
    },
    nextDebugTab(direction) {
        const tabs = this.debugTabs();
        this.setDebugTab(tabs[(tabs.indexOf(this.debugTab) + direction + tabs.length) % tabs.length]);
        this.$nextTick(() => this.$el.querySelector('.workflow-debug-tabs [aria-selected=true]')?.focus());
    },
    debugSettingsAvailable() {
        if (this.debugHistoryView()) return false;
        const wire = window.workflowEditorWire(this.$wire);
        return this.debugSelectedTrigger() ? ['schedule', 'generic-webhook'].includes(this.selectedDebugId === 'trigger' ? wire.trigger?.type : wire.definition?.additional_triggers?.find(node => node.id === this.selectedDebugId)?.type)
            : Boolean(this.selectedDebugId && this.debugNodes().some(node => node.id === this.selectedDebugId && !node.historical));
    },
    debugHistoricalSettings() { return historicalSettings[this.selectedDebugId] ?? {}; },
    replayShowsWebhookBody() {
        return replay && Object.hasOwn(this.$wire.debugState.replay_webhook_bodies ?? {}, this.selectedDebugId);
    },
    replayWebhookBody() { return this.$wire.debugState.replay_webhook_bodies?.[this.selectedDebugId] ?? null; },
    replayActiveStart() { return this.selectedDebugId === (this.$wire.debugState.start_node_id || 'trigger'); },
    inspectReplayNode(id, wrapper) {
        if (!this.$wire.debugOpen) this.openDebug();
        this.selectDebugNode(id);
        const card = wrapper?.querySelector('[data-workflow-node-card]');
        if (!replay || !card || !this.$refs?.replayInspector) return;

        this.closeReplayValue();
        this.replayAnchor = card;
        this.replaySettingsPosition = {visibility: 'hidden'};
        this.replaySettingsOpen = true;
        const stage = card.closest('.workflow-node-editor__stage');
        if (stage && typeof MutationObserver !== 'undefined') {
            this.replayCanvasObserver ??= new MutationObserver(() => this.queueReplaySettingsPosition());
            this.replayCanvasObserver.observe(stage, {attributes: true, attributeFilter: ['style'], subtree: true});
        }
        this.$nextTick(() => this.queueReplaySettingsPosition());
        if (!this.replayShowsWebhookBody()) return this.renderReplaySettings();
    },
    async renderReplaySettings() {
        const root = this.$refs.replayInspector;
        const id = this.selectedDebugId;
        const index = this.selectedIndex;
        const target = root.querySelector('[data-local-inspector-fields]');
        if (!target) return;
        target.replaceChildren();
        const isCurrent = () => this.replaySettingsOpen && this.selectedDebugId === id && this.selectedIndex === index;
        try {
            this.replayInspectorReady ??= import('./workflow-local-inspector.mjs')
                .then(({installReplayInspector}) => installReplayInspector(root, (field, value) => this.openReplayValue(field, value)));
            const render = await this.replayInspectorReady;
            if (isCurrent()) {
                render(this.debugNodes().find(node => node.id === id), this.debugHistoricalSettings(), this.debugCurrent().replay_substitutions ?? {});
            }
        } catch {
            this.replayInspectorReady = null;
            if (isCurrent()) target.textContent = 'Не удалось показать сохранённые настройки. Обновите страницу.';
        }
        if (isCurrent()) this.queueReplaySettingsPosition();
    },
    openReplayValue(field, preview) {
        if (!this.replaySettingsOpen) return;
        this.replayValueAnchor?.setAttribute('aria-expanded', 'false');
        this.replayValueAnchor = field;
        field.setAttribute('aria-expanded', 'true');
        if (!this.replayValue) this.replayValuePosition = {visibility: 'hidden'};
        this.replayValue = preview;
        this.queueReplaySettingsPosition();
    },
    closeReplayValue(restoreFocus = false) {
        const field = this.replayValueAnchor;
        if (!field) return;
        field.setAttribute('aria-expanded', 'false');
        this.replayValueAnchor = null;
        this.replayValue = null;
        if (restoreFocus && field.isConnected) field.focus({preventScroll: true});
        this.queueReplaySettingsPosition();
    },
    escapeReplaySettings() {
        if (this.replayValue) this.closeReplayValue(true);
        else this.closeReplaySettings();
    },
    queueReplaySettingsPosition() {
        if (!this.replaySettingsOpen || this.replayFrame !== null) return;
        this.replayFrame = window.requestAnimationFrame(() => {
            this.replayFrame = null;
            this.positionReplaySettings();
        });
    },
    positionReplaySettings() {
        const card = this.replayAnchor;
        const area = card?.closest('.workflow-node-editor')?.getBoundingClientRect();
        if (!card?.isConnected || !area) return this.closeReplaySettings();
        const bounds = {left: Math.max(0, area.left), right: Math.min(window.innerWidth, area.right),
            top: Math.max(0, area.top), bottom: Math.min(window.innerHeight, area.bottom)};
        const width = Math.max(1, Math.min(428, bounds.right - bounds.left - 20));
        const fields = this.$refs.replayInspector.querySelector('.workflow-inspector__fields');
        const height = Math.min(window.innerHeight * .7, Math.max(56, fields.scrollHeight + 2));
        const caption = card.querySelector('.workflow-node-card__caption')?.getBoundingClientRect();
        const placed = window.workflowInspectorPlacement(card.getBoundingClientRect(), bounds, width, height, false, 0, caption);
        let left = placed.left;
        if (this.replayValue) {
            const available = bounds.right - bounds.left - 20;
            const gap = 12;
            if (available >= width + gap + 272) {
                const valueWidth = Math.min(380, available - width - gap);
                left = Math.min(left, bounds.right - 10 - width - gap - valueWidth);
                const maxHeight = Math.min(bounds.bottom - bounds.top - 20, window.innerHeight * .65);
                const top = Math.min(placed.top, bounds.bottom - maxHeight - 10);
                this.replayValuePosition = {left: left + width + gap + 'px', top: top + 'px', width: valueWidth + 'px', maxHeight: maxHeight + 'px'};
            } else {
                this.replayValuePosition = {right: window.innerWidth - bounds.right + 10 + 'px', bottom: window.innerHeight - bounds.bottom + 10 + 'px',
                    width: Math.max(1, Math.min(380, available)) + 'px', maxHeight: Math.min(bounds.bottom - bounds.top - 20, window.innerHeight * .4) + 'px'};
            }
        }
        this.replaySettingsPlacement = placed.arrow;
        this.replaySettingsPosition = {left: left + 'px', top: placed.top + 'px', width: width + 'px',
            maxHeight: placed.maxHeight + 'px', '--inspector-arrow-offset': Math.max(14, Math.min(width - 14, (placed.offset ?? width / 2) + placed.left - left)) + 'px'};
    },
    dismissReplaySettings(event) {
        if (!this.replaySettingsOpen || this.$refs.replayInspector.contains(event.target) || this.$refs.replayValuePanel?.contains(event.target)) return;
        if (event.target.closest?.('[data-workflow-node-card], .workflow-canvas-controls, .workflow-canvas-execution-controls')) return;
        this.closeReplaySettings();
    },
    closeReplaySettings() {
        this.replaySettingsOpen = false;
        this.closeReplayValue();
        this.replayAnchor = null;
        this.replayCanvasObserver?.disconnect();
        if (this.replayFrame !== null) window.cancelAnimationFrame(this.replayFrame);
        this.replayFrame = null;
    },
    syncDebugSettings() {
        const open = Boolean(this.$wire.debugOpen && this.debugTab === 'settings' && this.debugSettingsAvailable());
        const detail = {componentId:this.$wire.$id, open, nodeId:this.debugSelectedTrigger() ? this.selectedDebugId : 'action:' + this.selectedDebugId, name:this.debugNodeName(this.selectedDebugId), slotId:'workflow-debug-settings-' + this.$wire.$id};
        const announce = () => window.dispatchEvent(new CustomEvent('workflow-debug-settings', {detail}));
        if (this.$nextTick) this.$nextTick(announce); else announce();
    },
    debugHistoryLabel() { return this.$wire.debugState.run_id ? 'История · #' + this.$wire.debugState.run_id : 'История'; },
    historyMenuRuns() { return ((this.historyStatus || this.historyDate) ? this.historyFilteredOptions : this.historyOptions) ?? []; },
    async loadDebugHistory(refresh = false, menu = false) {
        const status = menu ? this.historyStatus : '';
        const date = menu ? this.historyDate : '';
        const filtered = Boolean(status || date);
        const key = filtered ? 'historyFilteredOptions' : 'historyOptions';
        if (this.historyLoading || (!refresh && this[key] !== null)) return;
        this.historyLoading = true; this.historyError = '';
        if (filtered) this.historyFilteredOptions = null;
        try {
            const runs = filtered ? await this.$wire.recentDebugRuns(true, status || null, date || null) : await this.$wire.recentDebugRuns(true);
            this[key] = Object.entries(runs || {})
                .map(([id, run]) => ({id: Number(id), ...(typeof run === 'string' ? {label: run} : run)}))
                .sort((a, b) => b.id - a.id);
        }
        catch { this.historyError = 'Не удалось загрузить историю. Попробуйте обновить список.'; }
        finally { this.historyLoading = false; }
    },
    async inspectDebugRun(id) {
        if (this.busy || this.playing) return;
        const selected = this.selectedDebugId;
        if (await this.debugRequest('inspectWorkflowDebugRun', Number(id)) === false) return;
        this.syncDebugTabs();
        this.$refs.debugHistory.open = false;
        this.selectDebugNode(this.debugNodes().some(node => node.id === selected) ? selected : this.debugResults().at(-1)?.id || this.$wire.debugState.start_node_id || 'trigger');
    },
    debugCanvasState() {
        const state = this.$wire.debugState;
        // Single-node play records results separately from a step-debug session.
        // Keep its badges across form morphs without changing the recorded trail.
        const previews = Object.values(this.$wire.nodeRunResults || {}).filter(result => result?.id);
        const ids = new Set(previews.map(result => result.id));
        const results = previews.length ? [...this.debugResults().filter(result => !ids.has(result.id)), ...previews] : (state.results || []);
        if (this.$wire.debugOpen && !this.followDebug && this.selectedIndex >= 0 && this.debugConfigured()) {
            const selected = this.debugCurrent();
            // Keep the selected loop pass while retaining every other node's known status.
            if (selected.id) return {...state, results:[...results.filter(result => result.id !== selected.id), selected], next_id:state.next_id ?? null};
        }
        return previews.length ? {...state, results} : state;
    },
    publishDebugInspection() { window.dispatchEvent(new CustomEvent('workflow-debug-inspection', {detail:{componentId:this.$wire.$id,state:this.debugCanvasState()}})); },
    debugStatusLabel(value) { return {completed:'Выполнено', success:'Выполнено', simulated:'Без изменений', skipped:'Пропущено', failed:'Ошибка', error:'Ошибка', validation_error:'Ошибка настроек'}[value] || 'Ещё не выполнялась'; },
    debugRunLabel() {
        if (this.busy && this.debugRequestName !== 'nextWorkflowDebugStep') return {startWorkflowDebug:'Подготовка запуска',editWorkflowDebugInput:'Подготовка данных',closeWorkflowDebugger:'Закрытие'}[this.debugRequestName] || 'Загрузка';
        if (this.busy) return this.playing ? 'Выполняется' : 'Ожидаем завершения шага';
        if (this.debugCurrent().preview) return 'Проверка ноды';
        return {ready:'Пауза', completed:'Завершено', failed:'Ошибка', stale:'Схема изменена', expired:'Сессия истекла', historical:'История'}[this.$wire.debugState.status] || 'Подготовка';
    },
    debugModeLabel() {
        if (this.debugCurrent().preview) return this.debugCurrent().real === false ? 'Без записи в CRM' : 'Реальные действия';
        if (this.$wire.debugState.status === 'historical') return 'Сохранённые данные';
        return (this.debugConfigured() ? this.$wire.debugState.real : this.$wire.debugReal) ? 'Реальные действия' : 'Без записи в CRM';
    },
    debugInputValue() { return this.debugCurrent().display_input ?? {message:'Входные данные этого шага не записаны.'}; },
    debugOutputValue() { return this.debugCurrent().display_output ?? {message:'Выходные данные этого шага не записаны.'}; },
    debugOutputEmpty() { const value = this.debugOutputValue(); return Array.isArray(value) ? value.length === 0 : value !== null && typeof value === 'object' && Object.keys(value).length === 0; },
    debugExplanation() { return this.debugCurrent().explanation || {title:this.debugStatusLabel(this.debugCurrent().status), details:[], note:this.debugCurrent().error || ''}; },
    async debugRequest(method, ...params) {
        if (this.busy) return false;
        this.busy = true; this.debugError = ''; this.debugRequestName = method;
        try { return await this.$wire[method](...params); }
        catch {
            this.playing = false;
            this.debugError = method === 'nextWorkflowDebugStep'
                ? 'Связь с сервером потеряна. Шаг мог выполниться. Проверьте историю перед повторным запуском.'
                : 'Не удалось связаться с сервером. Повторите действие после восстановления соединения.';
            return false;
        }
        finally { this.busy = false; this.debugRequestName = null; this.updateDebugSelection(); }
    },
    async startDebug(continuous = false) {
        if (this.busy || this.playing) return;
        this.followDebug = true;
        if (await this.debugRequest('startWorkflowDebug')) {
            if (continuous) await this.runDebug();
        } else if (!this.debugError) this.debugError = 'Запуск не начат. Проверьте входные данные и подтверждение реальных действий.';
    },
    async nextDebug(follow = true) {
        if (this.busy || this.$wire.debugState.status !== 'ready' || this.debugError) return false;
        if (follow) this.followDebug = true;
        return this.debugRequest('nextWorkflowDebugStep');
    },
    async runDebug() {
        if (this.busy || this.playing || this.$wire.debugState.status !== 'ready' || this.debugError) return;
        this.playing = true;
        try { while (this.playing && this.$wire.debugOpen && await this.nextDebug(false)) {} }
        finally { this.playing = false; }
    },
    async resetDebug() {
        if (this.busy || this.playing) return;
        if (await this.debugRequest('editWorkflowDebugInput') === false) return;
        this.selectedIndex = -1; this.selectedDebugId = null; this.followDebug = true;
        this.setDebugTab('output');
    },
    async closeDebug() {
        this.playing = false;
        // An in-flight real action cannot be cancelled by closing its UI.
        if (!this.busy) { this.$wire.$set('debugOpen',false,false); this.publishDebugInspection(); this.syncDebugSettings(); }
    },
    async openDebugSettings() {
        if (this.busy || this.playing || !this.selectedDebugId) return;
        this.setDebugTab('settings');
    },
});

window.workflowValueClipboard = () => ({
    copiedRow: null,
    copyError: '',
    copyTimer: null,
    copyPosition: null,
    copySequence: 0,
    clearCopyFeedback() {
        this.copySequence++;
        window.clearTimeout(this.copyTimer);
        this.copyTimer = null;
        this.copiedRow = null;
        this.copyPosition = null;
    },
    destroy() { this.clearCopyFeedback(); },
    async copyValue(value, id, anchor = null) {
        this.clearCopyFeedback();
        this.copyError = '';
        const sequence = this.copySequence;
        try {
            // Copy the value, not the expression, JSON key, quotes or comma.
            await navigator.clipboard.writeText(typeof value === 'string' ? value : (JSON.stringify(value) ?? 'null'));
            if (sequence !== this.copySequence || (anchor && (!anchor.isConnected || !anchor.getClientRects().length))) return;
            if (anchor) {
                const rect = anchor.getBoundingClientRect();
                // Match the compact notice size and keep it inside the viewport.
                this.copyPosition = {
                    left: Math.max(8, Math.min(rect.left, window.innerWidth - 118 - 8)),
                    top: Math.max(8, Math.min(rect.top >= 40 ? rect.top - 34 : rect.bottom + 8, window.innerHeight - 26 - 8)),
                };
            }
            this.copiedRow = id;
            this.copyTimer = window.setTimeout(() => this.clearCopyFeedback(), 1500);
        } catch {
            if (sequence === this.copySequence) this.copyError = 'Не удалось скопировать. Выделите значение и нажмите Ctrl+C.';
        }
    },
});

window.workflowJsonViewer = (initialValue, expandedByDefault = false) => ({
    ...window.workflowValueClipboard(),
    value: initialValue,
    signature: null,
    collapsed: [],
    initialized: false,
    init() {
        this.signature = JSON.stringify(this.value);
        this.resetFolding();
        this.initialized = true;
    },
    setValue(value) {
        const signature = JSON.stringify(value);
        if (this.signature === signature && this.initialized) return;
        this.value = value;
        this.signature = signature;
        this.resetFolding();
        this.initialized = true;
    },
    type(value) {
        if (value === null) return 'null';
        if (typeof value === 'boolean') return 'bool';
        if (typeof value === 'number') return Number.isInteger(value) ? 'int' : 'float';
        if (typeof value === 'string') return 'string';
        return 'punctuation';
    },
    entries(value) {
        if (Array.isArray(value)) return value.map((child, index) => [String(index), child]);
        if (value && typeof value === 'object') return Object.entries(value);
        return [];
    },
    branchPaths(value = this.value, path = '$', depth = 0, result = []) {
        const entries = this.entries(value);
        if (entries.length) result.push({path, depth});
        entries.forEach(([key, child]) => {
            if (child && typeof child === 'object') this.branchPaths(child, path + '.' + key, depth + 1, result);
        });
        return result;
    },
    resetFolding() {
        this.collapsed = expandedByDefault ? [] : this.branchPaths().filter((branch) => branch.depth >= 1).map((branch) => branch.path);
    },
    toggle(path) {
        this.collapsed = this.collapsed.includes(path)
            ? this.collapsed.filter((item) => item !== path)
            : [...this.collapsed, path];
    },
    get rows() {
        const rows = [];
        const visit = (value, path = '$', depth = 0, label = '', comma = '', parentArray = false) => {
            const isArray = Array.isArray(value);
            const isObject = value !== null && typeof value === 'object' && !isArray;
            const entries = this.entries(value);
            const container = isArray || isObject;
            const open = isArray ? '[' : '{';
            const close = isArray ? ']' : '}';
            const collapsed = container && this.collapsed.includes(path);
            const key = depth === 0 || parentArray ? '' : JSON.stringify(label) + ': ';

            if (!container) {
                rows.push({id: path, path, depth, label: key, type: this.type(value), value, branch: false, collapsed: false, text: (JSON.stringify(value) ?? 'null') + comma});
                return;
            }

            rows.push({
                id: path + ':open', path, depth, label: key, type: 'punctuation',
                branch: entries.length > 0, collapsed, value,
                text: open + (collapsed ? ' … ' + close + comma : entries.length ? '' : close + comma),
            });

            if (!collapsed && entries.length) {
                entries.forEach(([childKey, child], index) => visit(child, path + '.' + childKey, depth + 1, childKey, index < entries.length - 1 ? ',' : '', isArray));
                rows.push({id: path + ':close', path, depth, label: '', type: 'punctuation', branch: false, collapsed: false, closing: true, text: close + comma});
            }
        };
        visit(this.value);
        return rows;
    },
});

window.workflowExpressionPicker = (sources, customFields = []) => ({
    ...window.workflowValueClipboard(),
    // Source data is immutable for this keyed panel; only selection/folding needs reactivity.
    sources: Object.freeze(sources), customFields: Object.freeze(customFields), selectedId: sources.findLast(source => source.available)?.id ?? sources.at(-1)?.id ?? '', limit: 30,
    field: null, fieldLabel: '', preview: null, expanded: [], collapsedJson: [],
    get selectedSource() { return this.sources.find(source => source.id === this.selectedId); },
    get jsonRows() {
        const fields = this.selectedSource?.fields ?? [];
        const children = new Map();
        for (const field of fields) {
            const siblings = children.get(field.parent) ?? [];
            siblings.push(field); children.set(field.parent, siblings);
        }
        const rows = [];
        const visit = (item, depth, comma = '', parentType = null) => {
            const container = ['array', 'object'].includes(item.type);
            const nested = children.get(item.key) ?? [];
            const open = item.type === 'array' ? '[' : '{';
            const close = item.type === 'array' ? ']' : '}';
            const collapsed = this.collapsedJson.includes(item.key);
            const label = depth && parentType !== 'array' ? JSON.stringify(item.label) + ': ' : '';
            const value = container || !item.available ? 'null' : JSON.stringify(item.value) ?? 'null';
            const arrayPreview = item.type === 'array' && !nested.length && item.count > 0 ? `[${item.count} элементов]` : null;
            rows.push({id: item.key + ':value', item, depth, label, type: container ? 'punctuation' : item.type,
                value: container ? (item.type === 'array' ? [] : {}) : item.value,
                copyable: item.available && (!container || item.count === 0),
                insertable: !item.available && !!item.expression,
                branch: container && nested.length > 0, collapsed,
                text: container ? (arrayPreview ? arrayPreview + comma : open + (collapsed ? ' … ' + close + comma : nested.length ? '' : close + comma)) : (item.available ? value : '—') + comma});
            if (container && nested.length && !collapsed) {
                nested.forEach((child, index) => visit(child, depth + 1, index < nested.length - 1 ? ',' : '', item.type));
                rows.push({id: item.key + ':close', depth, label: '', type: 'punctuation', text: close + comma});
            }
        };
        if (fields[0]) visit(fields[0], 0);
        return rows;
    },
    toggleJson(item) { this.collapsedJson = this.collapsedJson.includes(item.key) ? this.collapsedJson.filter(key => key !== item.key) : [...this.collapsedJson, item.key]; },
    get treeFields() {
        const fields = this.selectedSource?.fields ?? [];
        const parents = new Map(fields.map(item => [item.key, item.parent]));
        const branches = new Set(fields.map(item => item.parent).filter(key => key != null));
        return fields.filter(item => {
            if (item.key === '' && branches.has('')) return false;
            let parent = item.parent;
            while (parent != null && parent !== '') {
                if (!this.expanded.includes(parent)) return false;
                parent = parents.get(parent);
            }
            return true;
        }).map(item => ({...item, branch: branches.has(item.key)}));
    },
    get visibleFields() { return this.treeFields.slice(0, this.limit); },
    toggleField(item) { this.expanded = this.expanded.includes(item.key) ? this.expanded.filter(key => key !== item.key) : [...this.expanded, item.key]; },
    fieldSummary(item) {
        if (item.type === 'array') return item.count == null ? '[]' : '[' + item.count + ']';
        if (item.type === 'object') return '{}';
        return item.available ? this.valueText(item.value) : '—';
    },
    rememberField(event) {
        const field = event.target;
        const scope = this.$el.closest('.workflow-inspector, .fi-modal-window');
        if (!field?.matches?.('input:not([type=hidden]):not([type=search]):not([type=checkbox]):not([type=radio]):not([type=number]), textarea') || field.closest('.workflow-expression-picker') || field.readOnly || field.disabled || !scope?.contains(field)) return;
        // Select dropdowns contain text search inputs, but those are not configuration values.
        if (!field.hasAttribute('data-workflow-value-input') && !Array.from(field.attributes).some((attribute) => attribute.name.startsWith('wire:model'))) return;
        field.closest('.workflow-value-field')?.dispatchEvent(new CustomEvent('workflow-expression-suggestions', {detail: {sources: this.sources, customFields: this.customFields}}));
        // Item keys are relative to one collection element. A full expression
        // from the reference picker must never be inserted into this field.
        if (field.hasAttribute('data-workflow-filter-item-field')) { this.field = null; return; }
        this.field = field;
        this.fieldLabel = field.closest('.fi-fo-field')?.querySelector('label')?.textContent?.trim() || field.getAttribute('aria-label') || 'выбранное поле';
        this.refreshPreview();
    },
    valueText(value) { const text = typeof value === 'string' ? value : JSON.stringify(value); return (text ?? 'null').slice(0, 180); },
    async insert(item) {
        if (!item?.expression) return;
        if (!this.field?.isConnected) {
            try { await navigator.clipboard.writeText(item.expression); this.preview = 'Скопировано'; } catch { this.preview = item.expression; }
            return;
        }
        const field = this.field;
        field.closest('.workflow-value-field')?.dispatchEvent(new CustomEvent('workflow-expression-field'));
        const isCode = Array.from(field.attributes).some(attribute => attribute.name.startsWith('wire:model') && attribute.value.endsWith('.javascript_code'));
        const expression = isCode ? item.expression.replace(/^\{\{\s*|\s*\}\}$/g, '') : item.expression;
        const start = field.selectionStart ?? field.value.length;
        const end = field.selectionEnd ?? start;
        const value = field.value.slice(0, start) + expression + field.value.slice(end);
        const prototype = field.tagName === 'TEXTAREA' ? HTMLTextAreaElement.prototype : HTMLInputElement.prototype;
        Object.getOwnPropertyDescriptor(prototype, 'value').set.call(field, value);
        field.dispatchEvent(new Event('input', {bubbles:true}));
        field.dispatchEvent(new Event('change', {bubbles:true}));
        field.focus();
        try { field.setSelectionRange?.(start + expression.length, start + expression.length); } catch { /* Some input types do not expose a text selection. */ }
        this.refreshPreview();
    },
    updatePreview(event) { if (event.target === this.field) this.refreshPreview(); },
    refreshPreview() {
        if (!this.field?.value.includes('{{')) { this.preview = null; return; }
        const fields = this.sources.flatMap((source) => source.fields);
        this.preview = this.field.value.replace(/\{\{\s*([^{}]+?)\s*\}\}/g, (full, expression) => {
            const item = fields.find((item) => item.expression.replace(/^\{\{\s*|\s*\}\}$/g, '') === expression.trim());
            return item?.available ? this.fieldSummary(item) : '⟨нет данных этого шага⟩';
        });
    },
});

window.workflowHeadersField = (state) => ({
    state, rows: [], raw: '', mode: 'fields', error: '', signature: '', nextId: 0,
    parseRows(value) {
        try {
            const parsed = typeof value === 'string' ? JSON.parse(value || '{}') : (value ?? {});
            if (Array.isArray(parsed)) {
                if (!parsed.every(row => row && typeof row === 'object' && Object.hasOwn(row, 'name') && Object.hasOwn(row, 'value'))) return null;
                return parsed.map(row => ({name: row.name, value: row.value}));
            }
            return parsed && typeof parsed === 'object' ? Object.entries(parsed).map(([name, value]) => ({name, value})) : null;
        } catch { return null; }
    },
    init() {
        this.loadState();
        this.$watch('state', () => { if (JSON.stringify(this.state) !== this.signature) this.loadState(); });
    },
    loadState() {
        this.signature = JSON.stringify(this.state);
        const rows = this.parseRows(this.state);
        this.rows = (rows ?? []).map(row => ({...row, id: ++this.nextId}));
        this.mode = rows === null || rows.some(row => row.value !== null && typeof row.value === 'object') ? 'json' : 'fields';
        this.raw = this.jsonText();
    },
    jsonText() {
        if (typeof this.state === 'string') return this.state;
        const rows = this.parseRows(this.state);
        // Never lose invalid or duplicate rows when changing the presentation.
        const object = rows && rows.every(row => typeof row.name === 'string') && new Set(rows.map(row => row.name)).size === rows.length;
        return JSON.stringify(object ? Object.fromEntries(rows.map(row => [row.name, row.value])) : this.state, null, 2);
    },
    setMode(mode) {
        this.error = '';
        if (mode === 'fields') {
            const rows = this.parseRows(this.state);
            if (rows === null || rows.some(row => row.value !== null && typeof row.value === 'object')) {
                this.error = 'Для целой переменной или сложного значения используйте JSON.';
                return;
            }
            this.rows = rows.map(row => ({...row, id: ++this.nextId}));
        } else this.raw = this.jsonText();
        this.mode = mode;
    },
    syncRows() {
        this.state = this.rows.map(({name, value}) => ({name, value}));
        this.signature = JSON.stringify(this.state);
    },
    syncJson() { this.state = this.raw; this.signature = JSON.stringify(this.state); },
    addRow() { this.rows.push({id: ++this.nextId, name: '', value: ''}); this.syncRows(); },
    removeRow(id) { this.rows = this.rows.filter(row => row.id !== id); this.syncRows(); },
});

window.workflowFilterItemFields = (sources, expression) => {
    const topLevel = keys => [...new Set(keys)].filter(key => /^[\p{L}_][\p{L}\p{N}_-]*$/u.test(key));
    const normalize = value => String(value ?? '').trim()
        .replace(/^\{\{\s*|\s*\}\}$/g, '')
        .replace(/\$node\[(["'])(.*?)\1\]\.json/g, (_, quote, name) => '$(' + JSON.stringify(name) + ')')
        .replace(/\$\('([^']*)'\)/g, (_, name) => '$(' + JSON.stringify(name) + ')').trim();
    const selected = normalize(expression);
    if (!selected) return [];
    const ordered = sources.filter(source => source.id !== '$vars').flatMap(source => source.fields || []);
    let list = ordered.find(field => field.type === 'array' && field.expression && normalize(field.expression) === selected);
    if (!list && /^\$json(?:\.items)?$/.test(selected)) {
        const source = sources.filter(item => item.id !== '$vars').at(-1);
        list = source?.fields.find(field => field.type === 'array' && (selected === '$json' ? field.key === '' : ['', '.items'].includes(field.key)));
    }
    if (!list && selected.startsWith('[')) {
        try {
            const items = JSON.parse(selected);
            if (Array.isArray(items)) return topLevel(items.slice(0, 20).flatMap(item => item && typeof item === 'object' && !Array.isArray(item) ? Object.keys(item) : []));
        } catch { /* A draft JSON value is not a source. */ }
    }
    return topLevel(list?.item_fields || []);
};

window.workflowFilterItemPath = (value, collection) => {
    const field = String(value ?? '').trim();
    const source = String(collection ?? '').trim().match(/^\{\{\s*(.*?)\s*\}\}$/s)?.[1]?.trim();
    const expression = field.match(/^\{\{\s*(.*?)\s*\}\}$/s)?.[1]?.trim();
    if (!source || !expression || !expression.startsWith(source)) return field;
    let suffix = expression.slice(source.length);
    if (suffix.startsWith('[0]')) suffix = suffix.slice(3);
    const path = suffix.startsWith('.') ? suffix.slice(1) : '';
    return /^[\p{L}_][\p{L}\p{N}_-]*$/u.test(path) ? path : field;
};

// Autocomplete is positioned in viewport coordinates, outside scrollable forms.
window.workflowSuggestionPlacement = (anchor, viewport, contentHeight = 230) => {
    const margin = 8, gap = 4;
    const width = Math.min(Math.max(anchor.width, 160), Math.max(1, viewport.width - margin * 2));
    const below = Math.max(0, viewport.height - margin - anchor.bottom - gap);
    const above = Math.max(0, anchor.top - margin - gap);
    const preferred = Math.min(230, Math.max(1, contentHeight));
    const down = below >= preferred || below >= above;
    const maxHeight = Math.min(preferred, down ? below : above);
    return {
        left: Math.max(margin, Math.min(anchor.left, viewport.width - width - margin)),
        top: down ? Math.max(margin, anchor.bottom + gap) : Math.max(margin, anchor.top - gap - maxHeight),
        width, maxHeight,
    };
};

window.workflowValueField = (state, filterItemsPath = null, collectionRulesPath = null, options = {}) => ({
    state, filterItemsPath, collectionRulesPath, options,
    selectedOptionValues() { return Array.isArray(this.state) ? this.state : []; },
    hasSelectedOption(value) { return this.selectedOptionValues().some(item => String(item) === String(value)); },
    addSelectedOption(value) {
        if (value !== '' && value != null && !this.hasSelectedOption(value)) this.state = [...this.selectedOptionValues(), value];
    },
    removeSelectedOption(value) { this.state = this.selectedOptionValues().filter(item => String(item) !== String(value)); },
    mode: 'value', sources: [], customFields: [], suggestions: [], suggestionIndex: 0, tokenStart: 0, tokenEnd: 0,
    suggestionPosition: {visibility:'hidden'}, suggestionCleanup: null,
    clampNumber(event) {
        const input = event.target;
        if (this.mode === 'expression' || input.type !== 'number' || input.value === '') return;
        const value = Number(input.value);
        if (!Number.isFinite(value)) return;
        const minimum = input.min == null || input.min === '' ? -Infinity : Number(input.min);
        const maximum = input.max == null || input.max === '' ? Infinity : Number(input.max);
        const bounded = Math.min(maximum, Math.max(minimum, value));
        if (bounded === value) return;
        input.value = String(bounded);
        this.state = input.value;
    },
    init() {
        this.$watch?.('suggestions', items => {
            this.suggestionCleanup?.();
            this.suggestionCleanup = null;
            if (!items.length) { this.suggestionPosition = {visibility:'hidden'}; return; }
            const onPointer = event => {
                if (this.$refs?.value?.contains(event.target) || this.$refs?.suggestionList?.contains(event.target)) return;
                this.dismissSuggestions();
            };
            const onPicker = () => this.dismissSuggestions();
            // Inspector controls stop bubbling clicks, so dismiss during capture.
            document.addEventListener('pointerdown', onPointer, true);
            window.addEventListener('workflow-compact-picker-open', onPicker, true);
            this.suggestionCleanup = () => {
                document.removeEventListener('pointerdown', onPointer, true);
                window.removeEventListener('workflow-compact-picker-open', onPicker, true);
            };
            this.suggestionPosition = {visibility:'hidden'};
            this.$nextTick(() => this.positionSuggestions());
        });
        if (typeof this.state === 'boolean') this.state = this.state ? '1' : '0';
        this.mode = !this.filterItemsPath && typeof this.state === 'string' && this.state.includes('{{') ? 'expression' : 'value';
        if (this.filterItemsPath) {
            let collection = '';
            try { collection = this.$wire.$get(this.filterItemsPath) ?? ''; } catch { /* The form can be changing nodes. */ }
            this.state = window.workflowFilterItemPath(this.state, collection);
        }
    },
    dismissSuggestions() {
        this.suggestionCleanup?.();
        this.suggestionCleanup = null;
        this.suggestions = [];
        this.suggestionPosition = {visibility:'hidden'};
    },
    destroy() {
        this.suggestionCleanup?.();
        this.suggestionCleanup = null;
    },
    positionSuggestions() {
        const input = this.$refs?.value, popup = this.$refs?.suggestionList;
        if (!this.suggestions.length || !input?.isConnected || !popup) {
            this.suggestionPosition = {visibility:'hidden'};
            return;
        }
        const anchor = input.getBoundingClientRect();
        const viewport = {width:document.documentElement.clientWidth, height:document.documentElement.clientHeight};
        const scrollArea = input.closest('.workflow-inspector__fields')?.getBoundingClientRect();
        if (!anchor.width || !anchor.height || anchor.bottom <= Math.max(0,scrollArea?.top ?? 0)
            || anchor.top >= Math.min(viewport.height,scrollArea?.bottom ?? viewport.height)) {
            this.suggestions = [];
            this.suggestionPosition = {visibility:'hidden'};
            return;
        }
        const placed = window.workflowSuggestionPlacement(anchor, viewport, popup.scrollHeight || 230);
        this.suggestionPosition = {left:placed.left+'px',top:placed.top+'px',width:placed.width+'px',maxHeight:placed.maxHeight+'px',visibility:'visible'};
    },
    suggest(event) {
        const field = event.target;
        if (!field?.hasAttribute?.('data-workflow-value-input')) return;
        const text = field.value;
        if (this.filterItemsPath) {
            let itemsExpression = '';
            try { itemsExpression = this.$wire.$get(this.filterItemsPath) ?? ''; } catch { /* The form can be changing nodes. */ }
            const keys = window.workflowFilterItemFields(this.sources, itemsExpression);
            this.tokenStart = 0;
            this.tokenEnd = text.length;
            this.suggestions = keys.filter(key => key.toLocaleLowerCase().startsWith(text.toLocaleLowerCase()) && key !== text)
                .slice(0, 8).map(key => ({source: 'Элемент списка', label: key, expression: key, replacement: key}));
            this.suggestionIndex = 0;
            return;
        }
        const cursor = field.selectionStart ?? text.length;
        const before = text.slice(0, cursor);
        const start = before.lastIndexOf('{{');
        if (start < 0 || before.slice(start).includes('}}')) { this.suggestions = []; return; }
        this.mode = 'expression';
        this.tokenStart = start;
        const close = text.indexOf('}}', cursor);
        const nextOpen = text.indexOf('{{', cursor);
        this.tokenEnd = close >= 0 && (nextOpen < 0 || close < nextOpen) ? close + 2 : cursor;
        const expression = before.slice(start + 2).trim();
        const query = expression.toLocaleLowerCase();
        const wrap = value => '{{ ' + value + ' }}';
        const root = expression.match(/^\$\(\s*(["']?)([^"']*)$/u);
        const customField = expression.match(/^(.*\.cf)\(\s*(\d*)$/u);
        const member = expression.match(/^(.*)\.([\p{L}\p{N}_-]*)$/u);
        let candidates;
        if (root) {
            // Complete the node first, instead of flooding the list with its children.
            candidates = this.sources.filter(source => source.id !== '$vars' && source.name.toLocaleLowerCase().startsWith(root[2].toLocaleLowerCase()))
                .map(source => ({source: source.name, label: 'Результат ноды', expression: wrap('$(' + JSON.stringify(source.name) + ')')}));
        } else if (customField) {
            const aliases = {lead: 'leads', contact: 'contacts', company: 'companies', customer: 'customers'};
            const entity = aliases[customField[1].slice(0, -3)];
            const labels = {leads: 'Сделка', contacts: 'Контакт', companies: 'Компания', customers: 'Покупатель'};
            // Replace the argument only: keep the selected source and any following property.
            this.tokenStart = cursor - customField[2].length;
            const tail = text.slice(cursor).match(/^\d*\s*\)?/u)?.[0] ?? '';
            this.tokenEnd = cursor + tail.length;
            const closing = close >= 0 && (nextOpen < 0 || close < nextOpen) ? '' : ' }}';
            candidates = this.customFields.filter(field => (!entity || entity === field.entity) && String(field.id).startsWith(customField[2]))
                .map(field => ({source: labels[field.entity] || 'Поле', label: field.label + ' · ID ' + field.id,
                    expression: wrap(customField[1] + '(' + field.id + ')'), replacement: field.id + ')' + closing}));
        } else {
            const normalized = value => value.replace(/\$\('([^']*)'\)/gu, (_, name) => '$(' + JSON.stringify(name) + ')').toLocaleLowerCase();
            const search = normalized(query);
            candidates = this.sources.flatMap(source => (source.fields || []).flatMap(item => {
                const base = item.expression?.replace(/^\{\{\s*|\s*\}\}$/g, '').trim();
                if (this.collectionRulesPath) {
                    if (item.type !== 'array' || !base) return [];
                    // A filter tests this key on every item, not on first()/last().
                    // Store the collection as a whole and the item key in its rule.
                    return [{...item, source: source.name, label: 'Весь список', searchExpression: wrap(base + '.')},
                        ...(item.item_fields || []).filter(key => /^[\p{L}_][\p{L}\p{N}_-]*$/u.test(key))
                            .map(key => ({source: source.name, label: 'Элемент коллекции · ' + key,
                                expression: wrap(base + '.' + key), replacement: wrap(base), itemField: key}))];
                }
                if (item.type !== 'array' || !base) return [{...item, source: source.name}];
                // The node returns a list, not an object with these properties.
                // Offer its real item keys with an explicit, valid first()/last()
                // selector while keeping the whole collection available.
                const selector = member?.[1].includes('.last()') ? 'last' : 'first';
                return [{...item, source: source.name, label: 'Весь список', searchExpression: wrap(base + '.')},
                    ...(item.item_fields || []).filter(key => /^[\p{L}_][\p{L}\p{N}_-]*(?:\.[\p{L}_][\p{L}\p{N}_-]*)*$/u.test(key))
                        .map(key => ({source: source.name, label: (selector === 'last' ? 'Последний элемент' : 'Первый элемент') + ' · ' + key,
                            expression: wrap(base + '.' + selector + '().' + key), searchExpression: wrap(base + '.' + key)}))];
            })).filter(item => item.expression && [item.expression, item.searchExpression, item.label, item.path, item.source]
                .some(value => normalized(String(value ?? '')).includes(search)));
            if (!this.collectionRulesPath && member && /^(\$\(|\$json\b|lead\b|contact\b|company\b|customer\b)/u.test(member[1])) {
                const functions = [
                    {name: 'cf', suffix: 'cf()', label: 'Поле по ID: cf(123)', argument: true},
                    {name: 'first', suffix: 'first()', label: 'Первый элемент'},
                    {name: 'last', suffix: 'last()', label: 'Последний элемент'},
                ].filter(item => item.name.startsWith(member[2]));
                const functionCandidates = functions.map(item => ({source: 'Функция', label: item.label,
                    expression: wrap(member[1] + '.' + item.suffix),
                    caret: item.argument ? ('{{ ' + member[1] + '.cf(').length : undefined}));
                candidates = member[2] ? [...functionCandidates, ...candidates] : [...candidates, ...functionCandidates];
            }
        }
        const seen = new Set();
        this.suggestions = candidates
            .filter(item => item.expression && !seen.has(item.expression) && seen.add(item.expression))
            .slice(0, 8);
        this.suggestionIndex = 0;
    },
    chooseSuggestion(item) {
        const field = this.$refs.value;
        const replacement = item.replacement ?? item.expression;
        const cursor = this.tokenStart + (item.caret ?? (item.replacement === undefined ? replacement.length - 3 : replacement.length));
        const value = field.value.slice(0, this.tokenStart) + replacement + field.value.slice(this.tokenEnd);
        this.state = value;
        if (this.collectionRulesPath) {
            const key = item.itemField || '';
            this.$wire.$set(this.collectionRulesPath.replace(/\.rules$/, '.__filter_item_field'), key, false);
            if (key) {
                const rules = this.$wire.$get(this.collectionRulesPath) || {};
                const empty = Object.entries(rules).find(([, rule]) => !String(rule?.field ?? '').trim());
                if (empty) this.$wire.$set(this.collectionRulesPath + '.' + empty[0] + '.field', key, false);
            }
        }
        if (!this.filterItemsPath) this.mode = 'expression';
        this.suggestions = [];
        this.$nextTick(() => {
            field.focus();
            field.setSelectionRange(cursor, cursor);
            field.dispatchEvent(new Event('change', {bubbles: true}));
            if (item.caret !== undefined) this.suggest({target: field});
        });
    },
    suggestionKey(event) {
        if (!this.suggestions.length) return;
        if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); this.suggestions = []; }
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            this.suggestionIndex = (this.suggestionIndex + (event.key === 'ArrowDown' ? 1 : -1) + this.suggestions.length) % this.suggestions.length;
        }
        if (event.key === 'Enter' || event.key === 'Tab') { event.preventDefault(); event.stopPropagation(); this.chooseSuggestion(this.suggestions[this.suggestionIndex]); }
    },
});

window.workflowVariableBrowser = (types) => ({
    type: Object.keys(types)[0] || '', query: '', copied: '', copyError: false, copySequence: 0, selected: null,
    get items() {
        const rows = this.selected
            ? this.selected.options.map(option => ({id: String(option.id), value: '', label: option.name, options: []}))
            : (this.type === 'Переменные' && this.eventVariables?.length
                ? [...this.eventVariables, ...types[this.type]] : (types[this.type] || []));
        const query = this.query.trim().toLocaleLowerCase('ru');
        return rows.filter(item => {
            const text = [item.label, item.id, item.value, item.group].join(' ').toLocaleLowerCase('ru');
            return query.split(/\s+/).every(token => text.includes(token));
        });
    },
    selectType(type) { this.type = type; this.showOptions(null); },
    showOptions(item) {
        this.selected = item;
        this.query = '';
        this.copied = '';
        this.copyError = false;
        this.copySequence++;
        if (this.$refs?.items) this.$refs.items.scrollTop = 0;
    },
    async copy(value, key = value) {
        if (!value) return;
        const sequence = ++this.copySequence;
        this.copied = '';
        this.copyError = false;
        try {
            await navigator.clipboard.writeText(value);
            if (sequence !== this.copySequence) return;
            this.copied = key;
            window.setTimeout(() => { if (sequence === this.copySequence) this.copied = ''; }, 1400);
        } catch {
            if (sequence === this.copySequence) this.copyError = true;
        }
    },
});
