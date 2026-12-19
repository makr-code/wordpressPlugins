const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const root = path.resolve(__dirname, '..');
const docker = fs.readFileSync(path.join(root, 'themisdb-docker-downloads', 'includes', 'class-dockerhub-api.php'), 'utf8');
const gallery = fs.readFileSync(path.join(root, 'themisdb-gallery', 'includes', 'class-image-api.php'), 'utf8');
const siteSync = fs.readFileSync(path.join(root, 'themisdb-site-sync', 'includes', 'class-tdss-github.php'), 'utf8');

test('Docker Hub and image-provider requests are safe and bounded', () => {
    for (const source of [docker, gallery]) {
        assert.doesNotMatch(source, /\bwp_remote_get\s*\(/);
        assert.match(source, /wp_safe_remote_get\s*\(/);
        assert.match(source, /reject_unsafe_urls/);
        assert.match(source, /limit_response_size/);
    }
    assert.match(docker, /min\(100, absint\(\$per_page\)\)/);
    assert.match(gallery, /strlen\(\$query\) > 200/);
    assert.match(gallery, /array\('all', 'unsplash', 'pexels', 'pixabay'\)/);
});

test('Site Sync never sends GitHub credentials to non-upload hosts', () => {
    assert.match(siteSync, /'uploads.github.com'/);
    assert.match(siteSync, /TDSS_Package::MAX_BYTES/);
    assert.match(siteSync, /wp_safe_remote_get/);
    assert.match(siteSync, /wp_safe_remote_request/);
});
