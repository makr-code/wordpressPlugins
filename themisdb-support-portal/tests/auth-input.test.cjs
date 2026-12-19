const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const root = path.resolve(__dirname, '..');
const auth = fs.readFileSync(path.join(root, 'includes', 'class-license-auth.php'), 'utf8');
const shortcodes = fs.readFileSync(path.join(root, 'includes', 'class-shortcodes.php'), 'utf8');

test('support license authentication is throttled and payload bounded', () => {
    assert.match(auth, /auth_attempts_exceeded/);
    assert.match(auth, /strlen\(\$file_content\) > 65536/);
    assert.match(auth, /30 \* MINUTE_IN_SECONDS/);
    assert.match(auth, /hash_hmac\('sha256', \$ip, wp_salt\('nonce'\)\)/);
    assert.match(auth, /, 429\s*\)/);
});

test('ticket and lifecycle input lengths and priorities are bounded', () => {
    assert.match(shortcodes, /strlen\(\$subject\) > 255/);
    assert.match(shortcodes, /strlen\(\$message\) > 10000/);
    assert.match(shortcodes, /strlen\(\$reason\) > 10000/);
    assert.match(shortcodes, /array\('low', 'normal', 'high', 'urgent'\)/);
});
