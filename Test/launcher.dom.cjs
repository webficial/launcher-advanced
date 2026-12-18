'use strict';

// Run with jsdom 26 and jQuery 3 in an isolated Node test directory.
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {runInNewContext} = require('node:vm');
const {JSDOM} = require('jsdom');
const base = __dirname + '/../view/adminhtml/';
const template = readFileSync(base + 'templates/launcher.phtml', 'utf8').replace(/<\?[^]*?\?>/g, '');
const load = (file, deps, context = {}) => {
    let result;
    runInNewContext(readFileSync(base + 'web/js/' + file + '.js', 'utf8'), {
        ...context,
        define: (_, factory) => { result = factory(...deps); }
    });
    return result;
};
const search = load('search', []);
const preferences = load('preferences', [search]);

async function exercise(modifier, key) {
    const {window} = new JSDOM('<button id="start">Start</button>' + template, {url: 'https://admin.invalid/'});
    const {document} = window;
    const $ = require('jquery')(window);
    const pending = [];
    const pause = () => new Promise(resolve => setTimeout(resolve, 15));
    let modal;
    window.HTMLElement.prototype.scrollIntoView = () => {};
    $.fn.modal = function (options) {
        if (options === 'openModal') {
            modal.opened();
        } else {
            modal = options;
        }
        return this;
    };
    $.ajax = options => {
        const call = $.Deferred();
        call.options = options;
        // Simulate a response arriving even after cancellation.
        call.abort = () => { call.aborted = true; };
        pending.push(call);
        return call;
    };
    const init = load('launcher', [$, s => s, $.fn.modal, search, preferences],
        {window, document, URL, setTimeout, clearTimeout});
    const options = {shortcut: {modifier, key}, navigationUrl: '/nav', entityUrl: '/query', delay: 1};
    const root = document.querySelector('.js-launcher-root');
    init(options, root);
    init(options, root);
    $('#start').trigger('focus');
    $(document).trigger($.Event('keydown', {key, [modifier]: true}));
    const input = $('input');
    assert.equal(document.activeElement, input[0]);
    assert.equal(pending.length, 1);
    pending[0].resolve({items: []});
    input.val('猫').trigger('input');
    await pause();
    assert.equal(pending.length, 1);
    input.val('older').trigger('input');
    await pause();
    input.trigger('compositionstart');
    assert.ok(pending[1].aborted);
    input.val('latest').trigger('compositionend');
    await pause();
    assert.equal(pending[2].options.data.query, 'latest');
    const row = {type: 'sku', entityId: 3, label: '<img src=x>', url: '/product'};
    pending[2].resolve({items: [row, {...row, entityId: 4, url: 'javascript:void(0)'},
        {...row, entityId: 5, url: 'https://other.invalid/'}]});
    pending[1].resolve({items: []});
    assert.equal($('.js-launcher-result').length, 1);
    assert.equal($('.js-launcher-title').text(), row.label);
    assert.equal($('img').length, 0);
    assert.equal(input.attr('aria-activedescendant'), $('.js-launcher-result').attr('id'));
    let opened;
    window.open = url => { opened = url; };
    input.trigger($.Event('keydown', {key: 'Enter', ctrlKey: true}));
    assert.equal(opened, 'https://admin.invalid/product');
    modal.closed();
    assert.equal(document.activeElement, $('#start')[0]);
    window.close();
    console.log('PASS: ' + modifier + '+' + key + ' activation, focus, composition, stale responses, safe links and Enter');
}

exercise('ctrlKey', 'm').then(() => exercise('altKey', 'k'));
