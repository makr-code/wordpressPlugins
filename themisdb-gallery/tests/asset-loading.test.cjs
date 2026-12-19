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

test('gallery image downloads are MIME and size bounded', () => {
    const media = fs.readFileSync(
        path.resolve(__dirname, '..', 'includes', 'class-media-handler.php'),
        'utf8'
    );
    assert.doesNotMatch(media, /download_url\(/);
    assert.match(media, /MAX_IMAGE_BYTES\s*=\s*26214400/);
    assert.match(media, /getimagesize\(\$temp_file\)/);
    assert.match(media, /wp_safe_remote_get\(\$url/);
});
