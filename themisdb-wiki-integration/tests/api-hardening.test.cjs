const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const root = path.resolve(__dirname, '..');
const plugin = fs.readFileSync(path.join(root, 'themisdb-wiki-integration.php'), 'utf8');
const search = fs.readFileSync(path.join(root, 'includes', 'class-search.php'), 'utf8');

test('Wikipedia preview uses safe bounded remote requests', () => {
    assert.match(plugin, /wp_safe_remote_get\(\$url/);
    assert.match(plugin, /'reject_unsafe_urls'\s*=>\s*true/);
    assert.match(plugin, /'limit_response_size'\s*=>\s*1024 \* 1024/);
    assert.match(plugin, /'redirection'\s*=>\s*3/);
});

test('public wiki search input is bounded', () => {
    assert.match(search, /strlen\(\$query\) > 200/);
});
