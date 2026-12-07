const { test } = require('node:test');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const path = require('node:path');
const { chromium } = require('playwright');

const baseURL = process.env.WORDPRESS_URL || 'http://localhost/wordpress/';
const pluginURL = new URL('wp-content/plugins/themisdb-support-portal/', baseURL).href;
const fixture = execFileSync(process.env.PHP_BINARY || 'C:\\xampp\\php\\php.exe', [
    path.join(__dirname, 'integration-test.php'),
    process.env.WORDPRESS_BOOTSTRAP || 'C:\\xampp\\htdocs\\wordpress\\wp-load.php',
    '--fixture',
], { encoding: 'utf8' });

async function openFixture(page, html = fixture) {
    page.setDefaultTimeout(5000);
    const url = new URL('support-readonly-fixture/', baseURL).href;
    await page.route(url, route => route.fulfill({
        contentType: 'text/html; charset=utf-8',
        body: '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">' +
            '<link rel="stylesheet" href="' + pluginURL + 'assets/css/support-portal.css">' +
            '<div id="outside" class="tv3-feature-tabs__link">Unrelated theme component</div>' +
            html + '<div id="after">Outside hub</div>' +
            '<script>window.themisdbSupport={ajaxUrl:"' + new URL('wp-admin/admin-ajax.php', baseURL).href +
            '",nonce:"fixture",ownsOrderOverlay:true,strings:{error:"Fixture error",auth_with_license:"Login",verifying:"Checking",file_read_error:"File could not be read"}};</script>' +
            '<script src="' + new URL('wp-includes/js/jquery/jquery.min.js', baseURL).href + '"></script>' +
            '<script src="' + pluginURL + 'assets/js/support-portal.js"></script>',
    }));
    await page.goto(url);
}

test('ticket filters and search are keyboard accessible and show scoped empty state', async () => {
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage();
        const html = '<div class="themisdb-support-ticket-tools">' +
            '<div class="themisdb-support-ticket-status-cards">' +
            '<button data-themisdb-ticket-status="" class="is-active">All</button>' +
            '<button data-themisdb-ticket-status="open">Open</button></div>' +
            '<input id="themisdb-support-ticket-search" type="search"></div>' +
            '<div data-themisdb-ticket-row data-status="open" data-search="tkt-1 alpha issue">Alpha issue</div>' +
            '<div data-themisdb-ticket-row data-status="closed" data-search="tkt-2 beta issue">Beta issue</div>' +
            '<div class="themisdb-support-ticket-filter-empty" hidden></div>';
        await openFixture(page, html);
        const search = page.locator('#themisdb-support-ticket-search');
        await search.fill('alpha');
        assert.equal(await page.locator('[data-themisdb-ticket-row]:visible').count(), 1);
        await page.locator('[data-themisdb-ticket-status="open"]').click();
        await search.fill('missing');
        assert.equal(await page.locator('[data-themisdb-ticket-row]:visible').count(), 0);
        assert.equal(await page.locator('.themisdb-support-ticket-filter-empty').isVisible(), true);
    } finally {
        await browser.close();
    }
});

test('real recovery confirmation requires an explicit download and returns unchanged signed JSON', async () => {
    const render = flag => execFileSync(process.env.PHP_BINARY || 'C:\\xampp\\php\\php.exe', [
        path.join(__dirname, 'recovery.test.php'), flag,
    ], { encoding: 'utf8' });
    const confirmation = render('--confirmation-fixture');
    const downloaded = render('--download-fixture');
    assert.deepEqual(JSON.parse(downloaded), { license_key: 'SYNTHETIC', signature: 'synthetic-signature' });
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage();
        const url = new URL('?synthetic_recovery_confirmation=1', baseURL).href;
        await page.route(url, route => route.fulfill({ contentType: 'text/html; charset=utf-8', body: confirmation }));
        await page.goto(url);
        const form = page.locator('form');
        assert.equal(await form.getAttribute('method'), 'post');
        assert.equal(await form.locator('[name="action"]').inputValue(), 'themisdb_license_recovery');
        assert.match(await form.locator('[name="token"]').inputValue(), /^[a-f0-9]{64}$/);
        assert.ok(await form.locator('[name="_wpnonce"]').inputValue());
        assert.equal(await page.getByRole('button', { name: 'Lizenzdatei jetzt herunterladen' }).count(), 1);
        assert.equal(await page.locator('script,iframe,link,img').count(), 0);
        assert.equal(await page.locator('body').innerText().then(text => text.includes('synthetic-signature')), false);
    } finally {
        await browser.close();
    }
});

test('access recovery is reachable from header and handles responses without real mail', async () => {
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage({ viewport: { width: 320, height: 900 } });
        const requests = [];
        let mode = 'success';
        await page.route('**/admin-ajax.php', route => {
            const data = new URLSearchParams(route.request().postData());
            if (data.get('action') !== 'themisdb_license_recovery_request') return route.abort();
            requests.push(data);
            if (mode === 'network') return route.abort();
            return route.fulfill({ status: mode === 'limited' ? 429 : 200,
                json: mode === 'limited'
                    ? { success: false, data: { message: 'Synthetic: too many requests' } }
                    : { success: true, data: { message: 'Synthetic: if details match, a link will be sent' } } });
        });
        await page.goto(baseURL);
        await page.locator('.site-header [data-themisdb-support-login-open]').click();
        const dialog = page.locator('#themisdb-support-login-dialog');
        const reset = dialog.getByRole('link', { name: 'Passwort vergessen?', exact: true });
        const resetURL = new URL(await reset.getAttribute('href'));
        assert.equal(resetURL.searchParams.get('action'), 'lostpassword');
        assert.equal(resetURL.origin, new URL(baseURL).origin);
        await dialog.locator('summary').getByText('Lizenzdatei verloren?', { exact: true }).click();
        const form = dialog.locator('.themisdb-support-recovery-form');
        assert.equal(await form.count(), 1);
        assert.equal(await page.locator('.themisdb-support-recovery-form').count(), 1);
        await form.locator('[name="email"]').fill('synthetic@example.invalid');
        await form.locator('[name="order_number"]').fill('SYNTHETIC-ONLY');
        const button = form.getByRole('button', { name: 'Wiederherstellungslink anfordern' });
        for (const responseMode of ['success', 'limited', 'network']) {
            mode = responseMode;
            await button.click();
            const message = form.getByRole('status');
            await message.locator('.themisdb-support-notice').waitFor();
            if (mode === 'success') assert.match(await message.innerText(), /if details match/);
            if (mode === 'limited') assert.match(await message.innerText(), /too many requests/);
            if (mode === 'network') assert.equal(await message.locator('.themisdb-support-notice-error').count(), 1);
            await page.waitForFunction(() => !document.querySelector('.themisdb-support-recovery-form button').disabled);
            assert.ok(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth + 1));
        }
        assert.equal(requests.length, 3);
        assert.equal(requests[0].get('email'), 'synthetic@example.invalid');
        assert.equal(requests[0].get('order_number'), 'SYNTHETIC-ONLY');
        assert.ok(requests[0].get('nonce'));
        const contact = dialog.getByRole('link', { name: 'Support kontaktieren' });
        assert.equal(new URL(await contact.getAttribute('href')).pathname, '/wordpress/contact/');
        await page.keyboard.press('Escape');
        await dialog.waitFor({ state: 'hidden' });
        // Inspect WordPress's existing reset page, but do not submit a reset or send mail.
        assert.equal((await page.goto(resetURL.href)).status(), 200);
        assert.equal(await page.locator('#lostpasswordform').count(), 1);
    } finally {
        await browser.close();
    }
});

test('plugin login dialog works without Pulse and restores the inline license form', async () => {
    const loginFixture = execFileSync(process.env.PHP_BINARY || 'C:\\xampp\\php\\php.exe', [
        path.join(__dirname, 'integration-test.php'),
        process.env.WORDPRESS_BOOTSTRAP || 'C:\\xampp\\htdocs\\wordpress\\wp-load.php',
        '--login-fixture',
    ], { encoding: 'utf8' });
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage({ viewport: { width: 320, height: 900 } });
        await openFixture(page, loginFixture);
        const form = page.locator('#themisdb-support-license-form');
        await page.waitForFunction(() => !document.querySelector('[data-themisdb-support-login-template]'));
        assert.equal(await form.count(), 1);
        const originalMarkup = await form.locator('..').evaluate(el => el.parentElement.outerHTML);
        const trigger = page.locator('[data-themisdb-support-login-open]');
        await trigger.click();
        const dialog = page.locator('#themisdb-support-login-dialog');
        await dialog.waitFor({ state: 'visible' });
        assert.equal(await dialog.locator('#themisdb-support-license-form').count(), 1);
        assert.ok(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth + 1));
        assert.equal(await dialog.evaluate(el => getComputedStyle(el).backgroundColor), 'rgb(255, 255, 255)');
        await page.mouse.click(1, 1);
        await dialog.waitFor({ state: 'hidden' });
        assert.equal(await trigger.evaluate(el => el === document.activeElement), true);
        assert.equal(await form.locator('..').evaluate(el => el.parentElement.outerHTML), originalMarkup);
    } finally {
        await browser.close();
    }
});

test('header uses Support login dialog on home, products and support without duplicate forms', async () => {
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage();
        const errors = [];
        const authRequests = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.route('**/admin-ajax.php', route => {
            const data = new URLSearchParams(route.request().postData());
            if (data.get('action') !== 'themisdb_support_license_auth') return route.abort();
            authRequests.push(data);
            return route.fulfill({ json: { success: false, data: { message: 'Synthetic license rejected; no authentication performed' } } });
        });
        for (const slug of ['', 'products/', 'support/']) {
            await page.goto(new URL(slug, baseURL).href);
            const trigger = page.locator('.site-header [data-themisdb-support-login-open]');
            const dialog = page.locator('#themisdb-support-login-dialog');
            assert.equal(await trigger.count(), 1);
            assert.equal(await page.locator('#tv3-login-overlay').count(), 0);
            await page.waitForFunction(() => document.querySelectorAll('#themisdb-support-license-form').length === 1);
            await page.locator('#themisdb-support-license-form').evaluate(el => { window.originalSupportLogin = el; });
            await trigger.click();
            await dialog.waitFor({ state: 'visible' });
            assert.equal(await page.locator('#themisdb-support-license-form').count(), 1);
            assert.equal(await dialog.locator('#themisdb-support-license-form').count(), 1);
            assert.equal(await page.evaluate(() => document.querySelector('#themisdb-support-license-form') === window.originalSupportLogin), true);
            assert.equal(await dialog.evaluate(el => el.contains(document.activeElement)), true);
            for (const width of [1440, 390, 320]) {
                await page.setViewportSize({ width, height: 900 });
                const bounds = await dialog.boundingBox();
                assert.ok(bounds.x >= 0 && bounds.x + bounds.width <= width + 1);
                assert.ok(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth + 1));
            }
            await dialog.locator('#themisdb-support-license-file').setInputFiles({
                name: 'synthetic-only.json', mimeType: 'application/json', buffer: Buffer.from('{"synthetic":true}'),
            });
            await dialog.locator('#themisdb-support-login-btn').click();
            await dialog.getByRole('status').getByText('Synthetic license rejected; no authentication performed').waitFor();
            assert.equal(authRequests.at(-1).get('action'), 'themisdb_support_license_auth');
            assert.equal(await dialog.locator('#themisdb-support-login-btn').isEnabled(), true);
            await page.keyboard.press('Escape');
            await dialog.waitFor({ state: 'hidden' });
            assert.equal(await trigger.evaluate(el => el === document.activeElement), true);
            assert.equal(await page.locator('#themisdb-support-license-form').count(), 1);
            await trigger.click();
            await dialog.locator('[data-themisdb-support-login-close]').click();
            await dialog.waitFor({ state: 'hidden' });
            await page.waitForFunction(() => !document.body.classList.contains('themisdb-support-login-open'));
        }
        assert.equal(authRequests.length, 3);
        assert.deepEqual(errors, []);
    } finally {
        await browser.close();
    }
});

test('standalone nested hub tabs, keyboard, navigation links and order overlay', async () => {
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.route('**/admin-ajax.php', route => route.abort());
        await openFixture(page);
        assert.equal(await page.locator('#after').evaluate(el => !!el.closest('.themisdb-support-hub-wrap')), false);
        assert.equal(await page.locator('#outside').evaluate(el => getComputedStyle(el).borderTopWidth), '0px');
        const outer = page.locator('.themisdb-support-hub-tabs > .themisdb-support-hub-tabs__tabs > [role=tablist]');
        const inner = page.locator('.themisdb-support-hub-dashboard > [role=tablist]');
        await inner.getByRole('tab', { name: 'Profil', exact: true }).click();
        assert.equal(await page.locator('#themisdb-dashboard-panel-profile').isVisible(), true);
        assert.equal(await page.locator('#themisdb-support-hub-panel-overview').isVisible(), true);
        assert.equal(await outer.getByRole('tab', { name: 'Übersicht', exact: true }).getAttribute('aria-selected'), 'true');
        await inner.getByRole('tab', { name: 'Profil', exact: true }).press('ArrowRight');
        assert.equal(await page.locator('#themisdb-dashboard-panel-activity').isVisible(), true);
        await outer.getByRole('tab', { name: 'Support', exact: true }).click();
        assert.equal(await page.locator('#themisdb-support-hub-panel-support').isVisible(), true);
        assert.equal(await page.locator('#themisdb-support-hub-panel-overview').isVisible(), false);
        await page.locator('.themisdb-support-hub-tabs__toolbar a[href="#themisdb-support-hub-tab-orders"]').click();
        assert.equal(await page.locator('#themisdb-support-hub-panel-orders').isVisible(), true);
        const overlay = page.locator('#themisdb-order-overlay');
        assert.equal(await overlay.isVisible(), false);
        const trigger = page.locator('[data-themisdb-open-order-overlay]');
        await trigger.click();
        assert.equal(await overlay.isVisible(), true);
        assert.equal(await overlay.getAttribute('aria-hidden'), 'false');
        assert.equal(await overlay.locator('[role=dialog]').evaluate(el => getComputedStyle(el).backgroundColor), 'rgb(255, 255, 255)');
        await page.keyboard.press('Tab');
        assert.equal(await overlay.locator('button[data-themisdb-close-order-overlay]').evaluate(el => el === document.activeElement), true);
        await page.keyboard.press('Escape');
        assert.equal(await overlay.isVisible(), false);
        assert.equal(await trigger.evaluate(el => el === document.activeElement), true);
        await outer.getByRole('tab', { name: 'Übersicht', exact: true }).click();
        await inner.getByRole('tab', { name: 'Zugriff', exact: true }).click();
        await page.locator('#themisdb-dashboard-panel-access a[href="#themisdb-support-hub-tab-support"]').click();
        assert.equal(await page.locator('#themisdb-support-hub-panel-support').isVisible(), true);
        for (const width of [1440, 390, 320]) {
            await page.setViewportSize({ width, height: 900 });
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1), false);
        }
        assert.deepEqual(errors, []);
    } finally { await browser.close(); }
});

test('license file read failures show feedback and release the submit button', async () => {
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage();
        let requests = 0;
        await page.route('**/admin-ajax.php', route => { requests++; return route.abort(); });
        await page.addInitScript(() => {
            window.FileReader = class extends EventTarget {
                readAsText() { if (this.onerror) this.onerror(new Event('error')); }
            };
        });
        await openFixture(page);
        await page.locator('.themisdb-support-hub-dashboard > [role=tablist]').getByRole('tab', { name: 'Zugriff', exact: true }).click();
        await page.locator('#themisdb-support-license-file').setInputFiles({
            name: 'synthetic.json', mimeType: 'application/json', buffer: Buffer.from('{}'),
        });
        await page.locator('#themisdb-support-login-btn').click();
        assert.match(await page.locator('#themisdb-support-login-messages').innerText(), /File could not be read/);
        assert.equal(await page.locator('#themisdb-support-login-btn').isEnabled(), true);
        assert.equal(requests, 0);
    } finally { await browser.close(); }
});

test('real support page renders a single portal with icons and no horizontal overflow', async () => {
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.goto(new URL('support/', baseURL).href);
        assert.equal(await page.locator('main .themisdb-support-hub-wrap').count(), 1);
        assert.equal(await page.locator('main #themisdb-support-hub-panel-overview').count(), 1);
        assert.equal(await page.locator('#themisdb-support-license-form').count(), 1);
        assert.ok(await page.locator('link[href*="dashicons"]').count());
        assert.equal(await page.evaluate(() => window.themisdbSupport.ownsOrderOverlay), '1');
        assert.equal(await page.evaluate(() => typeof window.themisdbSupport.strings.file_read_error), 'string');
        for (const width of [1440, 390, 320]) {
            await page.setViewportSize({ width, height: 900 });
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1), false);
        }
        assert.deepEqual(errors, []);
    } finally { await browser.close(); }
});
