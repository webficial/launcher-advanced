'use strict';

// Browser regression test with a standalone fixture and competing modal rules.
// Requires Less and Playwright; set CHROMIUM_PATH when using system Chromium.
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const less = require('less');
const {chromium} = require('playwright');

async function run() {
    const source = readFileSync(__dirname + '/../view/adminhtml/web/css/source/_module.less', 'utf8');
    const {css} = await less.render(source, {
        modifyVars: {'page-header-action__height': '40px'}
    });
    const browser = await chromium.launch({
        ...(process.env.CHROMIUM_PATH ? {executablePath: process.env.CHROMIUM_PATH} : {}),
        headless: true,
        args: ['--no-sandbox']
    });

    try {
        const page = await browser.newPage();
        const rows = Array.from({length: 40}, (_, i) => '<div class="js-launcher-result">Result ' + i + '</div>').join('');
        const markup = '<div class="modal-popup _inner-scroll js-launcher-modal">' +
            '<div class="modal-inner-wrap"><header class="modal-header">Admin Launcher</header>' +
            '<div class="modal-content"><div class="js-launcher-dialog">' +
            '<div class="js-launcher-searchbar">Search</div>' +
            '<div class="js-launcher-results">' + rows + '</div>' +
            '<div class="js-launcher-help">Keyboard shortcuts</div></div></div></div></div>';
        // Include potentially conflicting framework selectors after the module stylesheet.
        const nativeStyles = '.modal-popup{position:fixed;inset:0;background:#aaa;display:flex;align-items:center;' +
            'justify-content:center}.modal-inner-wrap{background:white;display:flex;flex-direction:column;' +
            'box-sizing:border-box}.modal-header,.modal-content{background:white;box-sizing:border-box}' +
            '.modal-popup._inner-scroll .modal-inner-wrap{overflow-y:auto;border-top-right-radius:0;' +
            'border-bottom-right-radius:0}.modal-popup._inner-scroll .modal-content{overflow-y:auto}';
        await page.setContent('<style>' + css + nativeStyles + '</style>' + markup);

        for (const width of [1200, 430]) {
            await page.setViewportSize({width, height: 850});
            for (const home of [false, true]) {
                await page.locator('.modal-popup').evaluate((node, isHome) =>
                    node.classList.toggle('js-launcher-home-modal', isHome), home);
                const result = await page.locator('.modal-inner-wrap').evaluate(node => {
                    const style = getComputedStyle(node);
                    const contentStyle = getComputedStyle(node.querySelector('.modal-content'));
                    const r = node.getBoundingClientRect();
                    const points = [[r.left + 1, r.top + 1], [r.right - 1, r.top + 1],
                        [r.left + 1, r.bottom - 1], [r.right - 1, r.bottom - 1]];
                    return {
                        corners: [style.borderTopLeftRadius, style.borderTopRightRadius,
                            style.borderBottomLeftRadius, style.borderBottomRightRadius],
                        overflow: [style.overflowX, style.overflowY, contentStyle.overflowY],
                        clipped: points.map(([x, y]) => !node.contains(document.elementFromPoint(x, y))),
                        width: r.width,
                        padding: contentStyle.paddingLeft
                    };
                });
                assert.deepEqual(result.corners, Array(4).fill('14px'));
                assert.deepEqual(result.overflow, Array(3).fill('hidden'));
                assert.deepEqual(result.clipped, Array(4).fill(true));
                assert.ok(Math.abs(result.width - Math.min(640, width * 0.92)) < 1);
                assert.equal(result.padding, width <= 480 ? '16px' : '24px');
                const scrollTop = await page.locator('.js-launcher-results').evaluate(node => {
                    node.scrollTop = 100;
                    return node.scrollTop;
                });
                assert.ok(scrollTop > 0, 'Results remain scrollable');
                console.log('PASS: ' + width + 'px, ' + (home ? 'home' : 'results') +
                    ' mode: equal clipped corners, unchanged width and scrolling.');
            }
        }
    } finally {
        await browser.close();
    }
}

run().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
