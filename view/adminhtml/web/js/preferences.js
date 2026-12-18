define(['./search'], function (search) {
    'use strict';

    function reference(item, groups) {
        var key = search.identity(item, groups), separator = key.indexOf(':');
        return {item_type: key.slice(0, separator), reference_key: key.slice(separator + 1)};
    }

    function sections(saved, options, groups) {
        var result = [], pinned = Object.create(null);
        if (options.favorites) {
            saved.favorites.forEach(function (item) {
                pinned[search.identity(item, groups)] = true;
            });
            result.push({name: 'favorites', items: saved.favorites});
        }
        if (options.recent) {
            result.push({
                name: 'recent',
                items: saved.recent.filter(function (item) {
                    return !pinned[search.identity(item, groups)];
                })
            });
        }
        return options.recentFirst ? result.reverse() : result;
    }

    /** Move within a section, or to the corresponding row of the adjacent section. */
    function moveIndex(columns, active, key) {
        if (!columns.length) {
            return -1;
        }
        active = Math.max(0, Math.min(active, columns.length - 1));
        var sections = columns.filter(function (name, i) { return columns.indexOf(name) === i; }),
            current = columns[active],
            indices = columns.map(function (name, i) { return name === current ? i : -1; })
                .filter(function (i) { return i >= 0; }),
            row = indices.indexOf(active);
        if (key === 'ArrowUp' || key === 'ArrowDown') {
            return indices[Math.max(0, Math.min(row + (key === 'ArrowDown' ? 1 : -1), indices.length - 1))];
        }
        var next = sections[sections.indexOf(current) + (key === 'ArrowRight' ? 1 : -1)];
        if (typeof next === 'undefined') {
            return active;
        }
        var target = columns.map(function (name, i) { return name === next ? i : -1; })
            .filter(function (i) { return i >= 0; });
        return target[Math.min(row, target.length - 1)];
    }

    return {reference: reference, sections: sections, moveIndex: moveIndex};
});
