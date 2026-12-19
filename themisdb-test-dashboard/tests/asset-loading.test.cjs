const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const root = path.resolve(__dirname, '..');
const plugin = fs.readFileSync(path.join(root, 'themisdb-test-dashboard.php'), 'utf8');

test('dashboard assets load only on pages containing its shortcode', () => {
    assert.match(plugin, /has_shortcode\(\$post->post_content, 'themisdb_test_dashboard'\)/);
    assert.match(plugin, /if \(!is_a\(\$post, 'WP_Post'\) \|\| !has_shortcode/);
});

test('dashboard bundles Chart.js locally and has no CDN script dependency', () => {
    assert.doesNotMatch(plugin, /cdn\.jsdelivr|cdnjs\.cloudflare/);
    assert.match(plugin, /assets\/vendor\/chart\.umd\.min\.js/);
    assert.match(plugin, /array\('jquery', 'themisdb-test-dashboard-chartjs'\)/);
    assert.equal(
        fs.existsSync(path.join(root, 'assets', 'vendor', 'chart.umd.min.js')),
        true
    );
});
