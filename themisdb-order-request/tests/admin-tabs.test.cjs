const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

test('admin detail tab initialization uses the iterated element instead of callback this', () => {
    const source = fs.readFileSync(path.join(__dirname, '..', 'includes', 'class-admin.php'), 'utf8');

    assert.match(source, /tab\.parentElement\.querySelector\("\.themisdb-detail-tab\.active"\)/);
    assert.match(source, /var tabList = this\.closest\("\.themisdb-detail-tabs"\)/);
    assert.doesNotMatch(source, /this\.parentElement\.querySelector\("\.themisdb-detail-tab\.active"\)/);
});

test('admin tables and bulk controls have a narrow-viewport fallback', () => {
    const css = fs.readFileSync(path.join(__dirname, '..', 'assets', 'css', 'admin.css'), 'utf8');

    assert.match(css, /@media screen and \(max-width: 782px\)/);
    assert.match(css, /\.themisdb-template-grid[\s\S]*?grid-template-columns: minmax\(0, 1fr\)/);
    assert.match(css, /\.themisdb-bulk-action-bar[\s\S]*?flex-wrap: wrap/);
    assert.match(css, /\.themisdb-template-list-scroll[\s\S]*?overflow-x: auto/);
});
