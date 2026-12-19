const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const plugin = fs.readFileSync(
    path.resolve(__dirname, '..', 'themisdb-front-slider.php'),
    'utf8'
);

test('front slider assets require shortcode or active FSE template usage', () => {
    assert.match(plugin, /has_shortcode\( \$post->post_content, 'themisdb_front_slider' \)/);
    assert.match(plugin, /strpos\( \(string\) \$template->content, 'themisdb_front_slider' \)/);
    assert.match(plugin, /if \( ! themisdb_fs_should_enqueue_assets\(\) \)/);
});
