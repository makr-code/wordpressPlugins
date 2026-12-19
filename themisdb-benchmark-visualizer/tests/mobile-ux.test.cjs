const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

const root = path.resolve(__dirname, '..');

test('benchmark controls stay in flow and touch-sized on mobile', () => {
    const css = fs.readFileSync(path.join(root, 'assets', 'css', 'benchmark-visualizer.css'), 'utf8');
    assert.match(css, /@media \(max-width: 760px\)[\s\S]*?\.themisdb-benchmark-controls\s*{[\s\S]*?position:\s*static/s);
    assert.match(css, /\.themisdb-benchmark-wrapper button[\s\S]*?min-height:\s*44px/);
});

test('benchmark chart follows Pulse theme mode changes', () => {
    const script = fs.readFileSync(path.join(root, 'assets', 'js', 'benchmark-visualizer.js'), 'utf8');
    assert.match(script, /tv3:theme-mode/);
    assert.match(script, /root\.dataset\.bvTheme = mode/);
});
