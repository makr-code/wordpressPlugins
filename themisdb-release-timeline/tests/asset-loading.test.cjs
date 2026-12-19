const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const root = path.resolve(__dirname, '..');
const plugin = fs.readFileSync(path.join(root, 'themisdb-release-timeline.php'), 'utf8');

test('release timeline loads Mermaid only from its local bundle', () => {
    assert.match(plugin, /assets\/vendor\/mermaid\.min\.js/);
    assert.doesNotMatch(plugin, /cdn\.jsdelivr|cdnjs\.cloudflare/);
    assert.equal(fs.existsSync(path.join(root, 'assets', 'vendor', 'mermaid.min.js')), true);
});
