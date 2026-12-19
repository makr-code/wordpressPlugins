const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const root = path.resolve(__dirname, '..');
const plugin = fs.readFileSync(path.join(root, 'themisdb-formula-renderer.php'), 'utf8');

test('formula renderer uses only local KaTeX assets', () => {
    assert.doesNotMatch(plugin, /cdn\.jsdelivr|cdnjs\.cloudflare/);
    assert.match(plugin, /assets\/vendor\/katex\/katex\.min\.css/);
    assert.match(plugin, /assets\/vendor\/katex\/katex\.min\.js/);
    assert.match(plugin, /assets\/vendor\/katex\/contrib\/auto-render\.min\.js/);
    assert.equal(fs.existsSync(path.join(root, 'assets', 'vendor', 'katex', 'fonts')), true);
});

test('formula preload and CDN tag filters are removed', () => {
    assert.doesNotMatch(plugin, /themisdb_formula_add_preload/);
    assert.doesNotMatch(plugin, /crossorigin_scripts|crossorigin_styles/);
});
