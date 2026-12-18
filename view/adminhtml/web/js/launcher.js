define(['jquery', 'mage/translate', 'Magento_Ui/js/modal/modal', './search', './preferences'], function ($, $t, modal, search, preferences) {
    'use strict';
    return function (options, element) {
        if (element.dataset.jsLauncherInitialized === '1') {
            return;
        }
        element.dataset.jsLauncherInitialized = '1';
        var $root = $(element),
            $dialog = $root.find('.js-launcher-dialog'),
            $input = $dialog.find('.js-launcher-query'),
            $results = $dialog.find('.js-launcher-results'),
            $status = $dialog.find('.js-launcher-status'),
            $modes = $dialog.find('.js-launcher-modes'),
            $help = $dialog.find('.js-launcher-help'),
            $clear = $dialog.find('.js-launcher-clear'),
            items = null,
            navRequest = null,
            request = null,
            timer = null,
            generation = 0,
            opened = false,
            active = -1,
            mode = 'all',
            local = [],
            previousFocus,
            types = options.types || {},
            groups = options.groups || {},
            groupMap = options.groupMap || {},
            composing = false,
            $filter,
            remoteRows = [],
            remoteNotice = '',
            prefs = options.preferences || {},
            saved = null,
            preferenceRequest = null,
            listRequest = null,
            preferenceError = '',
            expanded = {favorites: false, recent: false},
            managingFavorites = false,
            rendered = Object.create(null);
        var iconPaths = {
            order: 'M3 3h2l2 12h13l2-8H6 M9 20h.01 M18 20h.01',
            invoice: 'M5 3l3 2 4-2 4 2 3-2v18l-3-2-4 2-4-2-3 2z M9 9h6 M9 13h6',
            shipment: 'M2 5h13v12H2z M15 9h4l3 4v4h-7 M6 17v3 M18 17v3',
            sku: 'M3 7l9-4 9 4v10l-9 4-9-4z M3 7l9 5 9-5 M12 12v9',
            customer: 'M16 8a4 4 0 1 1-8 0 4 4 0 0 1 8 0 M4 21v-2a8 8 0 0 1 16 0v2',
            config: 'M12 3v3 M12 18v3 M3 12h3 M18 12h3 M5.6 5.6l2 2 M16.4 16.4l2 2 M5.6 18.4l2-2 M16.4 7.6l2-2 M18 12a6 6 0 1 1-12 0 6 6 0 0 1 12 0',
            menu: 'M4 6h16 M4 12h16 M4 18h16',
            page: 'M5 3h10l4 4v14H5z M15 3v5h4 M9 12h6 M9 16h6',
            category: 'M3 6h7l2 2h9v12H3z',
            arrow: 'M7 17L17 7 M7 7h10v10'
        };
        function icon(type) {
            var key =
                {
                    creditmemo: 'invoice',
                    rma: 'invoice',
                    'rma-id': 'invoice',
                    'company-id': 'customer',
                    'company-name': 'customer',
                    track: 'shipment',
                    email: 'order',
                    'external-order': 'order',
                    'product-id': 'sku',
                    'product-name': 'sku',
                    'customer-id': 'customer',
                    'customer-name': 'customer',
                    block: 'page',
                    'block-id': 'page',
                    'block-title': 'page',
                    'page-id': 'page',
                    'page-title': 'page',
                    'category-name': 'category'
                }[type] || type;
            var ns = 'http://www.w3.org/2000/svg',
                svg = document.createElementNS(ns, 'svg'),
                path = document.createElementNS(ns, 'path');
            svg.setAttribute('viewBox', '0 0 24 24');
            svg.setAttribute('aria-hidden', 'true');
            svg.setAttribute('fill', 'none');
            svg.setAttribute('stroke', 'currentColor');
            svg.setAttribute('stroke-width', '1.6');
            svg.setAttribute('stroke-linecap', 'round');
            svg.setAttribute('stroke-linejoin', 'round');
            path.setAttribute(
                'd',
                Object.prototype.hasOwnProperty.call(iconPaths, key) ? iconPaths[key] : iconPaths.page
            );
            svg.appendChild(path);
            return svg;
        }
        function resultLabel(item) {
            var names = {
                order: 'Order',
                invoice: 'Invoice',
                shipment: 'Shipment',
                creditmemo: 'Credit Memo',
                rma: 'Return (RMA)',
                'rma-id': 'Return (RMA)',
                email: 'Order',
                'external-order': 'Order'
            };
            return Object.prototype.hasOwnProperty.call(names, item.type)
                ? $t(names[item.type]) + ' #' + item.label
                : item.label;
        }
        function safeUrl(value) {
            if (typeof value !== 'string' || !value) {
                return null;
            }
            try {
                var url = new URL(value, window.location.href);
                return /^https?:$/.test(url.protocol) && url.origin === window.location.origin &&
                    !url.username && !url.password ? url.href : null;
            } catch (e) {
                return null;
            }
        }
        function cancel() {
            generation++;
            clearTimeout(timer);
            timer = null;
            if (request) {
                request.abort();
                request = null;
            }
        }
        function select(index, scroll) {
            var $rows = $results.find('.js-launcher-result');
            active = $rows.length ? Math.max(0, Math.min(index, $rows.length - 1)) : -1;
            $rows.attr('aria-selected', 'false');
            if (active < 0) {
                $input.removeAttr('aria-activedescendant');
                return;
            }
            var $row = $rows.eq(active).attr('aria-selected', 'true');
            $input.attr('aria-activedescendant', $row.attr('id'));
            if (scroll) {
                var panel = $row.closest('.js-launcher-saved-list')[0];
                if (panel) {
                    var rowBounds = $row[0].getBoundingClientRect(), panelBounds = panel.getBoundingClientRect();
                    if (rowBounds.top < panelBounds.top) {
                        panel.scrollTop -= panelBounds.top - rowBounds.top;
                    } else if (rowBounds.bottom > panelBounds.bottom) {
                        panel.scrollTop += rowBounds.bottom - panelBounds.bottom;
                    }
                } else {
                    $row[0].scrollIntoView({ block: 'nearest' });
                }
            }
        }
        function moveSelection(key) {
            var $rows = $results.find('.js-launcher-result');
            var columns = $rows.map(function () {
                return $(this).attr('data-section') || '';
            }).get();
            select(preferences.moveIndex(columns, active, key), true);
        }
        function render(rows, message, preserve, sections) {
            var home = Array.isArray(sections),
                scrollPositions = Object.create(null);
            if (home && preserve) {
                $results.find('.js-launcher-saved-list').each(function () {
                    scrollPositions[$(this).attr('data-section')] = this.scrollTop;
                });
            }
            $results.toggleClass('js-launcher-home', home);
            $dialog.closest('.js-launcher-modal').toggleClass('js-launcher-home-modal', home);
            $modes.prop('hidden', !options.entityUrl || home);
            $status.prop('hidden', home && !message);
            $help.text(home ? $t('↑ ↓ Navigate · ← → Switch sections · Enter Open · Ctrl+Enter New Tab · Alt+F Favorite · Esc Close') :
                $t('↑ ↓ Navigate · Enter Open · Ctrl+Enter New Tab · Alt+F Favorite · Esc Close'));
            var selected = preserve
                ? $results.find('.js-launcher-result').eq(active).attr('data-result-key')
                : null;
            var selectedIndex = 0;
            var fragment = document.createDocumentFragment(),
                count = 0,
                lastGroup = null;
            rendered = Object.create(null);
            function appendRow(item, section, target) {
                var url = safeUrl(item.url);
                if (!url) {
                    return;
                }
                var key = search.identity(item, groupMap);
                rendered[key] = item;
                if (selected === key) {
                    selectedIndex = count;
                }
                var link = $('<a>', {
                    class: 'js-launcher-result',
                    id: 'js-launcher-result-' + count++,
                    href: url,
                    'data-result-key': key,
                    'data-section': section || '',
                    role: 'option',
                    tabindex: '-1',
                    'aria-selected': 'false'
                });
                var content = $('<span>', { class: 'js-launcher-result-content' }).append(
                    $('<span>', { class: 'js-launcher-title' }).text(resultLabel(item)),
                    $('<span>', { class: 'js-launcher-subtitle' }).text(item.subtitle || '')
                );
                if (item.type === 'config' && item.configPath) {
                    content.append(
                        $('<span>', { class: 'js-launcher-subtitle' }).text(item.configPath)
                    );
                }
                var group = search.group(item, groupMap);
                var typeLabel =
                    groups[group] ||
                    types[item.type] ||
                    (item.type === 'menu' ? $t('Menu') : item.type === 'config' ? $t('Config') : item.type);
                if (!home && group !== lastGroup) {
                    fragment.appendChild(
                        $('<div>', {
                            class: 'js-launcher-group-heading',
                            role: 'presentation',
                            'aria-hidden': 'true'
                        }).text(typeLabel)[0]
                    );
                    lastGroup = group;
                }
                link.attr('title', resultLabel(item) + (item.subtitle ? ' · ' + item.subtitle : '') +
                    (item.configPath ? ' · ' + item.configPath : ''));
                link.attr(
                    'aria-label',
                    resultLabel(item) + ' · ' + typeLabel + (item.subtitle ? ' · ' + item.subtitle : '') +
                        (item.configPath ? ' · ' + item.configPath : '')
                );
                link.append(
                    $('<span>', { class: 'js-launcher-result-icon' }).append(icon(item.type)),
                    content,
                    $('<span>', { class: 'js-launcher-result-type' }).text(typeLabel),
                    $('<span>', { class: 'js-launcher-result-arrow' }).append(icon('arrow'))
                );
                var wrapper = $('<div>', {class: 'js-launcher-result-row'}).append(link);
                if (prefs.favorites) {
                    var pinned = isPinned(key);
                    wrapper.append(control(pinned ? '★' : '☆', pinned ? $t('Remove favorite') :
                        $t('Add favorite'), pinned ? 'unpin' : 'pin', item)
                        .attr('aria-pressed', pinned ? 'true' : 'false'));
                }
                if (section === 'favorites' && managingFavorites) {
                    wrapper.append(control('↑', $t('Move favorite up'), 'up', item),
                        control('↓', $t('Move favorite down'), 'down', item));
                }
                if (section === 'recent') {
                    wrapper.append(control('×', $t('Remove from history'), 'remove', item));
                }
                target.appendChild(wrapper[0]);
            }
            if (home) {
                sections.forEach(function (section) {
                    var name = section.name, entries = section.items,
                        panel = $('<div>', {class: 'js-launcher-saved-panel', 'data-section': name}),
                        heading = $('<div>', {class: 'js-launcher-saved-heading'}),
                        title = $('<span>', {class: 'js-launcher-saved-title'}),
                        list = $('<div>', {class: 'js-launcher-saved-list', 'data-section': name}),
                        footer = $('<div>', {class: 'js-launcher-saved-footer'}),
                        limit = name === 'favorites' ? prefs.visibleFavorites : prefs.visibleRecent;
                    title.append($('<span>', {class: 'js-launcher-section-icon', 'aria-hidden': 'true'})
                        .text(name === 'favorites' ? '★' : '◷'));
                    title.append($('<span>').text(name === 'favorites' ? $t('Favorites') : $t('Recent searches')));
                    title.append($('<span>', {class: 'js-launcher-section-count'}).text(entries.length));
                    heading.append(title);
                    if (name === 'recent') {
                        heading.append(control($t('Clear'), $t('Clear history'), 'clear'));
                    }
                    if (name === 'favorites' && entries.length) {
                        heading.append(control(managingFavorites ? $t('Done') : $t('Manage'),
                            $t('Manage favorites'), 'manage').attr('aria-pressed', managingFavorites ? 'true' : 'false'));
                    }
                    entries.slice(0, expanded[name] ? entries.length : limit).forEach(function (item) {
                        appendRow(item, name, list[0]);
                    });
                    if (!entries.length) {
                        list.append($('<div>', {class: 'js-launcher-empty'})
                            .text(name === 'favorites' ? $t('Star search results to add favorites.') :
                                $t('No recent searches yet.')));
                    }
                    if (entries.length > limit) {
                        footer.append(control(expanded[name] ? $t('Show less') :
                            $t('View all') + ' (' + entries.length + ')', $t('Toggle section'), 'expand-' + name)
                            .attr('aria-expanded', expanded[name] ? 'true' : 'false'));
                    }
                    panel.append(heading, list, footer);
                    fragment.appendChild(panel[0]);
                });
            } else {
                rows.forEach(function (item) { appendRow(item, null, fragment); });
            }
            $results.empty().append(fragment);
            if (home) {
                $results.find('.js-launcher-saved-list').each(function () {
                    this.scrollTop = scrollPositions[$(this).attr('data-section')] || 0;
                });
            }
            select(selectedIndex, false);
            $status.text(home ? (message || '') :
                (count ? count + ' ' + $t(count === 1 ? 'result' : 'results') : '') +
                    (message ? (count ? ' · ' : '') + message : count ? '' : $t('No matching results')));
        }
        function isPinned(key) {
            return !!saved && saved.favorites.some(function (item) {
                return search.identity(item, groupMap) === key;
            });
        }
        function enabledPreferences() {
            return options.preferencesUrl && (prefs.favorites || prefs.recent);
        }
        function control(label, title, action, item) {
            return $('<button>', {type: 'button', class: 'js-launcher-preference-action',
                'aria-label': title, title: title}).text(label).on('click', function () {
                if (action === 'manage') {
                    managingFavorites = !managingFavorites;
                    renderHome();
                    $input.trigger('focus');
                    return;
                }
                if (action.indexOf('expand-') === 0) {
                    var name = action.slice(7);
                    expanded[name] = !expanded[name];
                    renderHome();
                    $input.trigger('focus');
                    return;
                }
                mutate(action, item);
            });
        }
        function renderHome() {
            if (!enabledPreferences()) {
                render([], $t('Type to search Admin'));
                return;
            }
            var sections = saved ? preferences.sections(saved, prefs, groupMap) : [];
            render([], preferenceError || (!saved ? $t('Loading favorites and recent searches…') :
                ''), true, sections);
        }
        function preferenceCall(action, item) {
            var data = {operation: action, form_key: window.FORM_KEY, isAjax: true};
            if (item) {
                Object.assign(data, preferences.reference(item, groupMap));
            }
            return $.ajax({url: options.preferencesUrl, method: 'POST', dataType: 'json', data: data,
                showLoader: false, timeout: 15000});
        }
        function refreshSaved(data) {
            if (!data || !Array.isArray(data.favorites) || !Array.isArray(data.recent)) {
                preferenceError = $t('Preferences unavailable. Close and reopen to retry.');
            } else {
                saved = data;
                preferenceError = '';
            }
            if (opened) {
                if (!$input.val().trim()) {
                    renderHome();
                } else {
                    render(search.merge(local, remoteRows, parse().query, groupMap, 25),
                        preferenceError || remoteNotice, true);
                }
            }
        }
        function loadSaved() {
            if (listRequest || preferenceRequest) {
                return;
            }
            listRequest = preferenceCall('list').done(refreshSaved).fail(function (xhr, state) {
                if (state !== 'abort' && opened) {
                    preferenceError = $t('Preferences unavailable. Close and reopen to retry.');
                    if (!$input.val().trim()) {
                        renderHome();
                    }
                }
            }).always(function () {
                listRequest = null;
            });
        }
        function abortSavedLoad() {
            if (listRequest) {
                listRequest.abort();
                listRequest = null;
            }
        }
        function mutate(action, item) {
            if (preferenceRequest) {
                return;
            }
            abortSavedLoad();
            preferenceRequest = preferenceCall(action, item).done(refreshSaved).fail(function (xhr) {
                preferenceError = (xhr.responseJSON && xhr.responseJSON.message) ||
                    $t('Preferences unavailable. Please retry.');
                $status.prop('hidden', false).text(preferenceError);
            }).always(function () {
                preferenceRequest = null;
            });
            $input.trigger('focus');
        }
        function navigate(row, newTab) {
            var item = rendered[$(row).attr('data-result-key')];
            if (!enabledPreferences()) {
                if (newTab) {
                    window.open(row.href, '_blank', 'noopener');
                } else {
                    window.location.assign(row.href);
                }
                return;
            }
            if (!item || preferenceRequest) {
                $status.prop('hidden', false).text($t('Please wait for preferences to finish loading.'));
                return;
            }
            abortSavedLoad();
            var fromHome = !$input.val().trim(),
                target = newTab ? window.open('about:blank', '_blank') : null;
            if (newTab && !target) {
                $status.prop('hidden', false).text($t('Allow popups to open a new tab.'));
                return;
            }
            if (target) {
                target.opener = null;
            }
            preferenceRequest = preferenceCall('open', item).done(function (data) {
                var url = data && safeUrl(data.url);
                if (!url) {
                    if (target) { target.close(); }
                    $status.prop('hidden', false).text($t('Destination unavailable.'));
                    return;
                }
                if (target) {
                    target.location.replace(url);
                    saved = null;
                } else {
                    window.location.assign(url);
                }
            }).fail(function (xhr) {
                // Optional preference storage must not break ordinary, already authorized search links.
                // Never fall back for saved destinations or explicit ACL/validation failures.
                if (!fromHome && (xhr.status === 0 || xhr.status >= 500)) {
                    var fallback = safeUrl(row.href);
                    if (fallback) {
                        if (target) {
                            target.location.replace(fallback);
                        } else {
                            window.location.assign(fallback);
                        }
                        return;
                    }
                }
                if (target) { target.close(); }
                $status.prop('hidden', false).text($t('Destination unavailable. Search again or retry.'));
            }).always(function () {
                preferenceRequest = null;
                if (target && opened) {
                    loadSaved();
                }
            });
        }
        $results.on('click auxclick', '.js-launcher-result', function (event) {
            if (event.type === 'auxclick' && event.button !== 1) {
                return;
            }
            event.preventDefault();
            navigate(this, event.ctrlKey || event.metaKey || event.button === 1);
        });
        function parse() {
            var q = $input.val().trim(),
                selected = mode,
                match = /^([a-z]+(?:-[a-z]+)?):\s*(.*)$/i.exec(q);
            if (match) {
                var prefix = match[1].toLowerCase();
                var aliases = {
                    product: 'products',
                    customer: 'customers',
                    category: 'categories',
                    o: 'orders',
                    p: 'products',
                    c: 'customers',
                    cfg: 'config',
                    company: 'companies'
                };
                selected = Object.prototype.hasOwnProperty.call(aliases, prefix) ? aliases[prefix] : prefix;
                q = match[2].trim();
            }
            return { query: q, mode: selected };
        }
        function remote(parsed, token) {
            timer = null;
            if (!opened || token !== generation) {
                return;
            }
            $status.text($t('Searching entities…'));
            request = $.ajax({
                url: options.entityUrl,
                data: { query: parsed.query, type: parsed.mode, form_key: window.FORM_KEY, isAjax: true },
                dataType: 'json',
                method: 'POST',
                showLoader: false,
                timeout: 10000,
                cache: false
            })
                .done(function (data) {
                    if (opened && token === generation) {
                        if (!data || !Array.isArray(data.items)) {
                            remoteNotice = $t('Invalid search response');
                            render(local, remoteNotice, true);
                            return;
                        }
                        remoteRows = data.items;
                        remoteNotice = data.notice || '';
                        render(search.merge(local, remoteRows, parsed.query, groupMap, 25), remoteNotice, true);
                    }
                })
                .fail(function (xhr, state) {
                    if (opened && token === generation && state !== 'abort') {
                        remoteNotice = $t('Entity search unavailable. Try again.');
                        render(local, remoteNotice, true);
                    }
                });
        }
        function update(force) {
            cancel();
            remoteRows = [];
            remoteNotice = '';
            var parsed = parse(),
                token = generation;
            $clear.prop('hidden', !$input.val().length);
            local = search.merge(
                search.rank(items || [], parsed.query, parsed.mode, 20),
                [],
                parsed.query,
                groupMap,
                20
            );
            if (!parsed.query) {
                renderHome();
                return;
            }
            if (!options.entityUrl || parsed.mode === 'menu' || parsed.mode === 'config') {
                render(local, items === null ? $t('Loading navigation…') : '');
                return;
            }
            if (
                parsed.mode !== 'all' &&
                !Object.prototype.hasOwnProperty.call(types, parsed.mode) &&
                !Object.prototype.hasOwnProperty.call(groups, parsed.mode)
            ) {
                render(local, $t('Search type unavailable.'));
                return;
            }
            if (parsed.mode === 'all' && options.automatic === false) {
                render(local, '');
                return;
            }
            if (Array.from(parsed.query).length < (options.minimum || 3) && !(/^\d+$/.test(parsed.query) && force)) {
                render(local, $t('Keep typing to search records.'));
                return;
            }
            if (
                (parsed.mode === 'email' || parsed.mode === 'customer') &&
                !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(parsed.query)
            ) {
                render(local, $t('Enter a complete email address.'));
                return;
            }
            render(local, $t('Searching entities…'));
            timer = setTimeout(
                function () {
                    remote(parsed, token);
                },
                force ? 0 : options.delay || 300
            );
        }
        function load() {
            if (items !== null || navRequest) {
                return;
            }
            navRequest = $.ajax({
                url: options.navigationUrl,
                data: { isAjax: true },
                dataType: 'json',
                method: 'GET',
                cache: false,
                showLoader: false,
                timeout: 15000
            })
                .done(function (data) {
                    if (!data || !Array.isArray(data.items)) {
                        $status.text($t('Invalid navigation response'));
                        return;
                    }
                    items = search.prepare(data.items);
                    if (opened) {
                        var parsed = parse();
                        if (!parsed.query) {
                            return;
                        }
                        local = search.merge(
                            search.rank(items, parsed.query, parsed.mode, 20),
                            [],
                            parsed.query,
                            groupMap,
                            20
                        );
                        var pending = timer !== null || (request && request.readyState !== 4);
                        render(
                            search.merge(local, remoteRows, parsed.query, groupMap, 25),
                            pending ? $t('Searching entities…') : remoteNotice,
                            true
                        );
                    }
                })
                .fail(function () {
                    if (opened) {
                        $status.text($t('Navigation unavailable. Close and reopen to retry.'));
                    }
                })
                .always(function () {
                    navRequest = null;
                });
        }
        function open() {
            if (opened || $('.modal-popup._show, .modal-slide._show').length) {
                return;
            }
            previousFocus = document.activeElement;
            mode = 'all';
            if ($filter) {
                $filter.val('all');
            }
            opened = true;
            $dialog.modal('openModal');
            expanded = {favorites: false, recent: false};
            managingFavorites = false;
            saved = null;
            preferenceError = '';
            load();
            update(false);
            if (enabledPreferences()) {
                loadSaved();
            }
        }
        $dialog.removeAttr('hidden').modal({
            type: 'popup',
            responsive: true,
            innerScroll: true,
            modalClass: 'js-launcher-modal',
            title: $t('Admin Launcher'),
            buttons: [],
            focus: '.js-launcher-query',
            opened: function () {
                $input.attr('aria-expanded', 'true').trigger('focus');
            },
            closed: function () {
                opened = false;
                cancel();
                abortSavedLoad();
                $input.val('').attr('aria-expanded', 'false');
                local = [];
                remoteRows = [];
                remoteNotice = '';
                $clear.prop('hidden', true);
                render([], $t('Type to search Admin'));
                if (previousFocus && document.contains(previousFocus)) {
                    previousFocus.focus();
                }
            }
        });
        $('#js-launcher-header-trigger').on('click.jsLauncher', open).prop('disabled', false);
        $(document).on('keydown.jsLauncher', function (event) {
            var original = event.originalEvent || event,
                modifier = options.shortcut.modifier;
            if (
                original.repeat ||
                original.isComposing ||
                event.shiftKey ||
                !event[modifier] ||
                ['ctrlKey', 'altKey', 'metaKey'].some(function (key) {
                    return key !== modifier && event[key];
                })
            ) {
                return;
            }
            if (String(event.key || '').toLowerCase() === options.shortcut.key) {
                event.preventDefault();
                open();
            }
        });
        $input
            .on('compositionstart', function () {
                composing = true;
                cancel();
            })
            .on('compositionend', function () {
                composing = false;
                update(false);
            })
            .on('input', function () {
                if (!composing) {
                    update(false);
                }
            })
            .on('keydown', function (event) {
                if (composing || (event.originalEvent && event.originalEvent.isComposing)) {
                    return;
                }
                if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                    event.preventDefault();
                    if ($results.hasClass('js-launcher-home')) {
                        moveSelection(event.key);
                    } else {
                        select(active + (event.key === 'ArrowDown' ? 1 : -1), true);
                    }
                } else if ((event.key === 'ArrowLeft' || event.key === 'ArrowRight') &&
                    $results.hasClass('js-launcher-home') && !$input.val().trim()) {
                    event.preventDefault();
                    moveSelection(event.key);
                } else if (event.altKey && String(event.key).toLowerCase() === 'f' && prefs.favorites) {
                    event.preventDefault();
                    var selected = $results.find('.js-launcher-result').get(active);
                    if (selected) {
                        var key = $(selected).attr('data-result-key');
                        mutate(isPinned(key) ? 'unpin' : 'pin', rendered[key]);
                    }
                } else if (event.key === 'Enter') {
                    event.preventDefault();
                    var row = $results.find('.js-launcher-result').get(active);
                    if (row) {
                        navigate(row, event.ctrlKey || event.metaKey);
                    } else if (options.entityUrl && (!request || request.readyState === 4)) {
                        update(true);
                    }
                }
            });
        $clear.on('click', function () {
            $input.val('');
            update(false);
            $input.trigger('focus');
        });
        // Optional filters; changing a filter automatically searches.
        if (options.entityUrl) {
            $modes.removeAttr('hidden');
            var choices = Object.assign(
                { all: $t('All entities'), menu: $t('Menu'), config: $t('Configuration') },
                groups
            );
            $filter = $('<select>', { 'aria-label': $t('Search type'), class: 'js-launcher-filter' });
            Object.keys(choices).forEach(function (key) {
                $filter.append($('<option>', { value: key }).text(choices[key]));
            });
            $filter.on('change', function () {
                mode = this.value;
                update(false);
                $input.trigger('focus');
            });
            var $specific = $('<optgroup>', { label: $t('Specific searches') });
            Object.keys(types).forEach(function (key) {
                $specific.append($('<option>', { value: key }).text(types[key]));
            });
            $filter.append($specific);
            $modes.append($filter);
        }
        function focusConfig() {
            var form = document.getElementById('config-edit-form');
            if (!form) {
                return;
            }
            var hash = window.location.hash,
                prefix = '#js-launcher-';
            if (hash.indexOf(prefix) !== 0) {
                return;
            }
            var id;
            try {
                id = decodeURIComponent(hash.slice(prefix.length));
            } catch (e) {
                return;
            }
            if (!/^[\w-]+$/.test(id)) {
                return;
            }
            var attempts = 0;
            function reveal() {
                if (hash !== window.location.hash) {
                    return;
                }
                var target =
                    document.getElementById(id) ||
                    document.getElementById('row_' + id) ||
                    document.getElementById(id + '-head');
                if (!target || !form.contains(target)) {
                    if (++attempts < 15) {
                        setTimeout(reveal, 200);
                    }
                    return;
                }
                var $target = $(target),
                    $groups = $target.parentsUntil(form, '.section-config');
                $($groups.get().reverse()).each(function () {
                    var $heading = $(this).children('.entry-edit-head').find('a').first(),
                        $fieldset = $(this).children('fieldset').first();
                    if ($heading.length && $fieldset.length && $fieldset.css('display') === 'none') {
                        $heading[0].click();
                    }
                });
                if ($target.is('fieldset') && $target.css('display') === 'none') {
                    var heading = document.getElementById(id + '-head');
                    if (heading && form.contains(heading)) {
                        heading.click();
                    }
                }
                $target.addClass('js-launcher-highlight');
                setTimeout(function () {
                    if (hash === window.location.hash) {
                        target.scrollIntoView({ block: 'center' });
                    }
                }, 200);
                setTimeout(function () {
                    $target.removeClass('js-launcher-highlight');
                }, 3000);
            }
            reveal();
        }
        focusConfig();
        $(window).on('hashchange.jsLauncher', focusConfig);
    };
});
