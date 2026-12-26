define(['jquery'], function ($) {
    var API_BASE = 'https://app.clevercrm.pro/api/amocrm/workflows/manual-buttons';
    var SETUP_URL = 'https://clevercrm.pro/docs/flows';
    var BLOCK_ID = 'clever-workflow-buttons';
    var BULK_MODAL_ID = 'clever-workflow-bulk-modal';
    var VERSION = '1.0.57';
    var CAPTION_LOGO_FILE = 'images/clever_mini_logo.png?v=' + VERSION;

    var Widget = function () {
        var self = this;
        var loadRetries = 0;
        var listRequest = null;
        var runningCard = null;
        var lastListLoad = 0;
        var dpRetries = 0;
        var dpObserver;
        var destroyed = false;
        var dpWorkflowSelector = 'input[name="workflow_id"], input[name$="[workflow_id]"]';
        var dpTokenSelector = 'input[name="dp_token"], input[name$="[dp_token]"]';

        function currentCard() {
            try {
                return APP.data.current_card || {};
            } catch (e) {
                return {};
            }
        }

        function currentLeadId() {
            var match = String(window.location.pathname).match(/\/leads\/detail\/([1-9][0-9]*)(?:\/|$)/);
            var id = match ? match[1] : String(currentCard().id || '');
            return /^[1-9][0-9]*$/.test(id) ? id : '';
        }

        function currentLeadName(leadId) {
            var card = currentCard();
            if (card.id && String(card.id) !== leadId) return '';
            return card.name || $('.linked-form__field__value-name input').val() || '';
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

        function injectStyles() {
            if ($('#' + BLOCK_ID + '-styles').length) {
                return;
            }

            $('head').append(
                '<style id="' + BLOCK_ID + '-styles">' +
                '.clever-workflow-native-widget--hidden,.clever-workflow-caption--hidden,.clever-workflow-widget-body--hidden{display:none!important}' +
                '.clever_workflow_buttons_caption{display:flex!important;align-items:center!important;height:44px!important;min-height:44px!important;max-height:44px!important;margin:0!important;padding:0!important;background:#f5f5f5!important;box-sizing:border-box!important;color:#1f2933!important;font-family:inherit!important;overflow:hidden!important;border-bottom:1px solid #ededed!important}' +
                '.clever-workflow-caption{display:flex!important;align-items:center!important;justify-content:flex-start!important;gap:9px!important;width:100%!important;height:44px!important;min-height:44px!important;margin:0!important;padding:0 14px!important;background:#f5f5f5!important;color:#1f2933!important;font-family:inherit!important;box-sizing:border-box!important;cursor:pointer!important}' +
                '.clever-workflow-caption__icon{position:relative!important;display:none!important;align-items:center!important;justify-content:center!important;width:42px!important;height:42px!important;flex:0 0 42px!important;border-radius:13px!important;background:#f17822!important;color:#fff!important;box-shadow:0 8px 18px rgba(241,120,34,.25)!important}' +
                '.clever-workflow-caption__icon:before{content:""!important;position:absolute!important;inset:9px!important;border:2px solid rgba(255,255,255,.72)!important;border-radius:999px!important}' +
                '.clever-workflow-caption__icon:after{content:"▶"!important;position:relative!important;margin-left:2px!important;font-size:13px!important;line-height:1!important;color:#fff!important}' +
                '.clever-workflow-caption__logo{display:block!important;width:28px!important;height:28px!important;flex:0 0 28px!important;object-fit:contain!important;border-radius:999px!important}' +
                '.clever-workflow-caption__text{display:block!important;color:#f17822!important;font-size:14px!important;font-weight:400!important;line-height:1.2!important;letter-spacing:0!important;white-space:nowrap!important;text-align:left!important}' +
                '.clever-workflow-caption__chevron{display:block!important;margin-left:auto!important;flex:0 0 auto!important;color:#a0a7ae!important;font-size:14px!important}' +
                '.clever-workflow-native-widget .clever-workflow-native-header{display:flex!important;align-items:center!important;justify-content:flex-start!important;width:100%!important;height:44px!important;min-height:44px!important;max-height:44px!important;margin:0!important;padding:0!important;background:#f5f5f5!important;color:#1f2933!important;box-sizing:border-box!important;overflow:hidden!important;border-bottom:1px solid #ededed!important}' +
                '.clever-workflow-native-widget .clever-workflow-native-header>*:not(.clever-workflow-caption){display:none!important}' +
                '.clever-workflow-native-widget .clever-workflow-native-header .clever-workflow-caption{display:flex!important}' +
                '.clever-workflow-native-widget .clever-workflow-native-header>img{display:none!important}' +
                '.clever-workflow-widget-body{padding:0!important;margin:0!important;background:#fff!important}' +
                '.clever-workflow-widget-shell{padding:0!important;margin:0!important;background:#fff!important}' +
                '.clever-workflow-card{display:block;width:100%;margin:0!important;padding:0!important;border:0;background:#fff;color:#1f2933;font-family:inherit;box-shadow:none}' +
                '.clever-workflow-card__head{display:none}' +
                '.clever-workflow-card__mark{display:none}' +
                '.clever-workflow-card__title{display:none}' +
                '.clever-workflow-card__list{display:flex;width:100%;flex-direction:column;gap:7px;border-top:0;background:#fff;padding:8px 14px 10px;box-sizing:border-box}' +
                '.clever-workflow-card__button{position:relative;display:block;width:100%;border:1px solid #dfdfdf;border-radius:5px;background:#f8f8f8;color:#202226;min-height:34px;padding:5px 11px;font-size:14px;font-weight:400;line-height:1.3;cursor:pointer;text-align:left;box-shadow:0 1px 4px rgba(17,24,39,.07),inset 0 1px 0 rgba(255,255,255,.9);transition:background .15s ease,border-color .15s ease,color .15s ease,box-shadow .15s ease}' +
                '.clever-workflow-card__button:before{display:none}' +
                '.clever-workflow-card__button:hover{background:#fff6ef;border-color:#f17822;color:#202226;box-shadow:0 2px 9px rgba(241,120,34,.14),inset 0 1px 0 rgba(255,255,255,.95)}' +
                '.clever-workflow-card__button:disabled{cursor:default;opacity:.65;transform:none;color:#7c8591}' +
                '.clever-workflow-card__empty,.clever-workflow-card__status{font-size:14px;line-height:1.45;color:#7c8591}' +
                '.clever-workflow-card__empty{padding:14px 0}' +
                '.clever-workflow-card__status{margin:0;padding:0 14px 8px;background:#fff}' +
                '.clever-workflow-card__status:empty{display:none}' +
                '.clever-workflow-card__status--ok{color:#25884f}' +
                '.clever-workflow-card__status--error{color:#d1453b}' +
                '.clever-workflow-card__loader{display:inline-flex;align-items:center;gap:8px}' +
                '.clever-workflow-card__loader:before{content:"";width:12px;height:12px;border:2px solid #f5c3a2;border-top-color:#f17822;border-radius:999px;animation:cleverWorkflowSpin .8s linear infinite}' +
                '.clever-workflow-theme-dark .clever_workflow_buttons_caption,.clever-workflow-theme-dark .clever-workflow-caption,.clever-workflow-theme-dark .clever-workflow-native-widget .clever-workflow-native-header{height:44px!important;min-height:44px!important;max-height:44px!important;background:#142f40!important;color:#fff!important;border-bottom-color:rgba(255,255,255,.04)!important}' +
                '.clever-workflow-theme-dark .clever-workflow-caption{gap:9px!important;padding:0 14px!important}' +
                '.clever-workflow-theme-dark .clever-workflow-caption__logo{display:block!important;width:28px!important;height:28px!important;flex-basis:28px!important}' +
                '.clever-workflow-theme-dark .clever-workflow-caption__icon{display:none!important;width:34px!important;height:34px!important;flex-basis:34px!important;border-radius:11px!important;box-shadow:0 5px 12px rgba(241,120,34,.22)!important}' +
                '.clever-workflow-theme-dark .clever-workflow-caption__icon:before{inset:7px!important;border-width:2px!important}' +
                '.clever-workflow-theme-dark .clever-workflow-caption__icon:after{font-size:10px!important;margin-left:1px!important}' +
                '.clever-workflow-theme-dark .clever-workflow-caption__text{color:#f17822!important;font-size:14px!important;font-weight:400!important}' +
                '.clever-workflow-theme-dark .clever-workflow-caption__chevron{color:#8da4b3!important}' +
                '.clever-workflow-theme-dark .clever-workflow-widget-body,.clever-workflow-theme-dark .clever-workflow-widget-shell,.clever-workflow-theme-dark .clever-workflow-card,.clever-workflow-theme-dark .clever-workflow-card__list{background:#17384d!important;color:#f6fbff!important}' +
                '.clever-workflow-theme-dark .clever-workflow-card__list{gap:7px!important;padding:8px 14px 10px!important}' +
                '.clever-workflow-theme-dark .clever-workflow-card__button{min-height:34px!important;padding:5px 11px!important;border-color:#467999!important;border-radius:5px!important;background:#245b7b!important;color:#fff!important;font-size:14px!important;box-shadow:inset 0 1px 0 rgba(255,255,255,.06),0 1px 4px rgba(0,0,0,.08)!important}' +
                '.clever-workflow-theme-dark .clever-workflow-card__button:hover{background:#2b6c91!important;border-color:#f17822!important;color:#fff!important;box-shadow:inset 0 1px 0 rgba(255,255,255,.08),0 0 0 1px rgba(241,120,34,.18)!important}' +
                '.clever-workflow-theme-dark .clever-workflow-card__button:disabled{color:#d9e7ef!important}' +
                '.clever-workflow-theme-dark .clever-workflow-card__empty,.clever-workflow-theme-dark .clever-workflow-card__status{color:#b6cad6!important}' +
                '.clever-workflow-theme-dark .clever-workflow-card__status{background:#17384d!important}' +
                '.clever-workflow-theme-dark .clever-workflow-card__status--ok{color:#6ee7a8!important}' +
                '.clever-workflow-theme-dark .clever-workflow-card__status--error{color:#ffb199!important}' +
                '.clever-workflow-theme-dark .clever-workflow-card__loader:before{border-color:rgba(246,251,255,.22)!important;border-top-color:#f17822!important}' +
                '.clever-workflow-dp{position:relative;min-width:0;margin:8px 20px 12px 0}' +
                '.clever-workflow-dp__select{display:block;box-sizing:border-box;width:100%;min-width:0;height:36px;margin:0;padding:0 32px 0 8px;' +
                'border:1px solid rgba(127,127,127,.25);border-bottom-width:2px;border-radius:4px;background:transparent;color:inherit;' +
                'font:inherit;font-size:14px;-webkit-appearance:none;appearance:none;cursor:pointer}' +
                '.clever-workflow-dp:after{content:"";position:absolute;top:14px;right:13px;width:7px;height:7px;box-sizing:border-box;' +
                'border:solid currentColor;border-width:0 1px 1px 0;transform:rotate(45deg);pointer-events:none}' +
                '.clever-workflow-dp__select:disabled{cursor:default}' +
                '.clever-workflow-dp__select:focus-visible{outline:2px solid #4c8bf5;outline-offset:1px}' +
                '.clever-workflow-dp__hint{margin-top:7px;color:#7a7068;font-size:12px;line-height:1.35}' +
                '.clever-workflow-dp__hint--error{color:#d1453b}' +
                '.clever-workflow-bulk{position:fixed;inset:0;z-index:999999;background:rgba(24,20,17,.38);display:flex;align-items:center;justify-content:center;padding:24px;font-family:inherit}' +
                '.clever-workflow-bulk__box{width:min(460px,100%);background:#fff;color:#181411;border:1px solid #eee0d5;box-shadow:0 18px 48px rgba(24,20,17,.18)}' +
                '.clever-workflow-bulk__head{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:18px 20px;border-bottom:1px solid #eee7e1}' +
                '.clever-workflow-bulk__title{font-size:18px;font-weight:700;letter-spacing:-.01em}' +
                '.clever-workflow-bulk__close{border:0;background:transparent;color:#8a817a;font-size:28px;line-height:1;cursor:pointer;padding:0}' +
                '.clever-workflow-bulk__body{padding:18px 20px 20px}' +
                '.clever-workflow-bulk__meta{font-size:13px;color:#7a7068;margin-bottom:12px}' +
                '.clever-workflow-bulk__list{display:flex;flex-direction:column;border-top:1px solid #eee7e1}' +
                '.clever-workflow-bulk__scenario{position:relative;width:100%;border:0;border-bottom:1px solid #eee7e1;background:#fff;color:#181411;min-height:42px;padding:10px 12px;font-size:15px;font-weight:600;text-align:left;cursor:pointer}' +
                '.clever-workflow-bulk__scenario:before{display:none}' +
                '.clever-workflow-bulk__scenario:hover{background:#fff8f3;color:#c95c16}' +
                '.clever-workflow-bulk__scenario:disabled{opacity:.55;cursor:default}' +
                '.clever-workflow-bulk__message{font-size:14px;line-height:1.45;color:#7a7068}' +
                '.clever-workflow-bulk__message--error{color:#d1453b}' +
                '@keyframes cleverWorkflowSpin{to{transform:rotate(360deg)}}' +
                '</style>'
            );
        }

        function renderShell() {
            injectStyles();

            return [
                '<div id="' + BLOCK_ID + '" class="clever-workflow-card" data-widget-version="' + VERSION + '">',
                '<div class="clever-workflow-card__list">',
                '<div class="clever-workflow-card__empty clever-workflow-card__loader">Загрузка потоков</div>',
                '</div>',
                '<div class="clever-workflow-card__status"></div>',
                '</div>'
            ].join('');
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

        function renderCaption() {
            return [
                '<div class="clever-workflow-caption" title="Потоки · ' + VERSION + '">',
                '<img class="clever-workflow-caption__logo" src="' + captionLogoUrl() + '" alt="">',
                '<span class="clever-workflow-caption__icon" aria-hidden="true"></span>',
                '<span class="clever-workflow-caption__text">Потоки</span>',
                '<span class="icon icon-v2-arrow-down clever-workflow-caption__chevron" aria-hidden="true"></span>',
                '</div>'
            ].join('');
        }

        function widgetRoots() {
            var selector = '.card-widgets__widget, .card-widgets__item, .widgets__item, .widgets-card__item, .widgets-card__widget, .widget-card';
            var $roots = $('.clever_workflow_buttons_caption').closest(selector);
            var $block = $('#' + BLOCK_ID);

            if ($block.length) {
                $roots = $roots.add($block.closest(selector));
            }

            return $roots;
        }

        function setWidgetVisibility(visible) {
            var $roots = widgetRoots();
            var hidden = !visible;

            $roots.toggleClass('clever-workflow-native-widget--hidden', hidden);

            if (!$roots.length) {
                $('.clever_workflow_buttons_caption').toggleClass('clever-workflow-caption--hidden', hidden);
                $('#' + BLOCK_ID).parent().toggleClass('clever-workflow-widget-body--hidden', hidden);
            }
        }

        function normalizeCaption() {
            applyThemeClass();

            $('.clever_workflow_buttons_caption')
                .addClass('clever-workflow-native-header')
                .html(renderCaption());

            normalizeNativeWidgetHeader();
        }

        function isDarkTheme() {
            var className = [
                document.documentElement.className || '',
                document.body.className || ''
            ].join(' ').toLowerCase();
            var bodyBackground = '';

            if (
                className.indexOf('theme-dark') !== -1 ||
                className.indexOf('dark-theme') !== -1 ||
                className.indexOf('dark') !== -1 ||
                className.indexOf('night') !== -1
            ) {
                return true;
            }

            try {
                bodyBackground = window.getComputedStyle(document.body).backgroundColor || '';
            } catch (e) {
                bodyBackground = '';
            }

            var match = bodyBackground.match(/rgba?\((\d+),\s*(\d+),\s*(\d+)/i);

            if (!match) {
                return false;
            }

            var brightness = (parseInt(match[1], 10) * 299 + parseInt(match[2], 10) * 587 + parseInt(match[3], 10) * 114) / 1000;

            return brightness < 90;
        }

        function applyThemeClass() {
            $('html')
                .toggleClass('clever-workflow-theme-dark', isDarkTheme())
                .toggleClass('clever-workflow-theme-light', !isDarkTheme());
        }

        function normalizeNativeWidgetHeader() {
            var $block = $('#' + BLOCK_ID);
            var $roots = widgetRoots();

            $roots.each(function () {
                var $root = $(this);
                var $header = $root.find('.clever_workflow_buttons_caption').first();

                if (!$header.length) {
                    $header = $root.children().filter(function () {
                        var $child = $(this);

                        return !$child.find('#' + BLOCK_ID).length && !$child.is('#' + BLOCK_ID);
                    }).first();
                }

                if (!$header.length) {
                    return;
                }

                $root.addClass('clever-workflow-native-widget');
                $header
                    .addClass('clever-workflow-native-header')
                    .html(renderCaption());
            });
        }

        function decorateWidgetContainer() {
            var $block = $('#' + BLOCK_ID);

            if (!$block.length) {
                return;
            }

            $block.parent().addClass('clever-workflow-widget-body');
            $block.parent().parent().addClass('clever-workflow-widget-shell');
            applyThemeClass();
            normalizeCaption();
        }

        function mount() {
            var html = renderShell();

            if (typeof self.render_template === 'function') {
                self.render_template({
                    caption: {
                        class_name: 'clever_workflow_buttons_caption',
                        html: renderCaption()
                    },
                    body: '',
                    render: html
                });
            } else if (!$('#' + BLOCK_ID).length) {
                $('.card-widgets__widgets, .widgets__list, .linked-form__right, body').first().prepend(html);
            }

            decorateWidgetContainer();
            setWidgetVisibility(false);
            window.setTimeout(decorateWidgetContainer, 250);
            window.setTimeout(decorateWidgetContainer, 700);
            window.setTimeout(decorateWidgetContainer, 1400);
            scheduleLoadButtons();
        }

        function request(method, url, data, onSuccess, onError) {
            var payload = data || {};
            var completed = false;
            var timer = window.setTimeout(function () {
                if (!completed) {
                    completed = true;
                    onError({ timeout: true });
                }
            }, 10000);

            function success(response) {
                if (completed) {
                    return;
                }

                completed = true;
                window.clearTimeout(timer);
                onSuccess(parseResponse(response));
            }

            function fail(error) {
                if (completed) {
                    return;
                }

                completed = true;
                window.clearTimeout(timer);
                onError(error || {});
            }

            if (typeof self.$authorizedAjax !== 'function') {
                fail({ status: 401 });
                return;
            }

            if (method === 'GET') {
                payload = $.extend({}, payload, {widget_version: VERSION, _ts: Date.now()});
                var query = $.param(payload);
                url += query ? '?' + query : '';
            }

            var options = {
                url: url,
                method: method,
                dataType: 'json',
                timeout: 10000
            };
            if (method !== 'GET') {
                options.data = JSON.stringify(payload);
                options.contentType = 'application/json';
            }
            try {
                self.$authorizedAjax(options).done(success).fail(fail);
            } catch (error) {
                fail(error);
            }
        }

        function requestErrorMessage(error, fallback) {
            var response = parseResponse(error.responseJSON || error.responseText);
            if (((error.status >= 400 && error.status < 500) || error.status === 503) &&
                response && typeof response.message === 'string' && response.message.trim()) {
                return response.message.trim();
            }
            if (error.status === 401) return 'Не удалось подтвердить пользователя amoCRM. Обновите страницу.';
            if (error.status === 403) return 'Недостаточно прав. Обратитесь к администратору amoCRM.';
            return fallback;
        }

        function parseResponse(response) {
            if (typeof response === 'string') {
                try {
                    return JSON.parse(response);
                } catch (e) {
                    return {};
                }
            }

            return response || {};
        }

        function scheduleLoadButtons() {
            window.setTimeout(loadButtons, 120);
        }

        function loadButtons() {
            if (destroyed || !isLeadCardArea()) return;
            var leadId = currentLeadId();
            var $block = $('#' + BLOCK_ID);
            var $list = $block.find('.clever-workflow-card__list');
            var $status = $block.find('.clever-workflow-card__status');

            if (!$block.length || !$list.length) {
                if (loadRetries < 10) {
                    loadRetries += 1;
                    scheduleLoadButtons();
                }

                return;
            }

            if (!leadId) {
                setWidgetVisibility(false);
                $list.html('<div class="clever-workflow-card__empty">Откройте карточку сделки.</div>');
                return;
            }

            var block = $block[0];
            if ((runningCard && runningCard.block === block && runningCard.leadId === leadId) ||
                (listRequest && listRequest.block === block && listRequest.leadId === leadId)) return;

            var pending = {block: block, leadId: leadId};
            listRequest = pending;
            lastListLoad = Date.now();

            function finishListRequest() {
                if (listRequest !== pending) return false;
                listRequest = null;
                return !destroyed && isLeadCardArea() && currentLeadId() === leadId && $('#' + BLOCK_ID)[0] === block;
            }

            request(
                'GET',
                API_BASE,
                {
                    lead_id: leadId,
                    source: 'amo-button'
                },
                function (response) {
                    if (!finishListRequest()) return;
                    var workflows = response.workflows || [];

                    if (!response.ok) {
                        setWidgetVisibility(true);
                        $list.html('<div class="clever-workflow-card__empty">' + escapeHtml(response.message || 'Потоки недоступны.') + '</div>');
                        return;
                    }

                    if (!workflows.length) {
                        setWidgetVisibility(false);
                        $list.empty();
                        $status.text('');
                        return;
                    }

                    setWidgetVisibility(true);

                    $list.html(workflows.map(function (workflow) {
                        return '<button type="button" class="clever-workflow-card__button" data-workflow-id="' + workflow.id + '">' +
                            escapeHtml(workflow.name || ('Поток #' + workflow.id)) +
                            '</button>';
                    }).join(''));

                    $list.find('.clever-workflow-card__button').data('lead-id', leadId);
                    $status.text('');
                },
                function (error) {
                    if (!finishListRequest()) return;
                    setWidgetVisibility(true);
                    $list.html('<div class="clever-workflow-card__empty">' + escapeHtml(requestErrorMessage(error, 'Не удалось загрузить потоки. Проверьте подключение Clever.')) + '</div>');
                }
            );
        }

        function runWorkflow($button) {
            var leadId = currentLeadId();
            if (runningCard || !isLeadCardArea() || !leadId || $button.data('lead-id') !== leadId) return;
            var workflowId = $button.data('workflow-id');
            var $block = $('#' + BLOCK_ID);
            runningCard = {block: $block[0], leadId: leadId};
            var $buttons = $block.find('.clever-workflow-card__button');
            var $status = $block.find('.clever-workflow-card__status');
            var originalText = $button.text();
            function finish() {
                runningCard = null;
                $button.text(originalText);
                $buttons.prop('disabled', false);
                return !destroyed && isLeadCardArea() && currentLeadId() === leadId && $('#' + BLOCK_ID)[0] === $block[0];
            }

            $buttons.prop('disabled', true);
            $button.text('Запускаю...');
            $status.removeClass('clever-workflow-card__status--ok clever-workflow-card__status--error').text('');

            request(
                'POST',
                API_BASE + '/run',
                {
                    workflow_id: workflowId,
                    lead_id: leadId,
                    lead_name: currentLeadName(leadId),
                    source: 'amo-button'
                },
                function (response) {
                    if (!finish()) return;
                    if (response.ok) {
                        $status.removeClass('clever-workflow-card__status--ok clever-workflow-card__status--error').text('');
                    } else {
                        $status.addClass('clever-workflow-card__status--error').text(response.message || 'Не удалось запустить поток.');
                    }
                },
                function (error) {
                    if (!finish()) return;
                    $status.addClass('clever-workflow-card__status--error').text(requestErrorMessage(error, 'Не удалось запустить поток.'));
                }
            );

        }

        function selectedEntities(defaultType) {
            var selected = {};
            var entities = [];
            var seen = {};
            var invalid = false;
            var types = {lead: 'lead', leads: 'lead', contact: 'contact', contacts: 'contact', company: 'company', companies: 'company'};

            try {
                selected = self.list_selected ? (self.list_selected().selected || {}) : {};
            } catch (e) {
                selected = {};
            }

            var records = selected && typeof selected === 'object' ? Object.keys(selected) : [];
            if (!records.length || records.length > 250) {
                return {entities: [], error: 'Выберите от 1 до 250 элементов.'};
            }

            // Only SDK records carry identity. Indexes, phones and emails are not IDs.
            records.forEach(function (key) {
                var record = selected[key];
                if (!record || typeof record !== 'object' || Array.isArray(record)) {
                    invalid = true;
                    return;
                }
                var rawType = typeof record.type === 'undefined' ? defaultType :
                    (typeof record.type === 'string' ? record.type.toLowerCase() : null);
                var type = Object.prototype.hasOwnProperty.call(types, rawType) ? types[rawType] : null;
                if (typeof record.id !== 'number' && typeof record.id !== 'string') {
                    invalid = true;
                    return;
                }
                var id = Number(record.id);
                if (!type || !/^[1-9][0-9]*$/.test(String(record.id)) || id > 9007199254740991) {
                    invalid = true;
                    return;
                }
                var identity = type + ':' + id;
                if (!seen[identity]) {
                    entities.push({type: type, id: id});
                    seen[identity] = true;
                }
            });

            return {entities: invalid ? [] : entities, error: invalid ? 'Не удалось определить тип или ID выбранного элемента.' : ''};
        }

        function entityRowSelector(entity) {
            var area = { lead: 'leads', contact: 'contacts', company: 'companies' }[entity.type];
            var path = '/' + area + '/detail/' + entity.id;
            return '[data-' + entity.type + '-id="' + entity.id + '"]' +
                ', a[href$="' + path + '"], a[href*="' + path + '?"], a[href*="' + path + '#"], a[href*="' + path + '/"]';
        }

        function captureListSelection(entities) {
            var $checked = $('input[type="checkbox"]:checked')
                .not('#' + BULK_MODAL_ID + ' input[type="checkbox"]');
            var $rows = $();

            $checked.each(function () {
                $rows = $rows.add($(this).closest('tr, .list-row, .list__body-row, .pipeline_leads__item, .entity-row'));
            });

            $.each(entities, function (_, entity) {
                $(entityRowSelector(entity)).each(function () {
                    $rows = $rows.add($(this).closest('tr, .list-row, .list__body-row, .pipeline_leads__item, .entity-row'));
                });
            });

            return {
                entities: entities.slice(0),
                checkboxes: $checked.toArray(),
                rows: $rows.toArray()
            };
        }

        function markSelectedRow($row) {
            if (!$row.length) {
                return;
            }

            $row.addClass('is-checked checked selected list-row_checked list-row_selected');
            $row.find('input[type="checkbox"]').prop('checked', true).attr('checked', 'checked');
            $row.find('.control-checkbox, .control--checkbox, .checkboxes_dropdown__item, .list-row__cell-template')
                .addClass('is-checked checked selected');
        }

        function restoreListSelection(snapshot) {
            if (!snapshot) {
                return;
            }

            $.each(snapshot.checkboxes || [], function (_, checkbox) {
                var $checkbox = $(checkbox);

                $checkbox.prop('checked', true).attr('checked', 'checked');
                markSelectedRow($checkbox.closest('tr, .list-row, .list__body-row, .pipeline_leads__item, .entity-row'));
            });

            $.each(snapshot.rows || [], function (_, row) {
                markSelectedRow($(row));
            });

            $.each(snapshot.entities, function (_, entity) {
                $(entityRowSelector(entity)).each(function () {
                    markSelectedRow($(this).closest('tr, .list-row, .list__body-row, .pipeline_leads__item, .entity-row'));
                });
            });
        }

        function restoreListSelectionSoon(snapshot, $modal) {
            restoreListSelection(snapshot);

            function restoreIfOpen() {
                if ($modal[0] === $('#' + BULK_MODAL_ID)[0]) restoreListSelection(snapshot);
            }

            window.setTimeout(restoreIfOpen, 60);
            window.setTimeout(restoreIfOpen, 180);
            window.setTimeout(restoreIfOpen, 420);
        }

        function openBulkModal(defaultType) {
            injectStyles();

            var selection = selectedEntities(defaultType);
            var entities = selection.entities;
            var selectionSnapshot = captureListSelection(entities);

            $('#' + BULK_MODAL_ID).remove();
            $('body').append([
                '<div id="' + BULK_MODAL_ID + '" class="clever-workflow-bulk">',
                '<div class="clever-workflow-bulk__box">',
                '<div class="clever-workflow-bulk__head">',
                '<div class="clever-workflow-bulk__title">Потоки</div>',
                '<button type="button" class="clever-workflow-bulk__close" aria-label="Закрыть">×</button>',
                '</div>',
                '<div class="clever-workflow-bulk__body">',
                '<div class="clever-workflow-bulk__meta">Выбрано элементов: ' + entities.length + '. Отдельный запуск для каждого.</div>',
                '<div class="clever-workflow-bulk__content">',
                '<div class="clever-workflow-bulk__message clever-workflow-card__loader">Загрузка потоков</div>',
                '</div>',
                '</div>',
                '</div>',
                '</div>'
            ].join(''));

            var $modal = $('#' + BULK_MODAL_ID);
            $modal.data('entities', entities);
            restoreListSelectionSoon(selectionSnapshot, $modal);

            if (selection.error) {
                bulkMessage($modal, selection.error, true);
                return;
            }

            request(
                'GET',
                API_BASE,
                {
                    source: 'amo-bulk'
                },
                function (response) {
                    var workflows = response.workflows || [];

                    if (!response.ok) {
                        bulkMessage($modal, response.message || 'Потоки недоступны.', true);
                        return;
                    }

                    if (!workflows.length) {
                        bulkMessage($modal, 'Нет включенных потоков с запуском «Массовое действие». Добавьте этот способ запуска в нужный поток и включите его.', false);
                        return;
                    }

                    $modal.find('.clever-workflow-bulk__content').html(
                        '<div class="clever-workflow-bulk__list">' +
                        workflows.map(function (workflow) {
                            return '<button type="button" class="clever-workflow-bulk__scenario" data-workflow-id="' + workflow.id + '">' +
                                escapeHtml(workflow.name || ('Поток #' + workflow.id)) +
                                '</button>';
                        }).join('') +
                        '</div>'
                    );
                },
                function (error) {
                    bulkMessage($modal, requestErrorMessage(error, 'Не удалось загрузить потоки. Проверьте подключение Clever.'), true);
                }
            );
        }

        function bulkMessage($modal, message, isError) {
            $modal.find('.clever-workflow-bulk__content').html(
                '<div class="clever-workflow-bulk__message' + (isError ? ' clever-workflow-bulk__message--error' : '') + '">' +
                escapeHtml(message) +
                '</div>'
            );
        }

        function runBulkWorkflow($button) {
            var $modal = $('#' + BULK_MODAL_ID);
            var entities = $modal.data('entities') || [];
            var workflowId = $button.data('workflow-id');
            var $buttons = $modal.find('.clever-workflow-bulk__scenario');

            if ($modal.data('running')) return;
            if (!entities.length || entities.length > 250) {
                bulkMessage($modal, 'Выберите от 1 до 250 элементов.', true);
                return;
            }

            $modal.data('running', true);
            $buttons.prop('disabled', true);
            $button.text('Запускаю...');

            request(
                'POST',
                API_BASE + '/bulk-run',
                {
                    workflow_id: workflowId,
                    entities: entities,
                    source: 'amo-bulk'
                },
                function (response) {
                    if (response.ok) {
                        $modal.remove();
                    } else {
                        $modal.data('running', false);
                        $buttons.prop('disabled', false);
                        bulkMessage($modal, response.message || 'Не удалось запустить поток.', true);
                    }
                },
                function (error) {
                    $modal.data('running', false);
                    $buttons.prop('disabled', false);
                    bulkMessage($modal, requestErrorMessage(error, 'Не удалось запустить поток.'), true);
                }
            );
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
                return $candidate.find(dpWorkflowSelector).length === 1 &&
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
                var $workflow = $parent.find(dpWorkflowSelector);
                return $workflow.length === 1 && $workflow.is(':visible') &&
                    $workflow.closest(boundarySelector)[0] === boundary &&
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
                            node.matches(dpWorkflowSelector + ', ' + dpTokenSelector) ||
                            node.querySelector(dpWorkflowSelector + ', ' + dpTokenSelector)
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
            var $input = $action.find(dpWorkflowSelector);
            var $token = $action.find(dpTokenSelector);
            if ($action.length !== 1 || $input.length !== 1 || $token.length !== 1) {
                if (retry && dpRetries++ < 20) {
                    window.setTimeout(function () { renderDpSettings(true); }, 150);
                }
                return;
            }

            if ($action.find('.clever-workflow-dp').length) return;
            injectStyles();

            var $field = dpFieldRow($input, $action);
            var $tokenField = dpFieldRow($token, $action);
            var $container = $('<div class="clever-workflow-dp">' +
                '<select class="clever-workflow-dp__select" aria-label="Поток" disabled><option>Загрузка потоков...</option></select>' +
                '<div class="clever-workflow-dp__hint" role="alert" style="display:none"></div>' +
                '</div>');
            var $select = $container.find('select');
            var $hint = $container.find('.clever-workflow-dp__hint').hide();

            // Keep both controls in amoCRM's native form for its settings serializer.
            $input.hide();
            $token.hide();
            $tokenField.hide();
            $field.hide();
            var $labels = $action.find('label');
            if ($labels.length) {
                $labels.filter(function () {
                    return this.htmlFor && (this.htmlFor === $input.prop('id') || this.htmlFor === $token.prop('id'));
                }).hide();
            }

            if ($field.length) {
                $field.after($container);
            } else {
                $input.after($container);
            }

            function showError(message) {
                $select.html('<option value="">Потоки недоступны</option>');
                $hint.addClass('clever-workflow-dp__hint--error').text(message).show();
            }

            function setWorkflow(workflow) {
                $input.val(workflow ? String(workflow.id) : '');
                $token.val(workflow ? workflow.dp_token : '');
                $input.trigger('input').trigger('change');
                $token.trigger('input').trigger('change');
            }

            var loading = false;
            var workflows = [];
            $select.on('change', function () {
                if (loading || this.disabled) return;
                var value = $(this).val();
                setWorkflow(workflows.find(function (workflow) { return String(workflow.id) === value; }));
                $hint.removeClass('clever-workflow-dp__hint--error').text('').hide();
            });

            function loadWorkflows() {
                if (loading) return;
                loading = true;
                var currentValue = String($input.val() || '');
                $hint.removeClass('clever-workflow-dp__hint--error').text('').hide();
                $select.prop('disabled', true).html('<option value="">Загрузка потоков...</option>');

                request(
                    'GET',
                    API_BASE,
                    {
                        source: 'digital-pipeline',
                        entity: /^\/settings\/pipeline\/customers(?:\/|$)/.test(window.location.pathname) ? 'customer' : 'lead'
                    },
                    function (response) {
                        loading = false;
                        if (destroyed || !$container.parent().length) return;
                        if (!response.ok) {
                            showError(response.message || 'Потоки недоступны. Проверьте подключение Clever.');
                            return;
                        }

                        workflows = (Array.isArray(response.workflows) ? response.workflows : []).filter(function (workflow) {
                            return workflow && /^[1-9][0-9]*$/.test(String(workflow.id)) &&
                                typeof workflow.dp_token === 'string' && workflow.dp_token.length > 0;
                        });
                        if (!workflows.length) {
                            $select.html('<option value="">Нет включённых потоков Digital Pipeline</option>');
                            return;
                        }

                        $select.html('<option value="">Выберите поток</option>' + workflows.map(function (workflow) {
                            return '<option value="' + workflow.id + '">' + escapeHtml(workflow.name || ('Поток #' + workflow.id)) + '</option>';
                        }).join(''));

                        var current = workflows.find(function (workflow) { return String(workflow.id) === currentValue; });
                        $select.prop('disabled', false).val(current ? currentValue : '');
                        if (current && $token.val() !== current.dp_token) {
                            setWorkflow(current);
                        } else if (!current && currentValue) {
                            $hint.addClass('clever-workflow-dp__hint--error').text('Выбранный поток недоступен.').show();
                        }
                    },
                    function (error) {
                        loading = false;
                        if (destroyed || !$container.parent().length) return;
                        showError(error.timeout || error.statusText === 'timeout'
                            ? 'За 10 секунд не получен ответ. Откройте настройки триггера ещё раз.'
                            : requestErrorMessage(error, 'Не удалось загрузить потоки. Проверьте подключение Clever.'));
                    }
                );
            }

            loadWorkflows();
        }

        function escapeHtml(value) {
            return String(value || '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
        }

        this.callbacks = {
            render: function () {
                destroyed = false;
                loadRetries = 0;
                if (isLeadCardArea()) {
                    mount();
                }
                if (currentArea() === 'digital_pipeline' || /^\/settings\/pipeline(?:\/|$)/.test(window.location.pathname)) {
                    observeDpSettings();
                    renderDpSettings();
                }
                return true;
            },
            init: function () {
                return true;
            },
            bind_actions: function () {
                $(window).off('focus.cleverWorkflowButtons').on('focus.cleverWorkflowButtons', function () {
                    if (Date.now() - lastListLoad > 2000) loadButtons();
                });
                $(document).off('visibilitychange.cleverWorkflowButtons').on('visibilitychange.cleverWorkflowButtons', function () {
                    if (!document.hidden && Date.now() - lastListLoad > 2000) loadButtons();
                });
                $(document)
                    .off('click.cleverWorkflowButtons')
                    .on('click.cleverWorkflowButtons', '.clever-workflow-card__button', function () {
                        runWorkflow($(this));
                    })
                    .on('click.cleverWorkflowButtons', '.clever-workflow-bulk__close', function () {
                        $('#' + BULK_MODAL_ID).remove();
                    })
                    .on('click.cleverWorkflowButtons', '#' + BULK_MODAL_ID, function (event) {
                        if (event.target === this) {
                            $('#' + BULK_MODAL_ID).remove();
                        }
                    })
                    .on('click.cleverWorkflowButtons', '.clever-workflow-bulk__scenario', function () {
                        runBulkWorkflow($(this));
                    });

                return true;
            },
            'leads.selected': function () {
                openBulkModal('lead');
                return true;
            },
            'leads:selected': function () {
                openBulkModal('lead');
                return true;
            },
            leads: {
                selected: function () {
                    openBulkModal('lead');
                    return true;
                }
            },
            'contacts.selected': function () {
                openBulkModal();
                return true;
            },
            'contacts:selected': function () {
                openBulkModal();
                return true;
            },
            contacts: {
                selected: function () {
                    openBulkModal();
                    return true;
                }
            },
            companies: {
                selected: function () {
                    openBulkModal('company');
                    return true;
                }
            },
            settings: function ($settingsBody) {
                if ($settingsBody && !$settingsBody.find('.clever-workflow-setup').length) {
                    $settingsBody.append('<p class="clever-workflow-setup"><a href="' + SETUP_URL + '" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer">Инструкция по настройке Потоков</a></p>');
                }
                return true;
            },
            dpSettings: function () {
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
                if (dpObserver) {
                    dpObserver.disconnect();
                    dpObserver = null;
                }
                $(document).off('.cleverWorkflowButtons');
                $(window).off('.cleverWorkflowButtons');
            }
        };

        return this;
    };

    return Widget;
});
