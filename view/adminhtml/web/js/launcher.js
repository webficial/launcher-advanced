define(['jquery', 'mage/translate', 'Magento_Ui/js/modal/modal', './search'], function ($, $t, modal, search) {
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
            remoteNotice = '';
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
                return /^https?:$/.test(url.protocol) && url.origin === window.location.origin ? url.href : null;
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
            var $rows = $results.children('.js-launcher-result');
            active = $rows.length ? Math.max(0, Math.min(index, $rows.length - 1)) : -1;
            $rows.attr('aria-selected', 'false');
            if (active < 0) {
                $input.removeAttr('aria-activedescendant');
                return;
            }
            var $row = $rows.eq(active).attr('aria-selected', 'true');
            $input.attr('aria-activedescendant', $row.attr('id'));
            if (scroll) {
                $row[0].scrollIntoView({ block: 'nearest' });
            }
        }
        function render(rows, message, preserve) {
            var selected = preserve
                ? $results.children('.js-launcher-result').eq(active).attr('data-result-key')
                : null;
            var selectedIndex = 0;
            var fragment = document.createDocumentFragment(),
                count = 0,
                lastGroup = null;
            rows.forEach(function (item) {
                var url = safeUrl(item.url);
                if (!url) {
                    return;
                }
                var key = search.identity(item, groupMap);
                if (selected === key) {
                    selectedIndex = count;
                }
                var link = $('<a>', {
                    class: 'js-launcher-result',
                    id: 'js-launcher-result-' + count++,
                    href: url,
                    'data-result-key': key,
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
                if (group !== lastGroup) {
                    fragment.appendChild(
                        $('<div>', {
                            class: 'js-launcher-group-heading',
                            role: 'presentation',
                            'aria-hidden': 'true'
                        }).text(typeLabel)[0]
                    );
                    lastGroup = group;
                }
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
                fragment.appendChild(link[0]);
            });
            $results.empty().append(fragment);
            select(selectedIndex, false);
            $status.text(
                (count ? count + ' ' + $t(count === 1 ? 'result' : 'results') : '') +
                    (message ? (count ? ' · ' : '') + message : count ? '' : $t('No matching results'))
            );
        }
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
                render([], $t('Type to search Admin'));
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
            if (parsed.query.length < (options.minimum || 3) && !(/^\d+$/.test(parsed.query) && force)) {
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
            load();
            update(false);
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
                    select(active + (event.key === 'ArrowDown' ? 1 : -1), true);
                } else if (event.key === 'Enter') {
                    event.preventDefault();
                    var row = $results.children('.js-launcher-result').get(active);
                    if (row) {
                        if (event.ctrlKey || event.metaKey) {
                            window.open(row.href, '_blank', 'noopener');
                        } else {
                            window.location.assign(row.href);
                        }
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
                    target.scrollIntoView({ block: 'center' });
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
