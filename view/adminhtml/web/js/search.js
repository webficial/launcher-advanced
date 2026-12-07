define([], function () {
    'use strict';
    function normalize(value) {
        return String(value || '')
            .toLowerCase()
            .trim();
    }
    function prepare(items) {
        return items.map(function (item) {
            return Object.assign({}, item, {
                normalized: normalize(item.label),
                haystack: normalize(
                    [item.label, item.subtitle, item.keywords, item.configPath, item.structurePath].join(' ')
                )
            });
        });
    }
    // Navigation is the primary purpose of the launcher; relevance ranks within each tier.
    function priority(item) {
        return item.type === 'menu' ? 0 : item.type === 'config' ? 1 : 2;
    }
    function relevance(item, q) {
        var label = normalize(item.label),
            paths = item.type === 'config' ? [item.configPath, item.structurePath, item.keywords] : [];
        if (paths.some(function (path) {
            return normalize(path) === q;
        })) {
            return 120;
        }
        return label === q ? 100 : label.indexOf(q) === 0 ? 80 : label.indexOf(q) !== -1 ? 60 : 30;
    }
    function rank(items, query, mode, limit) {
        var q = normalize(query),
            words = q.split(/\s+/);
        if (!q) {
            return [];
        }
        return items
            .filter(function (item) {
                return (
                    (mode === 'all' || mode === item.type) &&
                    words.every(function (word) {
                        return item.haystack.indexOf(word) !== -1;
                    })
                );
            })
            .map(function (item) {
                return {
                    item: item,
                    score: relevance(item, q)
                };
            })
            .sort(function (a, b) {
                return (
                    priority(a.item) - priority(b.item) ||
                    b.score - a.score ||
                    a.item.label.localeCompare(b.item.label) ||
                    a.item.id.localeCompare(b.item.id)
                );
            })
            .slice(0, limit)
            .map(function (entry) {
                return entry.item;
            });
    }
    function group(item, groups) {
        return (
            Object.keys(groups).find(function (key) {
                return groups[key].indexOf(item.type) !== -1;
            }) || item.type
        );
    }
    function identity(item, groups) {
        var key = group(item, groups);
        return key && item.entityId != null ? key + ':' + item.entityId : item.id;
    }
    function merge(local, remote, query, groups, limit) {
        var q = normalize(query),
            seen = Object.create(null),
            buckets = Object.create(null),
            order = [];
        var ranked = local
            .concat(remote)
            .map(function (item, index) {
                var score = relevance(item, q);
                return { item: item, score: score, index: index };
            })
            .sort(function (a, b) {
                return priority(a.item) - priority(b.item) || b.score - a.score || a.index - b.index;
            })
            .filter(function (entry) {
                var key = identity(entry.item, groups);
                if (seen[key]) {
                    return false;
                }
                seen[key] = true;
                return true;
            })
            .slice(0, limit);
        ranked.forEach(function (entry) {
            var key = group(entry.item, groups);
            if (!buckets[key]) {
                buckets[key] = [];
                order.push(key);
            }
            buckets[key].push(entry.item);
        });
        return order.reduce(function (all, key) {
            return all.concat(buckets[key]);
        }, []);
    }
    return { prepare: prepare, rank: rank, identity: identity, group: group, merge: merge };
});
