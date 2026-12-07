const assert = require('node:assert/strict');
const path = require('node:path');
const fs = require('node:fs/promises');
const { execFileSync } = require('node:child_process');
const { test } = require('node:test');
const { chromium } = require('playwright');

const project = process.env.THEMISDB_E2E_PROJECT || '';
const port = process.env.THEMISDB_E2E_PORT || '18888';
const compose = path.join(__dirname, 'compose.yml');

function inspect(command, orderId) {
    const args = ['compose', '-p', project, '-f', compose, 'run', '--rm', '--no-deps', '-T',
        'cli', 'wp', 'eval-file', '/fixtures/inspect.php', command];
    if (orderId) args.push(String(orderId));
    const output = execFileSync('docker', args, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });
    return JSON.parse(output.trim());
}

test('isolated customer journey: cart, order, payment verification and support ticket', async () => {
    assert.match(project, /^themisdb-e2e-[a-z0-9-]+$/, 'Set the dedicated Compose project name');
    assert.match(port, /^\d{2,5}$/);
    const base = `http://127.0.0.1:${port}/`;
    const identity = inspect('identity');
    if (process.env.THEMISDB_E2E_ALL_PLUGINS === '1') {
        const queryPolicy = inspect('query-policy');
        assert.equal(queryPolicy.available, true);
        assert.equal(queryPolicy.select, false);
        assert.equal(queryPolicy.match, false);
        assert.equal(queryPolicy.commented_delete, true);
        assert.equal(queryPolicy.cte_update, true);
        assert.equal(queryPolicy.multi_statement, true);
        assert.equal(queryPolicy.call, true);
        const galleryPolicy = inspect('gallery-policy');
        assert.equal(galleryPolicy.available, true);
        assert.equal(galleryPolicy.blocked, true);
        assert.equal(galleryPolicy.first_use, true);
        assert.equal(galleryPolicy.second_use_rejected, true);
    }
    const browser = await chromium.launch();
    try {
        const context = await browser.newContext({ viewport: { width: 390, height: 900 } });
        const page = await context.newPage();
        const response = await page.request.get(`${base}wp-admin/admin-ajax.php?action=themisdb_e2e_identity`);
        const remote = await response.json();
        assert.equal(remote.data.marker, identity.marker, 'Browser must target the same isolated database as the fixture');

        for (const width of [320, 390, 1440]) {
            await page.setViewportSize({ width, height: 900 });
            for (const route of ['', 'support/', 'products/']) {
                assert.equal((await page.goto(`${base}${route}`)).status(), 200);
                assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), true,
                    `${route || 'home'} overflows at ${width}px`);
            }
        }
        await page.setViewportSize({ width: 390, height: 900 });
        await page.goto(base);
        const cartButton = page.locator('.site-header [data-themisdb-open-cart]');
        await cartButton.click();
        await page.keyboard.press('Escape');
        await page.locator('#themisdb-checkout-dialog').waitFor({ state: 'hidden' });
        assert.equal(await cartButton.evaluate(element => document.activeElement === element), true);

        await page.goto(`${base}products/`);
        if (process.env.THEMISDB_E2E_ALL_PLUGINS === '1') {
            const feedback = JSON.parse(await page.locator('[data-aqm]').first().getAttribute('data-aqm'));
            const vote = value => page.evaluate(async ({ config, value }) => {
                const response = await fetch(config.restUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-AQM-Nonce': config.nonce },
                    body: JSON.stringify({ post_id: config.postId, quality: value }),
                });
                return { status: response.status, body: await response.json() };
            }, { config: feedback, value });
            const firstVote = await vote(90);
            assert.equal(firstVote.status, 200, JSON.stringify(firstVote));
            const correctedVote = await vote(60);
            assert.equal(correctedVote.status, 200, JSON.stringify(correctedVote));
            assert.equal(inspect('quality-count', feedback.postId).count, 1,
                'Correcting feedback does not create a second vote');
            const noNonce = await page.evaluate(async config => {
                const response = await fetch(config.restUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ post_id: config.postId, quality: 80 }),
                });
                return response.status;
            }, feedback);
            assert.equal(noNonce, 401, 'Quality feedback requires its post-scoped nonce');

            const engagement = await page.evaluate(async () => {
                const submit = async () => {
                    const response = await fetch(window.tdetConfig.restUrl, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-WP-Nonce': window.tdetConfig.nonce,
                            'X-TDET-Visitor': window.tdetConfig.visitorToken,
                        },
                        body: JSON.stringify({
                            post_id: window.tdetConfig.postId,
                            event: 'podcast_complete',
                        }),
                    });
                    return response.json();
                };
                return [await submit(), await submit()];
            });
            assert.equal(engagement[0].ok, true, JSON.stringify(engagement));
            assert.equal(engagement[0].duplicate, undefined);
            assert.equal(engagement[1].duplicate, true,
                'Engagement events are deduplicated for visitor, post and event');
        }
        await page.locator('.tpd-edition-card[data-edition="enterprise"]').click();
        await page.locator('.tpd-order-btn').click();
        await page.locator('#themisdb-checkout-dialog[open]').waitFor();
        const frame = page.frameLocator('#themisdb-checkout-dialog iframe');
        const cart = frame.locator('.themisdb-shopping-cart');
        await cart.waitFor();
        const orderId = Number(await cart.getAttribute('data-order-id'));
        assert.ok(orderId > 0);
        assert.match(await cart.innerText(), /Enterprise/);
        await frame.getByRole('link', { name: /kasse|checkout/i }).click();

        const fields = {
            customer_name: 'E2E Customer',
            customer_email: 'customer@example.invalid',
            billing_name: 'E2E Customer',
            billing_address_line1: 'Teststrasse 1',
            billing_postal_code: '10115',
            billing_city: 'Berlin',
            billing_country: 'DE',
        };
        for (const [name, value] of Object.entries(fields)) await frame.locator(`#${name}`).fill(value);
        for (const name of ['legal_terms_accepted', 'legal_privacy_accepted', 'legal_withdrawal_acknowledged', 'legal_withdrawal_waiver']) {
            await frame.locator(`#${name}`).check();
        }
        await frame.locator('.order-step-content[data-step="4"] .button-next').click();
        await frame.locator('.order-step-content[data-step="5"] .button-submit').waitFor({ state: 'visible' });
        const submission = page.waitForResponse(r => r.url().includes('admin-ajax.php') &&
            r.request().postData()?.includes('action=themisdb_submit_order'));
        await frame.locator('.button-submit').click();
        const submitted = await (await submission).json();
        assert.equal(submitted.success, true, JSON.stringify(submitted));

        const pending = inspect('order', orderId);
        assert.equal(pending.order_status, 'pending');
        assert.equal(pending.payment_status, 'pending');
        assert.equal(pending.license_status, 'pending');
        assert.equal(pending.payment_method, 'bank_transfer');
        assert.equal(Number(pending.amount), 5000);
        assert.ok(pending.mail_count >= 2);

        const documents = inspect('documents', orderId);
        for (const [subject, number] of [
            ['Ihre Bestellung', documents.order_number],
            ['Rechnung fuer Bestellung', documents.invoice_number],
            ['Ihr Vertrag', documents.contract_number],
        ]) {
            const matches = documents.messages.filter(mail => mail.subject.includes(subject));
            assert.equal(matches.length, 1, `Expected one ${subject} email`);
            const mail = matches[0];
            assert.equal(mail.to, fields.customer_email);
            assert.match(mail.message, /E2E Customer/);
            assert.ok(mail.message.includes(number), `${subject}: document number missing from email`);
            assert.equal(mail.e2e_attachments.length, 1, `${subject}: expected one attachment`);
            const pdf = Buffer.from(mail.e2e_attachments[0], 'base64').toString('latin1');
            assert.ok(pdf.startsWith('%PDF-') && pdf.endsWith('%%EOF'), `${subject}: invalid PDF envelope`);
            assert.ok(pdf.includes(number), `${subject}: document number missing from PDF`);
            assert.ok(pdf.includes('E2E Customer'), `${subject}: customer missing from PDF`);
            if (subject === 'Rechnung fuer Bestellung') {
                assert.ok(pdf.includes(documents.order_number), 'Invoice PDF must identify the order');
                assert.ok(pdf.includes('5.000,00'), 'Invoice PDF must contain the order total');
            }
            if (subject === 'Ihr Vertrag') {
                assert.ok(pdf.includes('Unterschrift Auftraggeber'), 'Contract PDF must include its final signature section');
            }
        }

        await page.goto(`${base}support/`);
        const contactIgnored = await page.evaluate(async () => {
            const data = new URLSearchParams({
                action: 'themisdb_contact',
                nonce: window.themisdbSupport.contactNonce,
                behoerde: 'Synthetic Authority',
                email: 'contact@example.invalid',
                website: 'https://honeypot.invalid/',
            });
            return (await fetch(window.themisdbSupport.ajaxUrl, { method: 'POST', body: data })).json();
        });
        assert.equal(contactIgnored.success, true);
        assert.equal(contactIgnored.data.code, 'ignored_honeypot',
            'Support plugin owns the public contact endpoint');
        const submitContact = () => page.evaluate(async () => {
            const data = new URLSearchParams({
                action: 'themisdb_contact',
                nonce: window.themisdbSupport.contactNonce,
                behoerde: 'Synthetic Authority',
                email: 'contact@example.invalid',
                website: '',
            });
            return (await fetch(window.themisdbSupport.ajaxUrl, { method: 'POST', body: data })).json();
        });
        const contactCreated = await submitContact();
        assert.equal(contactCreated.success, true, JSON.stringify(contactCreated));
        assert.equal(contactCreated.data.code, 'ticket_created');
        assert.ok(contactCreated.data.ticket_id > 0);
        assert.equal((await submitContact()).success, false, 'Support plugin enforces contact rate limiting');
        const guestTicket = await page.evaluate(async () => {
            const data = new URLSearchParams({
                action: 'themisdb_support_new_ticket',
                nonce: window.themisdbSupport.nonce,
                subject: 'Unauthenticated synthetic ticket',
                message: 'Must not be created',
            });
            const response = await fetch(window.themisdbSupport.ajaxUrl, { method: 'POST', body: data });
            return response.json();
        });
        assert.equal(guestTicket.success, false, 'Guests cannot create support tickets');
        await page.locator('[data-themisdb-support-login-open]').first().click();
        const licenseInput = page.locator('#themisdb-support-license-file');
        const upload = license => licenseInput.setInputFiles({
            name: 'license.json', mimeType: 'application/json',
            buffer: Buffer.from(JSON.stringify(license)),
        });
        const loginResponse = () => page.waitForResponse(r => r.url().includes('admin-ajax.php') &&
            r.request().postData()?.includes('action=themisdb_support_license_auth'));
        await upload(pending.license_file);
        const denied = loginResponse();
        await page.locator('#themisdb-support-login-btn').click();
        assert.equal((await (await denied).json()).success, false, 'Pending licenses cannot log in');

        const verified = inspect('verify', orderId);
        assert.equal(verified.order_status, 'active');
        assert.equal(verified.payment_status, 'verified');
        assert.equal(verified.license_status, 'active');
        assert.ok(verified.license_file);
        const licenseMail = inspect('license-mail', orderId);
        assert.equal(licenseMail.to, fields.customer_email);
        assert.ok(licenseMail.message.includes(verified.license_file.license_key));
        assert.equal(licenseMail.e2e_attachments.length, 1);
        assert.deepEqual(JSON.parse(Buffer.from(licenseMail.e2e_attachments[0], 'base64').toString('utf8')), verified.license_file);
        const repeated = inspect('verify-again', orderId);
        assert.equal(repeated.payment_status, 'verified');
        assert.equal(repeated.license_status, 'active');
        assert.deepEqual(repeated.license_file, verified.license_file);
        assert.equal(repeated.mail_count, verified.mail_count, 'Repeated confirmation must not send another license email');

        await page.locator('.themisdb-support-recovery summary').click();
        const recovery = page.locator('.themisdb-support-recovery-form');
        const recoveryMailCount = inspect('order', orderId).mail_count;
        const requestRecovery = (email, orderNumber) => page.evaluate(async ({ email, orderNumber }) => {
            const body = new URLSearchParams({
                action: 'themisdb_license_recovery_request',
                nonce: window.themisdbSupport.nonce,
                email,
                order_number: orderNumber,
            });
            return (await fetch(window.themisdbSupport.ajaxUrl, { method: 'POST', body })).json();
        }, { email, orderNumber });
        const wrongEmail = await requestRecovery('intruder@example.invalid', submitted.data.order_number);
        const wrongOrder = await requestRecovery('customer@example.invalid', 'ORD-UNKNOWN-SYNTHETIC');
        assert.equal(wrongEmail.success, true);
        assert.equal(wrongOrder.success, true);
        assert.deepEqual(wrongEmail.data, wrongOrder.data, 'Unknown recovery inputs use the same public response');
        assert.equal(inspect('order', orderId).mail_count, recoveryMailCount,
            'Unknown recovery inputs do not send a message');
        await recovery.locator('[name="email"]').fill('customer@example.invalid');
        await recovery.locator('[name="order_number"]').fill(submitted.data.order_number);
        const recoveryRequest = page.waitForResponse(r => r.url().includes('admin-ajax.php') &&
            r.request().postData()?.includes('action=themisdb_license_recovery_request'));
        await recovery.locator('button[type="submit"]').click();
        assert.equal((await (await recoveryRequest).json()).success, true);
        const recoveryUrl = inspect('recovery', orderId).url;
        const recoveryPage = await page.context().newPage();
        assert.equal((await recoveryPage.goto(recoveryUrl)).status(), 200);
        assert.equal((await recoveryPage.reload()).status(), 200, 'Opening the link does not consume it');
        const downloadPromise = recoveryPage.waitForEvent('download');
        await recoveryPage.getByRole('button', { name: /herunterladen/i }).click();
        const download = await downloadPromise;
        const recovered = JSON.parse(await fs.readFile(await download.path(), 'utf8'));
        assert.equal(recovered.license_key, verified.license_file.license_key);
        assert.equal((await page.request.get(recoveryUrl)).status(), 400, 'A used link cannot be reused');
        await recoveryPage.close();

        await upload(verified.license_file);
        const login = loginResponse();
        await page.locator('#themisdb-support-login-btn').click();
        const loggedIn = await (await login).json();
        assert.equal(loggedIn.success, true, JSON.stringify(loggedIn));
        await page.locator('#themisdb-support-hub-tab-support').click();
        await page.locator('#themisdb-support-toggle-form').click();
        await page.locator('#themisdb-ticket-subject').fill('E2E synthetic support ticket');
        await page.locator('#themisdb-ticket-message').fill('Synthetic test message.');
        const ticket = page.waitForResponse(r => r.url().includes('admin-ajax.php') &&
            r.request().postData()?.includes('action=themisdb_support_new_ticket'));
        await page.locator('#themisdb-submit-ticket').click();
        const created = await (await ticket).json();
        assert.equal(created.success, true, JSON.stringify(created));
        assert.ok(created.data.ticket_id);
        assert.equal(inspect('ticket', created.data.ticket_id).ticket_number, created.data.ticket_number);

        const secondContext = await browser.newContext();
        const secondPage = await secondContext.newPage();
        await secondPage.goto(`${base}products/`);
        await secondPage.locator('.tpd-edition-card[data-edition="enterprise"]').click();
        await secondPage.locator('.tpd-order-btn').click();
        const secondFrame = secondPage.frameLocator('#themisdb-checkout-dialog iframe');
        const secondCart = secondFrame.locator('.themisdb-shopping-cart');
        await secondCart.waitFor();
        const secondOrderId = Number(await secondCart.getAttribute('data-order-id'));
        assert.ok(secondOrderId > 0 && secondOrderId !== orderId);
        await secondFrame.getByRole('link', { name: /kasse|checkout/i }).click();
        for (const [name, value] of Object.entries({
            ...fields, customer_name: 'E2E Customer B', customer_email: 'customer-b@example.invalid',
            billing_name: 'E2E Customer B',
        })) await secondFrame.locator(`#${name}`).fill(value);
        for (const name of ['legal_terms_accepted', 'legal_privacy_accepted', 'legal_withdrawal_acknowledged', 'legal_withdrawal_waiver']) {
            await secondFrame.locator(`#${name}`).check();
        }
        await secondFrame.locator('.order-step-content[data-step="4"] .button-next').click();
        const secondSubmission = secondPage.waitForResponse(r => r.url().includes('admin-ajax.php') &&
            r.request().postData()?.includes('action=themisdb_submit_order'));
        await secondFrame.locator('.order-step-content[data-step="5"] .button-submit').click();
        assert.equal((await (await secondSubmission).json()).success, true);
        const secondPending = inspect('order', secondOrderId);
        assert.equal(inspect('customer-session-mode').mode, 'customer_session');

        const sessionA = await browser.newContext();
        const sessionB = await browser.newContext();
        const pageA = await sessionA.newPage();
        const pageB = await sessionB.newPage();
        await Promise.all([pageA.goto(`${base}support/`), pageB.goto(`${base}support/`)]);
        const ajax = (target, action, values) => target.evaluate(async ({ action, values }) => {
            const body = new URLSearchParams({ action, nonce: window.themisdbSupport.nonce, ...values });
            return (await fetch(window.themisdbSupport.ajaxUrl, { method: 'POST', body })).json();
        }, { action, values });
        const sessionLogin = (target, license) => ajax(target, 'themisdb_support_license_auth', {
            license_file_content: JSON.stringify(license),
        });
        assert.equal((await sessionLogin(pageB, secondPending.license_file)).success, false,
            'Customer sessions reject a pending license');
        const secondVerified = inspect('verify', secondOrderId);
        const forged = { ...verified.license_file, customer_email: 'customer-b@example.invalid' };
        assert.equal((await sessionLogin(pageB, forged)).success, false,
            'Customer sessions reject a license with a changed customer email');
        assert.equal((await sessionLogin(pageA, verified.license_file)).success, true);
        assert.equal((await sessionLogin(pageB, secondVerified.license_file)).success, true);
        assert.equal((await sessionA.cookies()).some(cookie =>
            cookie.name === 'themisdb_support_customer_session' && cookie.httpOnly), true,
        'Customer A receives the HTTP-only customer session cookie');
        assert.equal((await sessionB.cookies()).some(cookie =>
            cookie.name === 'themisdb_support_customer_session' && cookie.httpOnly), true,
        'Customer B receives the HTTP-only customer session cookie');
        await pageA.reload();
        await pageB.reload();
        const sessionState = await pageA.evaluate(async () => (
            await fetch(`${window.location.origin}/wp-admin/admin-ajax.php?action=themisdb_e2e_session`)
        ).json());
        assert.equal(sessionState.data.authenticated, true, JSON.stringify(sessionState));
        const sessionTicket = await ajax(pageA, 'themisdb_support_new_ticket', {
            subject: 'E2E session customer A ticket', message: 'Private synthetic message.',
        });
        assert.equal(sessionTicket.success, true, JSON.stringify(sessionTicket));
        const ticketId = sessionTicket.data.ticket_id;
        const ownTicket = await ajax(pageA, 'themisdb_support_get_ticket', { ticket_id: ticketId });
        const foreignTicket = await ajax(pageB, 'themisdb_support_get_ticket', { ticket_id: ticketId });
        assert.equal(ownTicket.success, true, 'Customer A can read its own ticket');
        assert.equal(foreignTicket.success, false, 'Customer B cannot read customer A ticket');
        assert.match(ownTicket.data.html, /themisdb-support-ticket-reply-form/,
            'Open tickets expose the customer reply form');
        const ownReply = await ajax(pageA, 'themisdb_support_ticket_reply', {
            ticket_id: ticketId,
            message: 'Private synthetic follow-up from customer A.',
        });
        const foreignReply = await ajax(pageB, 'themisdb_support_ticket_reply', {
            ticket_id: ticketId,
            message: 'Forbidden cross-customer reply.',
        });
        assert.equal(ownReply.success, true, JSON.stringify(ownReply));
        assert.equal(foreignReply.success, false, 'Customer B cannot reply to customer A ticket');
        const repliedTicket = await ajax(pageA, 'themisdb_support_get_ticket', { ticket_id: ticketId });
        assert.match(repliedTicket.data.html, /Private synthetic follow-up from customer A\./);
        await Promise.all([pageA.reload(), pageB.reload()]);
        assert.match(await pageA.locator('#themisdb-support-ticket-list-section').innerText(), /E2E session customer A ticket/);
        assert.doesNotMatch(await pageB.locator('#themisdb-support-ticket-list-section').innerText(), /E2E session customer A ticket/);
        const lifecycleNonce = await pageA.evaluate(() => {
            const source = Array.from(document.scripts, script => script.textContent || '').join('\n');
            const match = source.match(/var lcNonce = (\"(?:[^\"\\\\]|\\\\.)*\");/);
            return match ? JSON.parse(match[1]) : '';
        });
        assert.ok(lifecycleNonce, 'Lifecycle nonce is rendered for the authenticated customer');
        const lifecycleAjax = (target, action, values) => target.evaluate(async ({ action, values, nonce }) => {
            const body = new URLSearchParams({ action, nonce, ...values });
            return (await fetch(window.themisdbSupport.ajaxUrl, { method: 'POST', body })).json();
        }, { action, values, nonce: lifecycleNonce });
        const lifecycleRequest = await lifecycleAjax(pageA, 'themisdb_lifecycle_request', {
            request_type: 'change',
            reason: 'Synthetic E2E capacity change.',
            max_nodes: '12',
        });
        assert.equal(lifecycleRequest.success, true, JSON.stringify(lifecycleRequest));
        assert.ok(lifecycleRequest.data.request_id > 0);
        const ownLifecycle = await lifecycleAjax(pageA, 'themisdb_lifecycle_list', {});
        const foreignLifecycle = await lifecycleAjax(pageB, 'themisdb_lifecycle_list', {});
        assert.equal(ownLifecycle.success, true);
        assert.equal(ownLifecycle.data.requests.length, 1, 'Customer A sees its lifecycle request');
        assert.equal(Number(ownLifecycle.data.requests[0].id), lifecycleRequest.data.request_id);
        assert.equal(foreignLifecycle.success, true);
        assert.equal(foreignLifecycle.data.requests.length, 0, 'Customer B does not see customer A lifecycle requests');
        assert.equal(inspect('close-session-ticket', ticketId).status, 'closed');
        const closedTicket = await ajax(pageA, 'themisdb_support_get_ticket', { ticket_id: ticketId });
        assert.equal(closedTicket.success, true);
        assert.doesNotMatch(closedTicket.data.html, /themisdb-support-ticket-reply-form/,
            'Closed tickets do not render a reply form');
        assert.equal((await ajax(pageA, 'themisdb_support_ticket_reply', {
            ticket_id: ticketId,
            message: 'Must not be accepted for a closed ticket.',
        })).success, false, 'The server rejects replies to closed tickets');
        assert.equal((await ajax(pageB, 'themisdb_support_logout', {})).success, true);
        assert.equal((await sessionB.cookies()).some(cookie =>
            cookie.name === 'themisdb_support_customer_session'), false,
        'Logout clears the HTTP-only customer session cookie');
        assert.equal((await ajax(pageB, 'themisdb_support_get_ticket', { ticket_id: ticketId })).success, false,
            'A logged-out customer session cannot read tickets');
        assert.equal(inspect('suspend', orderId).status, 'suspended');
        assert.equal((await ajax(pageA, 'themisdb_support_get_ticket', { ticket_id: ticketId })).success, false,
            'Suspension revokes access in an existing customer session');
        assert.equal((await sessionLogin(pageA, verified.license_file)).success, false,
            'Suspended licenses cannot start new customer sessions');
    } finally {
        await browser.close();
    }
});
