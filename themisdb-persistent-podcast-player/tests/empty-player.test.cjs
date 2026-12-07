const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

test('player no-ops quietly without markup and disables an empty playlist', () => {
    const source = fs.readFileSync(path.join(__dirname, '..', 'assets', 'js', 'player.js'), 'utf8');

    assert.doesNotMatch(source, /console\.error\(['"]Audio element not found/);
    assert.match(source, /function setPlayerAvailability\(\)/);
    assert.match(source, /prop\('disabled', !hasEpisodes\)/);
    assert.match(source, /toggleClass\('ppp-is-unavailable', !hasEpisodes\)/);
    assert.match(source, /attr\('aria-hidden', hasEpisodes \? 'false' : 'true'\)/);
    assert.doesNotMatch(source, /console\.error\(['"]No audio URL available/);
});
