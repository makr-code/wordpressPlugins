const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

test('plugin presentation uses shared Pulse form tokens without owning behavior', () => {
    const themeRoot = path.join(__dirname, '..');
    const css = fs.readFileSync(path.join(themeRoot, 'assets', 'css', 'plugin-integrations.css'), 'utf8');
    const functions = fs.readFileSync(path.join(themeRoot, 'functions.php'), 'utf8');

    for (const selector of [
        '.themisdb-support-hub-wrap .themisdb-support-tabs__panel',
        '.themisdb-order-flow .order-content',
        '.themisdb-product-detail .tpd-edition-card',
        '.themisdb-feature-wrapper .matrix-table',
        'body .themisdb-graph-v2-shell',
        'body .themisdb-checkout-dialog',
        '.themisdb-shopping-cart .tsc-table',
        '.ppp-player',
        '.themisdb-briefings',
    ]) {
        assert.ok(css.includes(selector), `${selector} must remain theme-integrated`);
    }

    assert.match(css, /--tv3-shape-lg:/);
    assert.match(css, /prefers-reduced-motion/);
    assert.match(functions, /themisdb-pulse-plugin-integrations/);
    assert.match(functions, /themisdb_v3_integrate_contact_briefings/);
});
