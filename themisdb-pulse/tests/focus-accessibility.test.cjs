const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

test('keyboard focus remains visible on theme controls and navigation', () => {
    const css = fs.readFileSync(path.join(__dirname, '..', 'style.css'), 'utf8');
    const selectors = [
        /input:not\(\[type="submit"\]\):not\(\[type="button"\]\):focus-visible[\s\S]*?outline:\s*3px solid/,
        /\.tv3-layout-switcher select:focus-visible[\s\S]*?outline:\s*3px solid/,
        /\.tv3-hero-local-nav-list a:focus-visible[\s\S]*?outline:\s*3px solid/,
        /\.tv3-comments-section \.comment-form input:focus-visible[\s\S]*?outline:\s*3px solid/,
        /\.tv3-qm-slider:focus-visible::-webkit-slider-thumb[\s\S]*?box-shadow:/,
        /\.tv3-qm-slider:focus-visible::-moz-range-thumb[\s\S]*?box-shadow:/,
    ];

    for (const selector of selectors) {
        assert.match(css, selector);
    }
});
