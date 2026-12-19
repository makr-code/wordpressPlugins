const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const admin = fs.readFileSync(
    path.resolve(__dirname, '..', 'includes', 'class-tdeb-admin.php'),
    'utf8'
);

test('briefing campaign and subscriber search inputs are bounded', () => {
    assert.match(admin, /strlen\( \$subject \) > 255/);
    assert.match(admin, /strlen\( \$body \) > 100000/);
    assert.match(admin, /strlen\( \$search \) > 254/);
});
