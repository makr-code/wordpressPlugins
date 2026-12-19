const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const root = path.resolve(__dirname, '..');
const rest = fs.readFileSync(path.join(root, 'includes', 'class-aqm-rest.php'), 'utf8');
const script = fs.readFileSync(path.join(root, 'assets', 'js', 'quality-feedback.js'), 'utf8');

test('feedback requires a valid post nonce and server-issued cookie', () => {
    assert.match(rest, /1 === wp_verify_nonce\( \$nonce, 'aqm_feedback_' \. \$post_id \)/);
    assert.doesNotMatch(rest, /X-AQM-Visitor|'visitor_token'|"visitor_token"/);
    assert.doesNotMatch(rest, /has_explicit_visitor/);
    assert.match(rest, /'httponly' => true/);
});

test('browser feedback client cannot substitute a visitor identity', () => {
    assert.doesNotMatch(script, /X-AQM-Visitor|visitor_token|ensureVisitorCookie/);
});
