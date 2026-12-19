const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const root = path.resolve(__dirname, '..');
const receiver = fs.readFileSync(path.join(root, 'includes', 'class-transfer-receiver.php'), 'utf8');
const restore = fs.readFileSync(path.join(root, 'includes', 'class-transfer-restore.php'), 'utf8');

test('chunk bodies must match their manifest-defined size', () => {
    assert.match(receiver, /strlen\( \$body \) !== \$expected_size/);
    assert.match(receiver, /ThemisDB_DB_Transfer_Service::CHUNK_SIZE/);
});

test('transfer archives and SQL streams are bounded', () => {
    assert.match(receiver, /2 !== count\( \$entries \)/);
    assert.match(receiver, /DEFAULT_MAX_DUMP_BYTES/);
    assert.match(receiver, /1024 \* 1024/);
    assert.match(restore, /MAX_SQL_STATEMENT_BYTES/);
    assert.match(restore, /sql_dump_too_large/);
});
