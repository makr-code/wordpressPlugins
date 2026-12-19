const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const source = fs.readFileSync(
    path.resolve(__dirname, '..', 'includes', 'class-auth-system.php'),
    'utf8'
);

test('public authentication throttles failed attempts by hashed client IP', () => {
    assert.match(source, /auth_attempts_exceeded\('login'\)/);
    assert.match(source, /auth_attempts_exceeded\('license'\)/);
    assert.match(source, /record_auth_failure\('login'\)/);
    assert.match(source, /record_auth_failure\('license'\)/);
    assert.match(source, /hash_hmac\('sha256', \$ip, wp_salt\('nonce'\)\)/);
});

test('authentication payloads and failure windows are bounded', () => {
    assert.match(source, /strlen\(\$password\) > 4096/);
    assert.match(source, /strlen\(\$license_file_content\) > 65536/);
    assert.match(source, /30 \* MINUTE_IN_SECONDS/);
    assert.match(source, /, 429\s*\)/);
});
