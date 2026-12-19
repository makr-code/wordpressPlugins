const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const plugin = fs.readFileSync(
    path.resolve(__dirname, '..', 'themisdb-gallery.php'),
    'utf8'
);

test('gallery assets are gated by shortcode or block-template usage', () => {
    assert.match(plugin, /themisdb_gallery_content_uses_shortcodes\(get_queried_object\(\)\)/);
    assert.match(plugin, /has_shortcode\(\$post->post_content, \$shortcode\)/);
    assert.match(plugin, /strpos\(\(string\) \$template->content, \$shortcode\)/);
});
