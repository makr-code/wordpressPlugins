const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

const root = path.resolve(__dirname, '..');

test('all shared headers expose the dark-mode control', () => {
    for (const name of ['header.html', 'header-frontpage.html', 'header-docs.html']) {
        const markup = fs.readFileSync(path.join(root, 'parts', name), 'utf8');
        assert.match(markup, /\[themisdb_v3_theme_toggle\]/, name);
    }
});

test('theme mode persists, follows the system by default, and exposes an accessible state', () => {
    const script = fs.readFileSync(path.join(root, 'assets', 'js', 'theme-mode.js'), 'utf8');
    const css = fs.readFileSync(path.join(root, 'assets', 'css', 'color-schemes.css'), 'utf8');

    assert.match(script, /prefers-color-scheme: dark/);
    assert.match(script, /localStorage\.setItem/);
    assert.match(script, /aria-pressed/);
    assert.match(css, /html\[data-tv3-theme="dark"\] body/);
    assert.match(css, /color-scheme: dark/);
});

test('attachment template uses a type-aware media renderer', () => {
    const template = fs.readFileSync(path.join(root, 'templates', 'attachment.html'), 'utf8');
    const functions = fs.readFileSync(path.join(root, 'functions.php'), 'utf8');

    assert.match(template, /\[themisdb_v3_attachment_view\]/);
    assert.doesNotMatch(template, /<!-- wp:image\b/);
    assert.match(functions, /wp_attachment_is_image/);
    assert.match(functions, /wp_video_shortcode/);
    assert.match(functions, /wp_audio_shortcode/);
});

test('templates and patterns avoid raw HTML, spacer layout, and inline output styles', () => {
    for (const directory of ['templates', 'parts', 'patterns']) {
        for (const entry of fs.readdirSync(path.join(root, directory))) {
            if (!/\.(?:html|php)$/.test(entry)) continue;
            const source = fs.readFileSync(path.join(root, directory, entry), 'utf8');
            assert.doesNotMatch(source, /<!-- wp:html\b/, `${directory}/${entry}`);
            assert.doesNotMatch(source, /<!-- wp:spacer\b/, `${directory}/${entry}`);
            assert.doesNotMatch(source, /<[^>]+\sstyle="/, `${directory}/${entry}`);
        }
    }
    assert.equal(fs.existsSync(path.join(root, 'assets', 'js', 'order-overlay.js')), false);
    for (const script of ['create-announcement-test.php', 'setup-ai-coauthors.php']) {
        const source = fs.readFileSync(path.join(root, 'tools', script), 'utf8');
        assert.match(source, /'cli' !== PHP_SAPI/, script);
    }
});

test('live search escapes REST content and rejects unsafe protocols', () => {
    const script = fs.readFileSync(path.join(root, 'assets', 'js', 'live-search.js'), 'utf8');
    const functions = fs.readFileSync(path.join(root, 'functions.php'), 'utf8');

    assert.match(script, /function escapeHtml/);
    assert.match(script, /function safeUrl/);
    assert.match(script, /var title = escapeHtml/);
    assert.doesNotMatch(script, /overlay\.innerHTML = summary \+ '<div[^']*style=/);
    assert.match(functions, /wp_strip_all_tags\( get_the_title\( \$post \) \)/);
    assert.match(functions, /esc_url_raw\( \(string\) get_permalink\( \$post \) \)/);
});

test('runtime assets are local and do not depend on frontend CDNs', () => {
    const functions = fs.readFileSync(path.join(root, 'functions.php'), 'utf8');
    const highlight = fs.readFileSync(path.join(root, 'assets', 'js', 'code-highlight.js'), 'utf8');
    const highlightBrowserBundle = fs.readFileSync(
        path.join(root, 'assets', 'vendor', 'highlightjs', 'highlight.min.js'),
        'utf8'
    );

    assert.doesNotMatch(functions, /cdnjs\.cloudflare|cdn\.jsdelivr/);
    assert.doesNotMatch(highlight, /cdn\.jsdelivr/);
    assert.match(functions, /highlight\.min\.js/);
    assert.doesNotMatch(functions, /highlight-common\.min\.js/);
    assert.match(highlightBrowserBundle, /^\/\*![\s\S]*\bvar hljs=function/);
    assert.doesNotMatch(highlightBrowserBundle, /\brequire\s*\(/);
    assert.equal(
        fs.existsSync(path.join(root, 'assets', 'vendor', 'highlightjs', 'highlight.min.js')),
        true
    );
});

test('theme updater never moves an active theme onto itself', () => {
    const updater = fs.readFileSync(path.join(root, '..', 'includes', 'class-themisdb-theme-updater.php'), 'utf8');

    assert.match(updater, /wp_normalize_path\( \$installed \) === wp_normalize_path\( \$target \)/);
    assert.match(updater, /if \( wp_normalize_path\( \$installed \) === wp_normalize_path\( \$target \) \)/);
    assert.match(updater, /return new WP_Error\(/);
});

test('first-party JavaScript does not leave debug logging behind', () => {
    for (const name of fs.readdirSync(path.join(root, 'assets', 'js'))) {
        if (!name.endsWith('.js')) continue;
        const source = fs.readFileSync(path.join(root, 'assets', 'js', name), 'utf8');
        assert.doesNotMatch(source, /console\.(?:log|debug)\(/, name);
    }
});

test('theme does not bootstrap or override plugin-owned shortcodes', () => {
    const functions = fs.readFileSync(path.join(root, 'functions.php'), 'utf8');
    assert.doesNotMatch(functions, /WP_CONTENT_DIR\s*\.\s*'\/plugins\//);
    assert.doesNotMatch(functions, /remove_shortcode\(\s*'themisdb_benchmark_visualizer'/);
    assert.doesNotMatch(functions, /C:\\\\xampp|C:\/xampp/);
});

test('home sections and mobile docs navigation follow the discovery hierarchy', () => {
    const frontPage = fs.readFileSync(path.join(root, 'templates', 'front-page.html'), 'utf8');
    const docsScript = fs.readFileSync(path.join(root, 'assets', 'js', 'docs-navigation.js'), 'utf8');
    const docsHeader = fs.readFileSync(path.join(root, 'parts', 'header-docs.html'), 'utf8');

    assert.match(frontPage, /tv3-feature-section tv3-section-primary/);
    assert.match(frontPage, /tv3-docs-grid-section tv3-section-primary/);
    assert.match(frontPage, /tv3-benchmark-section tv3-section-secondary/);
    assert.match(docsScript, /aria-expanded/);
    assert.match(docsScript, /is-collapsed-mobile/);
    assert.doesNotMatch(docsHeader, /Search documentation|← Main Site/);
});

test('plugin integration provides one shell, touch targets, and dark surfaces', () => {
    const css = fs.readFileSync(path.join(root, 'assets', 'css', 'plugin-integrations.css'), 'utf8');

    assert.match(css, /themisdb-support-hub-breadcrumbs\s*{\s*display:\s*none/s);
    assert.match(css, /themisdb-support-hub-wrap \.themisdb-support-tabs__link[\s\S]*?min-height:\s*44px/);
    assert.match(css, /html\[data-tv3-theme="dark"\] \.themisdb-benchmark-wrapper/);
    assert.match(css, /html\[data-tv3-theme="dark"\] \.themisdb-feature-wrapper/);
    assert.match(css, /themisdb-feature-wrapper[\s\S]*?color-scheme:\s*inherit/);
});
