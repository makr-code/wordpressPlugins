const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const root = path.resolve(__dirname, '..');
const sources = [
    'includes/class-themisdb-plugin-updater.php',
    'includes/class-themisdb-theme-updater.php',
].map((file) => fs.readFileSync(path.join(root, file), 'utf8'));

test('all shared updater fetches use WordPress safe HTTP requests', () => {
    for (const source of sources) {
        assert.doesNotMatch(source, /\bwp_remote_get\s*\(/);
        assert.match(source, /wp_safe_remote_get\s*\(/);
        assert.match(source, /'reject_unsafe_urls'\s*=>\s*true/);
        assert.match(source, /'redirection'\s*=>\s*3/);
        assert.match(source, /'limit_response_size'\s*=>/);
    }
});
