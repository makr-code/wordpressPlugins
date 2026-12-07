const { test } = require('node:test');
const assert = require('node:assert/strict');
const { chromium } = require('playwright');

const baseURL = process.env.WORDPRESS_URL || 'http://localhost/wordpress/';
const asset = path => new URL('wp-content/' + path, baseURL).href;

test('header cart matches icon buttons and retains its checkout dialog', async () => {
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage();
        await page.goto(baseURL);
        const cart = page.locator('.site-header .themisdb-cart-button');
        const menu = page.locator('.site-header .tv3-header-split-left .wp-block-navigation__responsive-container-open');
        const appearance = locator => locator.evaluate(el => {
            const css = getComputedStyle(el);
            return Object.fromEntries(['width', 'height', 'padding', 'borderRadius', 'borderTopColor',
                'borderTopWidth', 'backgroundColor', 'color'].map(key => [key, css[key]]));
        });
        for (const width of [1440, 840, 390, 320]) {
            await page.setViewportSize({ width, height: 900 });
            const style = await appearance(cart);
            assert.equal(style.width, '44px', 'cart width at ' + width);
            assert.equal(style.height, '44px', 'cart height at ' + width);
            assert.equal(style.borderRadius, '10px');
            if (await menu.isVisible()) assert.deepEqual(style, await appearance(menu));
            const bounds = await cart.boundingBox();
            assert.ok(bounds.x >= 0 && bounds.x + bounds.width <= width, 'cart fits at ' + width);
        }
        await cart.hover();
        await page.waitForTimeout(200);
        assert.equal((await appearance(cart)).color, (await appearance(menu)).color);
        await cart.focus();
        await page.keyboard.press('Enter');
        await page.locator('#themisdb-checkout-dialog').waitFor({ state: 'visible' });
        await page.locator('#themisdb-checkout-dialog iframe').contentFrame().locator('body').evaluate(() => window.parent.postMessage({
            type: 'themisdb-cart-state',
            count: 3,
            total: 249.5,
            currency: 'EUR',
        }, window.location.origin === 'null' ? '*' : window.location.origin));
        await page.waitForFunction(() => document.querySelector('.themisdb-cart-count').textContent === '3');
        assert.equal(await cart.getAttribute('aria-label').then(value => value.includes('3 Positionen')), true);
        assert.equal(await page.locator('.themisdb-cart-count').isVisible(), true);
        await page.keyboard.press('Escape');
        await page.locator('#themisdb-checkout-dialog').waitFor({ state: 'hidden' });
        assert.equal(await cart.evaluate(el => el === document.activeElement), true);
    } finally {
        await browser.close();
    }
});

test('plugin base styles are standalone, scoped and accept theme palette tokens', async () => {
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage();
        const url = new URL('plugin-presentation-fixture/', baseURL).href;
        const css = ['order-request', 'product-detail', 'shopping-cart']
            .map(name => asset('plugins/themisdb-order-request/assets/css/' + name + '.css'));
        css.push(asset('plugins/themisdb-support-portal/assets/css/support-portal.css'));
        await page.route(url, route => route.fulfill({
            contentType: 'text/html',
            body: '<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1">' +
                css.map(href => '<link rel="stylesheet" href="' + href + '">').join('') +
                '<div id="outside" class="form-group loading"><label>Outside plugins</label></div>' +
                '<div class="themisdb-order-flow"><div class="order-content"><div class="form-group"><label>Inside</label>' +
                '<input type="text"></div><div class="order-navigation"><button class="button-next">Next</button></div></div></div>' +
                '<div class="themisdb-product-detail"><div class="tpd-edition-card tpd-edition-card--selected">Edition</div></div>' +
                '<div class="themisdb-shopping-cart"><a class="tsc-btn tsc-btn--primary">Checkout</a></div>' +
                '<div class="themisdb-support-login-wrap"><button class="themisdb-support-btn themisdb-support-btn-primary">Login</button></div>',
        }));
        await page.goto(url);
        const style = (selector, property) => page.locator(selector).evaluate((el, key) => getComputedStyle(el)[key], property);
        assert.equal(await style('.order-content', 'backgroundColor'), 'rgb(255, 255, 255)');
        assert.equal(await style('.button-next', 'backgroundColor'), 'rgb(0, 115, 170)');
        assert.equal(await style('.tsc-btn', 'backgroundColor'), 'rgb(37, 99, 235)');
        assert.equal(await style('.tsc-btn', 'whiteSpace'), 'nowrap');
        assert.equal(await style('#outside', 'opacity'), '1');
        assert.equal(await style('#outside', 'marginBottom'), '0px');
        assert.equal(await style('#outside label', 'display'), 'inline');
        assert.equal(await style('.themisdb-order-flow label', 'display'), 'block');
        await page.addStyleTag({ url: asset('themes/themisdb-pulse/style.css') });
        await page.addStyleTag({ url: asset('themes/themisdb-pulse/assets/css/color-schemes.css') });
        for (const [scheme, color] of [
            ['tv3-scheme-modern-slate', 'rgb(46, 111, 168)'],
            ['tv3-scheme-themis-original', 'rgb(31, 127, 97)'],
        ]) {
            await page.evaluate(value => { document.body.className = value; }, scheme);
            for (const selector of ['.button-next', '.tsc-btn', '.themisdb-support-btn-primary']) {
                await page.waitForFunction(({ selector, color }) =>
                    getComputedStyle(document.querySelector(selector)).backgroundColor === color,
                { selector, color });
                assert.equal(await style(selector, 'backgroundColor'), color, scheme + ' styles ' + selector);
            }
            await page.waitForFunction(color =>
                getComputedStyle(document.querySelector('.tpd-edition-card--selected')).borderTopColor === color, color);
            assert.equal(await style('.tpd-edition-card--selected', 'borderTopColor'), color);
        }
    } finally {
        await browser.close();
    }
});

test('product cards expose keyboard selection, features and live purchase state', async () => {
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage({ viewport: { width: 390, height: 900 } });
        await page.goto(new URL('products/', baseURL).href);
        const enterprise = page.locator('.tpd-edition-card[data-edition="enterprise"]');
        await enterprise.waitFor();
        assert.equal(await enterprise.getAttribute('role'), 'button');
        assert.equal(await enterprise.getAttribute('tabindex'), '0');
        assert.ok(await enterprise.locator('.tpd-edition-features li').count() >= 3);
        await enterprise.focus();
        await page.keyboard.press('Enter');
        assert.equal(await enterprise.getAttribute('aria-pressed'), 'true');
        await page.waitForFunction(() =>
            document.querySelector('.tpd-selection-state').textContent.includes('Enterprise'));
        const toggle = page.locator('.tpd-support-toggle');
        await toggle.click();
        assert.equal(await toggle.getAttribute('aria-expanded'), 'true');
        assert.equal(await page.locator('.tpd-support-table').isVisible(), true);
    } finally {
        await browser.close();
    }
});

test('published shop and support use Pulse palette and retain mobile layout', async () => {
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage();
        for (const slug of ['shop/', 'support/']) {
            const response = await page.goto(new URL(slug, baseURL).href);
            assert.equal(response.status(), 200);
            assert.equal(await page.locator('link[href*="assets/css/order-request.css"]').count(), 1);
            const selector = slug === 'shop/' ? '.themisdb-shop-page' : '.themisdb-support-login-wrap';
            await page.locator(selector).first().waitFor({ state: 'attached' });
            const colors = await page.locator(selector).first().evaluate(el => ({
                primary: getComputedStyle(el).getPropertyValue('--themisdb-ui-primary').trim(),
                theme: getComputedStyle(document.body).getPropertyValue('--tv3-accent-primary').trim(),
            }));
            assert.equal(colors.primary, colors.theme);
            assert.ok(colors.primary);
            for (const width of [1440, 390, 320]) {
                await page.setViewportSize({ width, height: 900 });
                assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1), false, slug + ' overflows at ' + width);
            }
        }
    } finally {
        await browser.close();
    }
});
