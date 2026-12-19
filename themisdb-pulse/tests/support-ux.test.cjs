const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

const repo = path.resolve(__dirname, '..', '..');

test('Pulse suppresses Support Portal breadcrumbs at the presentation boundary', () => {
    const theme = fs.readFileSync(path.join(repo, 'themisdb-pulse', 'functions.php'), 'utf8');
    const plugin = fs.readFileSync(
        path.join(repo, 'themisdb-support-portal', 'includes', 'class-shortcodes.php'),
        'utf8'
    );

    assert.match(theme, /themisdb_support_hub_show_breadcrumbs.*__return_false/s);
    assert.match(plugin, /apply_filters\(\s*'themisdb_support_hub_show_breadcrumbs'/);
});
