const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

const root = path.resolve(__dirname, '..');

test('feature matrix avoids duplicate filters and announces visible result count', () => {
    const template = fs.readFileSync(path.join(root, 'templates', 'matrix.php'), 'utf8');
    const script = fs.readFileSync(path.join(root, 'assets', 'js', 'feature-matrix.js'), 'utf8');

    assert.match(template, /\$show_filters = !empty\(\$atts\['filterable'\]\)/);
    assert.match(template, /id="fm-results-count"/);
    assert.match(template, /<div id="fm-loading"[^>]+ hidden/);
    assert.match(script, /updateResultsCount/);
    assert.match(script, /data-category[\s\S]*currentCategory|currentCategory[\s\S]*data-category/);
});

test('mobile feature cards become a single readable column', () => {
    const css = fs.readFileSync(path.join(root, 'assets', 'css', 'feature-matrix.css'), 'utf8');
    assert.match(css, /@media \(max-width: 480px\)[\s\S]*?\.feature-card-databases\s*{\s*grid-template-columns:\s*1fr/s);
    assert.match(css, /min-height:\s*44px/);
});

test('WebGPU capability landscape is progressive and table-backed', () => {
    const template = fs.readFileSync(path.join(root, 'templates', 'matrix.php'), 'utf8');
    const script = fs.readFileSync(path.join(root, 'assets', 'js', 'feature-matrix-webgpu.js'), 'utf8');
    const matrix = fs.readFileSync(path.join(root, 'assets', 'js', 'feature-matrix.js'), 'utf8');
    const main = fs.readFileSync(path.join(root, 'themisdb-feature-matrix.php'), 'utf8');

    assert.match(template, /data-fm-webgpu-panel hidden/);
    assert.match(template, /id="fm-webgpu-canvas"/);
    assert.match(template, /id="fm-matrix-table"/);
    assert.match(script, /navigator\.gpu\.requestAdapter/);
    assert.match(script, /createRenderPipeline/);
    assert.match(script, /themisdb:feature-data/);
    assert.match(template, /role="application"/);
    assert.match(script, /event\.key === 'ArrowRight'/);
    assert.match(script, /selectNode\(nodes\.length - 1\)/);
    assert.match(matrix, /'ascending' : 'descending'/);
    assert.match(matrix, /Nativ verfügbar/);
    assert.match(main, /'themisdb-fm-webgpu'/);
    assert.match(main, /array\('themisdb-fm-script'\)/);
});
