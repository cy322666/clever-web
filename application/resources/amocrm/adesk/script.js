define([], function () {
    'use strict';

    const base = 'https://app.clevercrm.pro';
    const labels = {
        waiting: 'Ожидается', paid: 'Оплачен', partial: 'Частично оплачен',
        overdue: 'Просрочен', cancelled: 'Отменён'
    };
    const escape = value => String(value ?? '').replace(/[&<>"']/g, c =>
        ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
    const money = n => (n / 100).toLocaleString('ru-RU', {maximumFractionDigits: 2}) + ' руб.';
    const date = iso => iso ? iso.split('-').reverse().join('.') : 'Нет';
    const button = (name, text, cls = '', id = '') => '<button type="button" data-action="' + name +
        '" class="' + cls + '" data-id="' + escape(id) + '">' + text + '</button>';
    const link = '<a href="' + base + '/panel" target="_blank" rel="noopener noreferrer">Кабинет Clever ↗</a>';
    const options = values => Object.entries(values).map(([key, value]) =>
        '<option value="' + escape(key) + '">' + escape(value) + ' · №' + escape(key) + '</option>').join('');

    function amountInCents(value) {
        const parts = String(value).trim().replace(/\s/g, '').match(/^(\d{1,12})(?:[,.](\d{1,2}))?$/);
        return parts ? Number(parts[1]) * 100 + Number((parts[2] || '').padEnd(2, '0')) : 0;
    }

    function split(amount, count, start, interval) {
        if (!Number.isSafeInteger(count) || count < 1 || count > amount || !start ||
            !Number.isSafeInteger(interval) || interval < 0) throw new Error('Проверьте сумму, количество и интервал.');
        const day = new Date(start + 'T12:00:00Z');
        return Array.from({length: count}, (_, i) => {
            const due = day.toISOString().slice(0, 10);
            day.setUTCDate(day.getUTCDate() + interval);
            return {date: due, amount: Math.floor(amount / count) + (i < amount % count ? 1 : 0)};
        });
    }

    function leadId() {
        const match = location.pathname.match(/\/leads\/detail\/(\d+)/);
        return Number(match?.[1] || window.APP?.data?.current_card?.id || 0);
    }

    function summary(state) {
        const t = state.totals;
        return '<div class="ca-progress-title"><strong>' + money(t.paid) + '</strong> <span>из ' + money(t.budget) +
            '</span><b>' + t.percent.toLocaleString('ru-RU') + '%</b></div>' +
            '<div class="ca-track"><div style="width:' + Math.min(100, t.percent) + '%"></div></div>' +
            '<div class="ca-balances"><div>Остаток<strong>' + money(t.balance) + '</strong></div>' +
            '<div class="' + (t.overdue ? 'ca-red' : '') + '">Просрочено<strong>' + money(t.overdue) + '</strong></div></div>';
    }

    function table(plans) {
        if (!plans.length) return '<p class="ca-empty">Добавьте первый платёж или разделите бюджет на несколько дат.</p>';
        return '<div class="ca-scroll"><table><thead><tr><th>Плановая дата</th><th>План, руб.</th><th>Оплачено, руб.</th>' +
            '<th>Дата оплаты</th><th>Статус</th><th></th></tr></thead><tbody>' + plans.map(p => {
                const controls = [];
                if ((!p.pending || p.unsent) && p.status !== 'cancelled' && p.paid < p.amount) {
                    if (!p.paid) {
                        controls.push(button('edit', 'Изменить', 'ca-link', p.uuid), button('cancel', 'Отменить', 'ca-link ca-red', p.uuid));
                    }
                    if (!p.unsent) controls.push(button('match', 'Сопоставить', 'ca-link', p.uuid));
                }
                const receipts = p.receipts.map(r => '<span>№' + r.external_id + ' · ' + date(r.date) + ' · ' + money(r.amount) + '</span>').join('');
                return '<tr><td>' + date(p.date) + '</td><td>' + money(p.amount).replace(' руб.', '') +
                    '</td><td>' + money(p.paid).replace(' руб.', '') + '</td><td>' + (p.paid_date ? date(p.paid_date) : '') +
                    '</td><td><span class="ca-status ca-' + p.status + '">' + labels[p.status] + '</span>' +
                    (p.unsent ? '<small class="ca-red">Не отправлен</small>' : p.pending ? '<small>Синхронизация</small>' : '') +
                    '</td><td><div class="ca-tools">' + controls.join('') + '</div></td></tr>' +
                    (receipts ? '<tr class="ca-details"><td colspan="6">' + receipts + '</td></tr>' : '');
            }).join('') + '</tbody></table></div>';
    }

    function row(plan, editing, min) {
        return '<div class="ca-entry"><input type="date" aria-label="Плановая дата" required value="' + plan.date + '"' +
            (editing ? '' : ' min="' + min + '"') + '><input aria-label="Сумма, руб." required inputmode="decimal" value="' +
            (plan.amount / 100).toFixed(2) + '">' + (editing ? '' : button('remove', '×', 'ca-remove')) + '</div>';
    }

    function Widget() {
        const self = this;
        let lead, panel, dialog, state, timer, busy, destroyed, generation = 0;
        const find = selector => dialog.querySelector(selector);
        const tomorrow = () => {
            const day = new Date(state.today + 'T12:00:00Z');
            day.setUTCDate(day.getUTCDate() + 1);
            return day.toISOString().slice(0, 10);
        };
        const allocated = () => state.plans.reduce((n, p) => n + (p.status === 'cancelled' ? 0 : p.amount), 0);
        const available = () => Math.max(0, state.totals.budget - allocated());

        function styles() {
            if (document.getElementById('clever-adesk-style')) return;
            const css = document.createElement('link');
            css.id = 'clever-adesk-style';
            css.rel = 'stylesheet';
            css.href = (self.params?.path || self.get_settings?.().path || '').replace(/\/$/, '') + '/style.css?v=1.0.0';
            document.head.appendChild(css);
        }

        function send(action, payload = {}) {
            if (leadId() !== lead || !lead || destroyed) throw new Error('Откройте сохранённую сделку ещё раз.');
            return new Promise((resolve, reject) => {
                self.$authorizedAjax({
                    url: base + '/api/amocrm/adesk/card', type: 'POST', dataType: 'json', contentType: 'application/json',
                    timeout: 45000, data: JSON.stringify({action, lead_id: lead, revision: state?.revision || 0, ...payload}),
                    success: resolve, error: xhr => reject(new Error(xhr.responseJSON?.message || 'Проверьте подключение Adesk в Clever.'))
                });
            });
        }

        function schedule() {
            clearTimeout(timer);
            if (!destroyed && !find('form')) {
                timer = setTimeout(() => {
                    if (!document.hidden && !busy && leadId() === lead) perform('show');
                    else if (!destroyed && leadId() === lead) schedule();
                }, state?.syncing ? 3500 : 45000);
            }
        }

        function display() {
            const identity = state.contractor ? '<div class="ca-party">' + escape(state.contractor) +
                (state.project ? '<span>Проект · ' + escape(state.project) + '</span>' : '') + '</div>' : '';
            panel.innerHTML = summary(state) + identity + button('open', 'График платежей', 'ca-primary') +
                (state.syncing ? '<small>Обновляем данные…</small>' : '') +
                (state.errors.length ? '<small class="ca-red">Проверьте журнал синхронизации</small>' : '');
            dialog.innerHTML = '<header><div><small>Adesk · Сделка №' + lead + '</small><h2>График платежей</h2></div>' +
                button('close', 'Закрыть') + '</header><section>' + summary(state) + identity + '</section>' +
                '<div class="ca-actions"><strong>Платежи · ' + state.plans.length + '</strong>' + button('refresh', 'Сверить с Adesk') +
                (available() ? button('new', '+ Добавить платёж', 'ca-primary') : '') + '</div>' + table(state.plans) +
                '<div class="ca-alert" role="alert"></div><div class="ca-editor"></div>' +
                state.errors.map(e => '<p class="ca-red">' + escape(e.detail) + ' ' + button('retry','Повторить','',e.id) + '</p>').join('') +
                '<footer>' + (state.syncing ? 'Обновляем данные…' : 'К распределению ' + money(available())) + link + '</footer>';
            schedule();
        }

        function editor(title, html, action, id, submit) {
            clearTimeout(timer);
            find('.ca-editor').innerHTML = '<form data-kind="' + action + '" data-id="' + escape(id || '') + '"><h3>' + title + '</h3>' +
                html + '<div class="ca-alert" role="alert"></div><div class="ca-actions">' + button('back', 'Назад') +
                '<button type="submit" class="ca-primary">' + submit + '</button></div></form>';
            find('form').scrollIntoView({block:'start'});
            find('form input, form select, form button')?.focus({preventScroll:true});
        }

        function addForm(info) {
            let owner = '';
            if (info) {
                const ids = Object.keys(info.contractors);
                owner = '<div class="ca-grid">' + (ids.length ?
                    '<label>Контрагент · ИНН ' + escape(info.inn) + '<select name="contractor" required>' +
                    (ids.length > 1 ? '<option value="">Выберите контрагента</option>' : '') + options(info.contractors) + '</select></label>' :
                    '<label>Новый контрагент · ИНН ' + escape(info.inn) + '<input name="name" required maxlength="255" value="' + escape(info.name) + '"></label>') +
                    '<label>Проект<select name="project"><option value="">Без проекта</option>' + options(info.projects) + '</select></label></div>';
            }
            editor('Новые платежи', owner + '<div class="ca-grid ca-split"><label>Количество<input type="number" value="1" min="1" name="count"></label>' +
                '<label>Первая дата<input type="date" name="start" min="' + tomorrow() + '" value="' + tomorrow() + '"></label>' +
                '<label>Интервал, дней<input type="number" name="days" min="0" value="30"></label>' + button('split', 'Разделить поровну') + '</div>' +
                '<small>Плановая дата и сумма в рублях</small><div class="ca-entries">' + row({date: tomorrow(), amount: available()}, false, tomorrow()) +
                '</div><div class="ca-actions">' + button('append', '+ Ещё платёж', 'ca-link') + '<strong class="ca-sum"></strong></div>',
                'create', '', info && !Object.keys(info.contractors).length ? 'Создать контрагента и график' : 'Сохранить график');
            countTotal();
        }

        function entries() {
            return Array.from(dialog.querySelectorAll('.ca-entry'), item => ({
                date: item.children[0].value, amount: amountInCents(item.children[1].value)
            }));
        }

        function countTotal() {
            const sum = find('.ca-sum');
            if (!sum) return;
            const total = entries().reduce((n, p) => n + p.amount, 0);
            sum.textContent = money(total) + ' из ' + money(available());
            sum.classList.toggle('ca-red', total > available());
        }

        function error(message) {
            const alert = find('form .ca-alert') || find('.ca-alert');
            if (dialog.open && alert) {
                alert.textContent = message;
                alert.scrollIntoView({block:'nearest'});
            } else {
                panel.innerHTML = '<p class="ca-red">' + escape(message) + '</p>' + button('show','Обновить') + ' ' + link;
            }
        }

        async function perform(action, data = {}) {
            if (busy || destroyed) return;
            const serial = generation;
            busy = true;
            dialog.setAttribute('aria-busy', 'true');
            try {
                const result = await send(action, data);
                if (serial !== generation || destroyed || lead !== leadId()) return;
                if (action === 'options') {
                    if (dialog.open) addForm(result);
                } else {
                    state = result;
                    display();
                }
            } catch (e) {
                if (serial === generation && !destroyed) error(e.message);
            } finally {
                if (serial === generation && !destroyed) {
                    busy = false;
                    dialog.removeAttribute('aria-busy');
                }
            }
        }

        function click(event) {
            const target = event.target.closest('button[data-action]');
            if (!target || busy) return;
            const {action, id} = target.dataset;
            const p = state?.plans.find(item => item.uuid === id);
            try {
                if (find('.ca-alert')) find('.ca-alert').textContent = '';
                switch (action) {
                    case 'open': dialog.showModal(); return;
                    case 'close': dialog.close(); return;
                    case 'back': display(); perform('show'); return;
                    case 'show': case 'refresh': perform(action); return;
                    case 'retry': perform('retry', {sync_id:Number(id)}); return;
                    case 'new': state.contractor ? addForm() : perform('options'); return;
                    case 'edit': editor('Изменить платёж', row(p, true), 'edit', id, 'Сохранить'); return;
                    case 'cancel':
                        editor('Отменить платёж?', p.unsent ? '<p>План ещё не отправлен в Adesk.</p>' : '<p>Плановое поступление на ' + money(p.amount) + ' от ' + date(p.date) +
                            ' будет удалено из Adesk.</p>', 'cancel', id, 'Отменить платёж');
                        return;
                    case 'match':
                        editor('Сопоставить с платежом от ' + date(p.date),
                            '<p>Осталось оплатить ' + money(p.amount - p.paid) + '. Выберите поступление или укажите ID операции из Adesk.</p>' +
                            '<label>Фактическое поступление<select name="receipt"><option value="">Указать ID вручную</option>' +
                            state.unmatched.map(r => '<option value="' + r.external_id + '">№' + r.external_id + ' · ' + date(r.date) +
                                ' · ' + money(r.amount) + '</option>').join('') + '</select></label>' +
                            '<label>Номер операции в Adesk<input type="number" min="1" name="operation" required></label>' +
                            (p.open_plan ? '<label class="ca-adjust"><input type="checkbox" name="adjust"> Сократить открытый план в Adesk до остатка. При полной оплате удалить плановую операцию.</label>' : ''),
                            'match', id, 'Сопоставить');
                        return;
                    case 'split': {
                        const f = find('form').elements;
                        const count = Number(f.count.value);
                        if (count > 1000) throw new Error('Для большого графика добавляйте до 1000 строк за раз.');
                        const plans = split(available(), count, f.start.value, Number(f.days.value));
                        find('.ca-entries').innerHTML = plans.map(item => row(item, false, tomorrow())).join('');
                        break;
                    }
                    case 'append':
                        find('.ca-entries').insertAdjacentHTML('beforeend', row({date: tomorrow(), amount: 0}, false, tomorrow()));
                        break;
                    case 'remove':
                        if (entries().length > 1) target.closest('.ca-entry').remove();
                        break;
                }
                countTotal();
            } catch (e) {
                error(e.message);
            }
        }

        function submit(event) {
            event.preventDefault();
            const {kind, id} = event.target.dataset;
            const f = event.target.elements;
            const plans = entries();
            if (plans.some(p => !p.amount)) return error('Укажите положительную сумму с точностью до копеек.');
            if (kind === 'create') {
                if (plans.reduce((total, p) => total + p.amount, 0) > available()) return error('Сумма выше остатка бюджета.');
                perform(kind, {
                    plans, contractor_id: Number(f.contractor?.value) || null, project_id: Number(f.project?.value) || null,
                    create_contractor: Boolean(f.namedItem('name')), contractor_name: f.namedItem('name')?.value
                });
            } else if (kind === 'edit') perform(kind, {uuid:id, ...plans[0]});
            else if (kind === 'match') perform(kind, {uuid:id, operation_id:Number(f.operation.value), adjust_plan:Boolean(f.adjust?.checked)});
            else if (kind === 'cancel') perform(kind, {uuid:id});
        }

        function destroy() {
            destroyed = true;
            generation++;
            clearTimeout(timer);
            panel?.removeEventListener('click', click);
            dialog?.remove();
            state = null;
        }

        function mount(serial, attempt = 0) {
            if (destroyed || generation !== serial) return;
            panel = document.getElementById('clever-adesk-card');
            if (!panel) {
                if (attempt < 20) timer = setTimeout(() => mount(serial, attempt + 1), 100);
                return;
            }
            if (!lead) {
                panel.textContent = 'Сохраните сделку, чтобы создать график платежей.';
                return;
            }
            dialog = document.createElement('dialog');
            dialog.className = 'clever-adesk';
            dialog.setAttribute('aria-label','График платежей Adesk');
            document.body.appendChild(dialog);
            dialog.addEventListener('click', click);
            dialog.addEventListener('input', countTotal);
            dialog.addEventListener('change', e => {
                if (e.target.name === 'receipt') find('[name=operation]').value = e.target.value;
            });
            dialog.addEventListener('submit', submit);
            dialog.addEventListener('close', () => { if (generation === serial && !destroyed && state) display(); });
            panel.addEventListener('click', click);
            perform('show');
        }

        self.callbacks = {
            render: function () {
                if (!String(self.system().area).startsWith('lcard')) return true;
                destroy();
                lead = leadId();
                destroyed = false;
                busy = false;
                styles();
                self.render_template({
                    caption: {class_name:'clever_adesk_caption', html:'Adesk · Платежи'},
                    body: '', render:'<div class="clever-adesk" id="clever-adesk-card">Загрузка платежей…</div>'
                });
                mount(generation);
                return true;
            },
            init: function () { return true; },
            bind_actions: function () { return true; },
            settings: function () {
                styles();
                const root = document.querySelector('.widget_settings_block__controls__custom, .widget-settings__desc-space');
                if (root && !root.querySelector('.clever-adesk')) {
                    root.insertAdjacentHTML('beforeend', '<div class="clever-adesk">' + link + '</div>');
                }
                return true;
            },
            onSave: function () { return true; },
            destroy: destroy
        };
        return self;
    }

    return Widget;
});
