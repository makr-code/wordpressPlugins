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

test('bank CSV upload is type, size, row, and option bounded', () => {
    const importer = fs.readFileSync(
        path.resolve(__dirname, '..', 'includes', 'class-bank-import.php'),
        'utf8'
    );
    const admin = fs.readFileSync(
        path.resolve(__dirname, '..', 'includes', 'class-admin.php'),
        'utf8'
    );
    assert.match(importer, /MAX_FILE_BYTES\s*=\s*10485760/);
    assert.match(importer, /MAX_ROWS\s*=\s*50000/);
    assert.match(admin, /is_uploaded_file/);
    assert.match(admin, /PATHINFO_EXTENSION/);
    assert.match(admin, /array_key_exists\(\$format, ThemisDB_Bank_Import::get_supported_formats\(\)\)/);
});
