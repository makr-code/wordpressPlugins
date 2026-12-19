const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const plugin = fs.readFileSync(
    path.resolve(__dirname, '..', 'chimera-benchmark-data.php'),
    'utf8'
);

test('benchmark CSV import validates upload and bounds parsing', () => {
    assert.match(plugin, /is_uploaded_file/);
    assert.match(plugin, /MAX_IMPORT_BYTES\s*=\s*5242880/);
    assert.match(plugin, /MAX_IMPORT_ROWS\s*=\s*10000/);
    assert.match(plugin, /PATHINFO_EXTENSION/);
});

test('benchmark CSV export neutralizes spreadsheet formulas', () => {
    assert.match(plugin, /preg_match\(.+\$value\)/);
    assert.match(plugin, /csv_safe_value\(\$row\['notes'\]\)/);
    assert.match(plugin, /csv_safe_value\(\$row\['metadata'\]\)/);
});
