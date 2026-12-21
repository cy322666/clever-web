define(['jquery'], function ($) {
    var DEFAULT_API_BASE = 'https://app.clevercrm.pro/api/amocrm';
    var DEFAULT_APP_BASE = 'https://app.clevercrm.pro';
    var BLOCK_ID = 'clever-distribution-widget';
    var CAPTION_LOGO_FILE = 'images/clever_mini_logo.png?v=1.1.2';
    var MENU_ITEM = 'clever_distribution';
    var PAGE_ID = 'clever-distribution-availability';

    var Widget = function () {
        var self = this;
        var destroyed = false;
        var generation = 0;
        var dpRetries = 0;
        var dpTimer = null;
        var dpObserver = null;
        var menuObserver = null;
        var dpQueueSelector = 'input[name="queue_uuid"], input[name$="[queue_uuid]"]';
        var dpTokenSelector = 'input[name="queue_token"], input[name$="[queue_token]"]';
        var statusValue = null;
        var statusBusy = false;
        var statusError = '';

        function configuredApiBase() {
            var value = '';

            try {
                value = String((self.params && self.params.api_base_url) || '');
            } catch (e) {
                value = '';
            }

            return value ? value.replace(/\/$/, '') : DEFAULT_API_BASE;
        }

        function configuredAppBase() {
            return configuredApiBase().replace(/\/api\/amocrm$/, '') || DEFAULT_APP_BASE;
        }

        function userEmail() {
            var user = {};

            try {
                user = AMOCRM.constant('user') || {};
            } catch (e) {
                user = {};
            }

            return String(user.email || user.login || '');
        }

        function currentArea() {
            try {
                return String((self.system && self.system().area) || '');
            } catch (e) {
                return '';
            }
        }

        function isLeadCardArea() {
            var area = currentArea();

            return area.indexOf('lcard') === 0 || /\/leads\/detail\/\d+/.test(String(window.location.pathname));
        }

        function captionLogoUrl() {
            var path = '';

            try {
                path = String((self.params && self.params.path) || '');
            } catch (e) {
                path = '';
            }

            return path ? path.replace(/\/$/, '') + '/' + CAPTION_LOGO_FILE : CAPTION_LOGO_FILE;
        }

        function cleverSettingsUrl() {
            var email = encodeURIComponent(userEmail());

            if (email) {
                return configuredApiBase() + '/widget?email=' + email + '&widget=distribution';
            }

            return configuredAppBase() + '/';
        }

        function injectStyles() {
            if ($('#' + BLOCK_ID + '-styles').length) {
                return;
            }

            $('head').append(
                '<style id="' + BLOCK_ID + '-styles">' +
                '.clever-distribution-card{display:block;width:100%;margin:0!important;padding:0!important;background:#fff;color:#202226;font-family:inherit;border:0;box-shadow:none}' +
                '.clever-distribution-card__header{display:flex;align-items:center;gap:12px;padding:14px 20px 12px;border-bottom:1px solid #ededed;background:#f5f5f5}' +
                '.clever-distribution-card__logo{display:block;width:34px;height:34px;flex:0 0 34px;object-fit:contain;border-radius:999px}' +
                '.clever-distribution-card__title{font-size:16px;font-weight:600;line-height:1.2;color:#f17822}' +
                '.clever-distribution-card__body{padding:14px 20px 16px;background:#fff}' +
                '.clever-distribution-card__text{margin:0 0 12px;color:#64707d;font-size:13px;line-height:1.45}' +
                '.clever-distribution-card__button{display:inline-flex;align-items:center;justify-content:center;min-height:36px;padding:8px 14px;border:1px solid #dfdfdf;border-radius:6px;background:#f8f8f8;color:#202226;font-size:14px;font-weight:400;line-height:1.25;text-decoration:none;cursor:pointer;box-shadow:0 2px 7px rgba(17,24,39,.08),inset 0 1px 0 rgba(255,255,255,.9)}' +
                '.clever-distribution-card__button:hover{background:#fff6ef;border-color:#f17822;color:#202226;text-decoration:none}' +
                '.clever-distribution-settings{margin:16px 0 0;background:transparent;color:inherit}' +
                '.clever-distribution-settings__title{margin:0 0 8px;color:inherit;font-size:18px;font-weight:700;line-height:1.35}' +
                '.clever-distribution-settings__text{margin:0 0 12px;color:inherit;font-size:16px;line-height:1.5}' +
                '.clever-distribution-settings__button{display:inline-block;padding:8px 14px;border-radius:8px;background:#c43b28;color:#fff;font-size:14px;font-weight:700;line-height:1.4;text-decoration:none;cursor:pointer}' +
                '.clever-distribution-settings__button:hover,.clever-distribution-settings__button:focus-visible{background:#a53020;color:#fff;text-decoration:underline}' +
                '#' + PAGE_ID + '{padding:24px;max-width:600px;color:var(--palette-text-primary,inherit)}' +
                '#' + PAGE_ID + ' h1{margin:0 0 20px;font-size:24px;font-weight:600;line-height:1.25}' +
                '#' + PAGE_ID + ' p{margin:8px 0;font-size:14px;line-height:1.5}' +
                '#' + PAGE_ID + ' [hidden]{display:none!important}' +
                '#' + PAGE_ID + ' [role=switch]{display:inline-flex;align-items:center;gap:10px;min-height:40px;padding:0;border:0;background:transparent;color:inherit;font:inherit;font-weight:600;cursor:pointer}' +
                '#' + PAGE_ID + ' [role=switch]:disabled{opacity:.7;cursor:wait}' +
                '#' + PAGE_ID + ' button:focus-visible{outline:2px solid currentColor;outline-offset:3px}' +
                '#' + PAGE_ID + ' .availability-track{box-sizing:border-box;width:38px;height:22px;padding:3px;border:1px solid transparent;border-radius:12px;background:#737e8b}' +
                '#' + PAGE_ID + ' .availability-track::before{content:"";display:block;width:14px;height:14px;border-radius:50%;background:white}' +
                '#' + PAGE_ID + ' [aria-checked=true] .availability-track{background:#25754e}' +
                '#' + PAGE_ID + ' [aria-checked=true] .availability-track::before{transform:translateX(16px)}' +
                '#' + PAGE_ID + ' .availability-retry{padding:4px 10px;border:1px solid currentColor;border-radius:4px;background:transparent;color:inherit;font:inherit;cursor:pointer}' +
                '.clever-distribution-dp{margin-top:8px}' +
                '.clever-distribution-native-hidden{display:none!important}' +
                '.clever-distribution-dp__select{width:100%;height:40px;border:1px solid #d7dadd;background:#fff;color:#313942;padding:0 10px;font-size:14px;outline:none}' +
                '.clever-distribution-dp__select:focus{border-color:#f17822}' +
                '.clever-distribution-dp__hint{margin-top:7px;color:#7a7068;font-size:12px;line-height:1.35}' +
                '.clever-distribution-dp__hint--error{color:#d1453b}' +
                '</style>'
            );
        }

        function renderCard(header) {
            injectStyles();

            return [
                '<div id="' + BLOCK_ID + '" class="clever-distribution-card">',
                header,
                '<div class="clever-distribution-card__body">',
                '<p class="clever-distribution-card__text">Шаблоны распределения настраиваются в Clever и доступны в бизнес-процессах amoCRM.</p>',
                '<a class="clever-distribution-card__button js-clever-distribution-open" href="' + cleverSettingsUrl() + '" target="_blank" rel="noopener">Открыть настройки</a>',
                '</div>',
                '</div>'
            ].join('');
        }

        function mountLeadCard() {
            if (!isLeadCardArea() || $('#' + BLOCK_ID).length) {
                return;
            }

            var header = '<div class="clever-distribution-card__header"><img class="clever-distribution-card__logo" src="' +
                captionLogoUrl() + '" alt=""><span class="clever-distribution-card__title">Распределение Clever</span></div>';
            if (typeof self.render_template === 'function') {
                self.render_template({caption: {class_name: 'clever_distribution_caption', html: header}, body: '', render: renderCard('')});
                return;
            }
            var $container = $('.card-widgets__widget-clever_distribution, .widgets-card__widgets, .card-widgets').first();

            if ($container.length) {
                $container.append(renderCard(header));
            }
        }

        function mountSettings($body) {
            injectStyles();

            if ($('#clever-distribution-settings').length) {
                return;
            }

            var $anchor = $body && $body.length ? $body : $('.widget-settings__desc-space, .widget_settings_block, .widgets-settings__body, .modal-body').first();
            if ($anchor.find('.clever-distribution-description__platform').length) {
                return;
            }
            var html = [
                '<div id="clever-distribution-settings" class="clever-distribution-settings">',
                '<div class="clever-distribution-settings__title">Настройка распределения</div>',
                '<p class="clever-distribution-settings__text">Создайте очередь менеджеров в Clever и выберите её в действии «Распределение Clever» на нужном этапе воронки.</p>',
                '<a class="clever-distribution-settings__button js-clever-distribution-open" href="' + cleverSettingsUrl() + '" target="_blank" rel="noopener">Перейти на платформу</a>',
                '</div>'
            ].join('');

            if ($anchor.length) {
                $anchor.append(html);
                bindActions();
            }
        }

        function openCleverSettings() {
            window.open(cleverSettingsUrl(), '_blank', 'noopener');
        }

        function authorizedRequest(method, path, data, success, fail) {
            var requestGeneration = generation;
            if (typeof self.$authorizedAjax !== 'function') {
                fail('Обновите страницу amoCRM, чтобы подтвердить вход.');
                return;
            }
            var options = {url: DEFAULT_API_BASE + '/distribution/' + path, method: method,
                dataType: 'json', timeout: 10000, cache: false};
            if (data) {
                options.contentType = 'application/json';
                options.data = JSON.stringify(data);
            }
            try {
                self.$authorizedAjax(options).done(function (response) {
                    if (destroyed || generation !== requestGeneration) return;
                    if (typeof response === 'string') {
                        try { response = JSON.parse(response); } catch (e) { response = null; }
                    }
                    if (!response) { fail('Платформа вернула пустой ответ.'); return; }
                    success(response);
                }).fail(function (error) {
                    if (!destroyed && generation === requestGeneration) {
                        fail((error && error.responseJSON || {}).message || 'Нет ответа от Clever. Повторите попытку.');
                    }
                });
            } catch (e) {
                fail('Не удалось связаться с Clever.');
            }
        }

        function renderAvailabilityPage(host) {
            injectStyles();
            if (!host.querySelector('#' + PAGE_ID)) {
                var copy = self.i18n('availability');
                var $page = $('<section id="' + PAGE_ID + '" aria-labelledby="' + PAGE_ID + '-title">' +
                    '<h1 id="' + PAGE_ID + '-title"></h1>' +
                    '<button type="button" role="switch" aria-checked="false" disabled hidden>' +
                    '<span class="availability-track" aria-hidden="true"></span><span class="availability-label"></span></button>' +
                    '<p class="availability-scope"></p><p role="status"></p>' +
                    '<button type="button" class="availability-retry" hidden></button></section>');
                $page.find('h1').text(copy.menu_title);
                $page.find('.availability-label').text(copy.toggle);
                $page.find('.availability-scope').text(copy.scope);
                $page.find('[role=switch]').on('click', function () {
                    if (!statusBusy && statusValue !== null) loadAvailability(!statusValue);
                });
                $page.find('.availability-retry').text(copy.retry).on('click', function () { loadAvailability(); });
                $(host).append($page);
            }
            loadAvailability();
        }

        function openMenuPage(params) {
            if (menuObserver) menuObserver.disconnect();
            if (!params || params.item_code !== MENU_ITEM ||
                (params.location !== 'widget_page' && params.location !== 'widget-page')) return true;

            destroyed = false;
            var hostId = 'work-area-' + self.get_settings().widget_code;
            function mount() {
                var host = document.getElementById(hostId);
                if (!host) return false;
                if (menuObserver) menuObserver.disconnect();
                renderAvailabilityPage(host);
                return true;
            }
            if (!mount() && document.body && window.MutationObserver) {
                menuObserver = new window.MutationObserver(mount);
                menuObserver.observe(document.body, {childList: true, subtree: true});
            }
            return true;
        }

        function paintStatus() {
            var $page = $('#' + PAGE_ID);
            var copy = self.i18n('availability');
            var known = statusValue !== null;
            var message = statusValue ? copy.active : copy.inactive;
            if (statusBusy) message = known ? copy.saving : copy.loading;
            $page.find('[role=switch]').prop('hidden', !known).prop('disabled', statusBusy || !known)
                .attr('aria-checked', statusValue === true ? 'true' : 'false');
            $page.find('[role=status]').text(statusError || message);
            $page.find('.availability-retry').prop('hidden', !statusError);
        }

        function loadAvailability(value) {
            if (statusBusy) { paintStatus(); return; }
            var saving = typeof value === 'boolean';
            statusBusy = true;
            statusError = '';
            paintStatus();
            function failed(message) {
                statusBusy = false;
                statusValue = null;
                statusError = message;
                paintStatus();
            }
            authorizedRequest(saving ? 'PUT' : 'GET', 'availability', saving ? {available: value} : null, function (response) {
                if (typeof response.available !== 'boolean') { failed(self.i18n('availability').invalid); return; }
                statusValue = response.available;
                statusBusy = false;
                paintStatus();
            }, failed);
        }

        function bindActions() {
            $(document).off('.cleverDistribution')
                .on('click.cleverDistribution', '.js-clever-distribution-open', function (event) {
                    event.preventDefault();
                    window.setTimeout(openCleverSettings, 0);
                });
        }

        function findDpAction() {
            var actionSelector = '[data-action="send_widget_hook"]';
            var settings = typeof self.get_settings === 'function' ? self.get_settings() || {} : {};
            var widgetCode = String(settings.widget_code || '');
            var $action = /^[a-z0-9_-]+$/i.test(widgetCode)
                ? $('.digital-pipeline__short-task_widget-style_' + widgetCode).parent().parent().find(actionSelector)
                : $();
            $action = $action.filter(':visible').filter(function () {
                var $candidate = $(this);
                return $candidate.find(dpQueueSelector).length === 1 &&
                    $candidate.find(dpTokenSelector).length === 1;
            });

            if ($action.length === 1) return $action;

            // In the floating editor the settings may be mounted outside the widget tile.
            var $visibleToken = $(dpTokenSelector).filter(':visible');
            if ($visibleToken.length !== 1) return $();

            var boundarySelector = 'form, [role="dialog"], ' + actionSelector;
            var boundary = $visibleToken.closest(boundarySelector)[0];
            return $visibleToken.parents().not('body, html').filter(function () {
                var $parent = $(this);
                var $queue = $parent.find(dpQueueSelector);
                return $queue.length === 1 && $queue.is(':visible') &&
                    $queue.closest(boundarySelector)[0] === boundary &&
                    $parent.find(dpTokenSelector).length === 1;
            }).first();
        }

        function observeDpSettings() {
            if (dpObserver || !document.body || typeof window.MutationObserver !== 'function') return;

            dpObserver = new window.MutationObserver(function (records) {
                var containsSettingsInput = records.some(function (record) {
                    if (record.type === 'attributes') return record.target.querySelector(dpTokenSelector);
                    return Array.prototype.some.call(record.addedNodes, function (node) {
                        return node.nodeType === 1 && (
                            node.matches(dpQueueSelector + ', ' + dpTokenSelector) ||
                            node.querySelector(dpQueueSelector + ', ' + dpTokenSelector)
                        );
                    });
                });
                if (containsSettingsInput) renderDpSettings();
            });
            dpObserver.observe(document.body, {
                childList: true,
                subtree: true,
                attributeFilter: ['class', 'style', 'hidden', 'aria-hidden']
            });
        }

        function dpFieldRow($input, $action) {
            var $row = $input.closest('.widget_settings_block__item_field, .linked-form__field, .js-widget-settings__field');
            if ($row.length && !$row.is($action) && $row.find('input').length === 1) return $row;

            $row = $input.parent();
            return $row.find('label').length && $row.find('input').length === 1 ? $row : $();
        }

        function renderDpSettings(retry) {
            if (destroyed) return;
            var $action = findDpAction();
            var $input = $action.find(dpQueueSelector);
            var $token = $action.find(dpTokenSelector);
            if ($input.length !== 1 || $token.length !== 1) {
                if (retry && dpRetries++ < 20) dpTimer = window.setTimeout(function () { renderDpSettings(true); }, 150);
                return;
            }
            if ($action.find('.clever-distribution-dp').length) return;
            injectStyles();

            var $field = dpFieldRow($input, $action);
            var $tokenField = dpFieldRow($token, $action);
            var $container = $('<div class="clever-distribution-dp">' +
                '<select class="clever-distribution-dp__select" aria-label="Очередь распределения" disabled>' +
                '<option value="">Загрузка очередей…</option></select><div class="clever-distribution-dp__hint" role="status"></div></div>');
            if ($field.length) $field.after($container); else $input.after($container);
            $input.add($token).add($field).add($tokenField).addClass('clever-distribution-native-hidden');
            var $select = $container.find('select');
            var $hint = $container.find('[role="status"]');
            var queues = [];
            function saveChoice(queue) {
                $token.val(queue ? queue.queue_token : '');
                $input.val(queue ? queue.id : '');
                $token.add($input).trigger('input').trigger('change');
            }
            $select.on('change', function () {
                saveChoice(queues.find(function (queue) { return queue.id === $select.val(); }));
            });
            function load() {
                $hint.empty();
                authorizedRequest('GET', 'queues', null, function (response) {
                    queues = (response.queues || []).filter(function (queue) {
                        return typeof queue.id === 'string' && typeof queue.queue_token === 'string';
                    });
                    $select.empty().append($('<option>').val('').text(queues.length ? 'Выберите очередь' : 'Нет активных очередей'));
                    queues.forEach(function (queue) { $select.append($('<option>').val(queue.id).text(queue.name)); });
                    var previous = String($input.val() || '');
                    var selected = queues.find(function (queue) { return queue.id === previous; });
                    $select.val(selected ? selected.id : '').prop('disabled', !queues.length);
                    if (selected && $token.val() !== selected.queue_token) saveChoice(selected);
                    if (!selected && previous) {
                        saveChoice(null);
                        $hint.text('Прежняя очередь недоступна. Выберите другую.');
                    } else if (!queues.length) {
                        $hint.text('Создайте и включите очередь в Clever.');
                    }
                }, function (message) {
                    $hint.text(message + ' ').append($('<button type="button">Повторить</button>').one('click', load));
                });
            }
            load();
        }

        this.callbacks = {
            initMenuPage: openMenuPage,
            render: function () {
                destroyed = false;
                mountLeadCard();

                return true;
            },
            init: function () {
                return true;
            },
            bind_actions: function () {
                bindActions();

                return true;
            },
            settings: function ($body) {
                destroyed = false;
                var settingsGeneration = generation;
                window.setTimeout(function () { if (!destroyed && settingsGeneration === generation) mountSettings($body); }, 100);

                return true;
            },
            dpSettings: function () {
                window.clearTimeout(dpTimer);
                dpRetries = 0;
                destroyed = false;
                observeDpSettings();
                renderDpSettings(true);

                return true;
            },
            onSave: function () {
                return true;
            },
            destroy: function () {
                destroyed = true;
                generation++;
                statusBusy = false;
                statusValue = null;
                statusError = '';
                window.clearTimeout(dpTimer);
                if (dpObserver) dpObserver.disconnect();
                dpObserver = null;
                if (menuObserver) menuObserver.disconnect();
                menuObserver = null;
                $('.clever-distribution-native-hidden').removeClass('clever-distribution-native-hidden');
                $('#' + BLOCK_ID + ', #' + PAGE_ID + ', #clever-distribution-settings, .clever-distribution-dp').remove();
                $(document).off('.cleverDistribution');
            }
        };

        return this;
    };

    return Widget;
});
