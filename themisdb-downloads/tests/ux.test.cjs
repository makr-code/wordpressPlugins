const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

const root = path.resolve(__dirname, '..');

test('download notices expose status and primary controls meet touch target size', () => {
    const shortcode = fs.readFileSync(path.join(root, 'includes', 'class-shortcodes.php'), 'utf8');
    const css = fs.readFileSync(path.join(root, 'assets', 'css', 'style.css'), 'utf8');

    for (const text of ['Keine Releases gefunden.', 'README nicht verfügbar.', 'CHANGELOG nicht verfügbar.']) {
        const position = shortcode.indexOf(text);
        assert.notEqual(position, -1, text);
        assert.match(shortcode.slice(Math.max(0, position - 160), position), /role="status"/, text);
    }
    assert.match(css, /\.copy-hash-button[\s\S]*?min-height:\s*44px/);
    assert.match(css, /\.release-checksums summary[\s\S]*?min-height:\s*44px/);
});

test('Mermaid diagram assets are bundled locally', () => {
    const plugin = fs.readFileSync(path.resolve(__dirname, '..', 'themisdb-downloads.php'), 'utf8');
    assert.match(plugin, /assets\/vendor\/mermaid\.min\.js/);
    assert.doesNotMatch(plugin, /cdn\.jsdelivr|cdnjs\.cloudflare/);
    assert.equal(
        fs.existsSync(path.resolve(__dirname, '..', 'assets', 'vendor', 'mermaid.min.js')),
        true
    );
});
