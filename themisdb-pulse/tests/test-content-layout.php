<?php
/**
 * Run with: php test-content-layout.php <path-to-wp-load.php>
 */
if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) || ! is_readable( $argv[1] ) ) {
    fwrite( STDERR, "Usage: php test-content-layout.php <path-to-wp-load.php>\n" );
    exit( 1 );
}
require $argv[1];

$checks = 0;
function pulse_layout_check( $condition, $message ) {
    global $checks;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: $message\n" );
        exit( 1 );
    }
    ++$checks;
    echo "PASS: $message\n";
}

function pulse_find_blocks( $blocks, $name ) {
    $found = array();
    foreach ( $blocks as $block ) {
        if ( $block['blockName'] === $name ) {
            $found[] = $block;
        }
        $found = array_merge( $found, pulse_find_blocks( $block['innerBlocks'], $name ) );
    }
    return $found;
}

$theme_directory = dirname( __DIR__ );
$config          = json_decode( file_get_contents( $theme_directory . '/theme.json' ), true );
pulse_layout_check( is_array( $config ), 'Theme configuration is valid JSON' );
pulse_layout_check( in_array( 'content-header', array_column( $config['templateParts'], 'name' ), true ), 'Shared content header is registered for the Site Editor' );
pulse_layout_check( realpath( get_stylesheet_directory() ) === realpath( $theme_directory ), 'Pulse is the active theme under test' );
pulse_layout_check( 'copilot' === themisdb_v3_detect_ai_author_brand( 'GitHub Copilot', 'github-copilot' ), 'Known AI coauthors resolve to a supported brand' );
pulse_layout_check( '' === themisdb_v3_detect_ai_author_brand( 'Human Editor', 'editor' ), 'Human authors do not receive an AI avatar brand' );
$deduped_authors = themisdb_v3_dedupe_author_items(
	array(
		array( 'id' => 42, 'name' => 'SwarmUI (Grafiker)', 'slug' => 'swarmui-grafiker', 'url' => '/author/swarmui-grafiker/', 'avatar' => '<img src="avatar.svg" />', 'bio' => 'AI Co-Author Rolle: Grafiker' ),
		array( 'id' => 0, 'name' => 'SwarmUI (Grafiker)', 'slug' => 'swarmui-grafiker', 'url' => '', 'avatar' => '<img src="avatar.svg" />', 'bio' => '' ),
		array( 'id' => 7, 'name' => 'Human Editor', 'slug' => 'editor', 'url' => '/author/editor/', 'avatar' => '', 'bio' => '' ),
	)
);
pulse_layout_check( 2 === count( $deduped_authors ), 'Author records deduplicate Co-Authors Plus and metadata fallback entries' );
pulse_layout_check( 'AI Co-Author Rolle: Grafiker' === $deduped_authors[0]['bio'], 'Author deduplication preserves the richer record' );

foreach ( array( 'header', 'header-frontpage' ) as $slug ) {
    $header_blocks = parse_blocks( file_get_contents( $theme_directory . '/parts/' . $slug . '.html' ) );
    pulse_layout_check(
        false !== strpos( file_get_contents( $theme_directory . '/parts/' . $slug . '.html' ), '[themisdb_support_login_button]' ),
        "$slug delegates login behavior to the Support plugin"
    );
    pulse_layout_check(
        false === strpos( file_get_contents( $theme_directory . '/parts/' . $slug . '.html' ), '#tv3-login-overlay' ),
        "$slug has no theme-owned login overlay"
    );
    pulse_layout_check(
        false !== strpos( file_get_contents( $theme_directory . '/parts/' . $slug . '.html' ), '[themisdb_v3_theme_toggle]' ),
        "$slug exposes the accessible theme-mode toggle"
    );
    $groups        = pulse_find_blocks( $header_blocks, 'core/group' );
    $rows          = array_values( array_filter( $groups, function ( $block ) {
        return isset( $block['attrs']['className'] ) && 'tv3-header-row' === $block['attrs']['className'];
    } ) );
    pulse_layout_check( count( $rows ) === 1 && 'nowrap' === $rows[0]['attrs']['layout']['flexWrap'], "$slug keeps a single header row" );
    $navigation = pulse_find_blocks( $header_blocks, 'core/navigation' );
    pulse_layout_check( 'mobile' === $navigation[0]['attrs']['overlayMenu'], "$slug enables the native responsive menu" );
    $search = pulse_find_blocks( $header_blocks, 'core/search' );
    pulse_layout_check( 'button-only' === $search[0]['attrs']['buttonPosition'], "$slug enables the native expandable search" );
}
$docs_header_markup = file_get_contents( $theme_directory . '/parts/header-docs.html' );
pulse_layout_check(
    false !== strpos( $docs_header_markup, '[themisdb_v3_theme_toggle]' ),
    'Docs header exposes the accessible theme-mode toggle'
);
$attachment_template = file_get_contents( $theme_directory . '/templates/attachment.html' );
pulse_layout_check(
    false !== strpos( $attachment_template, '[themisdb_v3_attachment_view]' )
        && false === strpos( $attachment_template, '<!-- wp:image' ),
    'Attachment template resolves the actual queried media type'
);
pulse_layout_check( ! has_action( 'wp_enqueue_scripts', 'themisdb_v3_enqueue_mobile_header_nav_fix' ), 'Obsolete inline rules no longer disable native navigation' );

$contents = array();
foreach ( array( 'page', 'single' ) as $slug ) {
    $blocks = parse_blocks( file_get_contents( $theme_directory . '/templates/' . $slug . '.html' ) );
    $groups = pulse_find_blocks( $blocks, 'core/group' );
    $main   = $groups[0];
    pulse_layout_check( $main['attrs']['tagName'] === 'main' && strpos( $main['attrs']['className'], 'tv3-content-main' ) !== false, "$slug uses the shared main shell" );
    pulse_layout_check( $main['attrs']['layout'] === array( 'type' => 'constrained', 'contentSize' => '800px', 'wideSize' => '1200px' ), "$slug uses native reading and wide dimensions" );

    $parts = pulse_find_blocks( $blocks, 'core/template-part' );
    $slugs = array_column( array_column( $parts, 'attrs' ), 'slug' );
    pulse_layout_check( count( array_keys( $slugs, 'content-header', true ) ) === 1, "$slug uses exactly one shared header" );
    $top_parts = pulse_find_blocks( array_filter( $blocks, function ( $block ) {
        return 'core/template-part' === $block['blockName'];
    } ), 'core/template-part' );
    pulse_layout_check( $top_parts[1]['attrs']['slug'] === 'content-header' && $top_parts[1]['attrs']['align'] === 'full', "$slug places a full-width hero directly after the site header" );
    pulse_layout_check( array_search( 'content-header', $slugs, true ) < array_search( 'breadcrumbs', $slugs, true ), "$slug places breadcrumbs after the header" );
    pulse_layout_check( in_array( 'author-cards', $slugs, true ), "$slug preserves author information" );
    pulse_layout_check( count( pulse_find_blocks( $blocks, 'core/comments' ) ) === 1, "$slug preserves comments" );
    pulse_layout_check( count( pulse_find_blocks( $blocks, 'core/post-navigation-link' ) ) === 2, "$slug preserves previous/next navigation" );
    $contents[ $slug ] = pulse_find_blocks( $blocks, 'core/post-content' );
    pulse_layout_check( count( $contents[ $slug ] ) === 1 && $contents[ $slug ][0]['attrs']['align'] === 'wide', "$slug provides one wide-capable content block" );
}
pulse_layout_check( $contents['page'][0]['attrs'] === $contents['single'][0]['attrs'], 'Pages and posts use identical content layout attributes' );

$docs_template = file_get_contents( $theme_directory . '/templates/page-docs.html' );
$docs_css = file_get_contents( $theme_directory . '/style.css' );
pulse_layout_check(
    false !== strpos( $docs_template, '[themisdb_v3_docs_cards' ),
    'Docs landing template renders the dynamic documentation library'
);
pulse_layout_check(
    false !== strpos( $docs_css, '.wp-block-columns.tv3-docs-layout-columns' )
        && false !== strpos( $docs_css, 'display: grid !important' ),
    'Docs columns override the Gutenberg flex layout deterministically'
);
$placeholder = themisdb_v3_get_card_placeholder_media_markup( 0, 'Test card', 'docs' );
pulse_layout_check(
    false !== strpos( $placeholder, 'width="800"' ) && false !== strpos( $placeholder, 'height="500"' ),
    'Card placeholders reserve their intrinsic image dimensions'
);
$footer_markup = file_get_contents( $theme_directory . '/parts/footer.html' );
pulse_layout_check(
    false === strpos( $footer_markup, 'url":"#"' )
        && false === strpos( $footer_markup, '"openInNewTab":true' ),
    'Footer social links contain real destinations and do not open unsafe placeholders'
);
$shortcode_page = new WP_Post(
    (object) array(
        'ID'           => 0,
        'post_type'    => 'page',
        'post_name'    => 'support',
        'post_excerpt' => 'Previously generated interface summary',
        'post_content' => '[themisdb_support_dashboard]',
    )
);
pulse_layout_check(
    '' === themisdb_v3_hide_generated_shortcode_page_excerpt( 'Generated plugin interface text', $shortcode_page ),
    'Shortcode pages do not repeat generated interface text as an excerpt'
);
$support_template = file_get_contents( $theme_directory . '/templates/page-support.html' );
pulse_layout_check(
    false === strpos( $support_template, 'wp:post-excerpt' ),
    'Support template does not duplicate its functional interface as an archive excerpt'
);
foreach ( array( 'page-features', 'page-downloads' ) as $functional_template ) {
    pulse_layout_check(
        false === strpos(
            file_get_contents( $theme_directory . '/templates/' . $functional_template . '.html' ),
            'wp:post-excerpt'
        ),
        "$functional_template does not show a generated excerpt above its functional module"
    );
}
$flat_templates = array(
    'front-page' => array( 'tv3-graph-section' ),
    'page-blog' => array( 'wp-block-spacer', 'tv3-archive-header-shell' ),
    'page-support' => array( 'wp-block-spacer', 'tv3-archive-header-shell' ),
    'page-downloads' => array( 'wp-block-spacer', 'tv3-archive-header-shell' ),
    'page-features' => array( 'wp-block-spacer' ),
    'page-portal' => array( 'wp-block-spacer', 'tv3-archive-header-shell' ),
    'page-community' => array( 'wp-block-spacer' ),
    'page-documentation' => array( 'wp-block-spacer' ),
    'home' => array( 'wp-block-spacer', 'tv3-archive-header-shell' ),
    'page-beitraege' => array( 'wp-block-spacer', 'tv3-archive-header-shell' ),
    'page-dokumentation' => array( 'wp-block-spacer' ),
);
foreach ( $flat_templates as $template_slug => $obsolete_markers ) {
    $template_markup = file_get_contents( $theme_directory . '/templates/' . $template_slug . '.html' );
    foreach ( $obsolete_markers as $obsolete_marker ) {
        pulse_layout_check(
            false === strpos( $template_markup, $obsolete_marker ),
            "$template_slug avoids obsolete $obsolete_marker layout scaffolding"
        );
    }
}
$community_template = file_get_contents( $theme_directory . '/templates/page-community.html' );
pulse_layout_check(
    strpos( $community_template, 'wp:post-title' ) < strpos( $community_template, 'themisdb_front_slider' ),
    'Community page establishes its H1 and purpose before the featured feed'
);
pulse_layout_check(
    false !== strpos( $community_template, 'autoplay="no"' ),
    'Community page does not autoplay content before users choose to engage'
);
pulse_layout_check(
    false !== strpos( $community_template, 'tv3-community-path-grid' )
        && false !== strpos( $community_template, '/support/' )
        && false !== strpos( $community_template, 'github.com/makr-code/wordpressPlugins/issues' ),
    'Community page provides concrete contribution and support paths'
);
foreach ( array( 'home', 'page-blog', 'page-beitraege' ) as $archive_template ) {
    $archive_markup = file_get_contents( $theme_directory . '/templates/' . $archive_template . '.html' );
    $archive_title_position = strpos( $archive_markup, 'wp:post-title' );
    if ( false === $archive_title_position ) {
        $archive_title_position = strpos( $archive_markup, 'wp:heading' );
    }
    pulse_layout_check(
        $archive_title_position < strpos( $archive_markup, 'themisdb_front_slider' ),
        "$archive_template establishes its archive purpose before featured content"
    );
    pulse_layout_check(
        false !== strpos( $archive_markup, 'autoplay="no"' ),
        "$archive_template requires user consent before rotating featured content"
    );
}
pulse_layout_check(
    false !== strpos( $docs_css, 'One rhythm for all editorial sections' ),
    'Editorial sections share one flat spacing and separator system'
);
pulse_layout_check(
    false !== strpos(
        file_get_contents( $theme_directory . '/templates/page-features.html' ),
        'category="feature"'
    ),
    'Features page queries the real production taxonomy'
);
$features_page = file_get_contents( $theme_directory . '/templates/page-features.html' );
pulse_layout_check(
    strpos( $features_page, '[themisdb_feature_matrix ' ) < strpos( $features_page, '[themisdb_v3_feature_cards' ),
    'Features page leads with the interactive comparison before detail cards'
);
pulse_layout_check(
    false !== strpos( $features_page, 'tv3-feature-details' )
        && false !== strpos( $features_page, 'Fähigkeiten im Detail' ),
    'Feature detail cards have a clear secondary role and heading'
);
pulse_layout_check(
    false !== strpos( $features_page, 'category="all"' )
        && false !== strpos( $features_page, 'filterable="yes"' ),
    'Features page starts with the complete capability landscape and visible category controls'
);
$front_page = file_get_contents( $theme_directory . '/templates/front-page.html' );
pulse_layout_check(
    false !== strpos( $front_page, 'Capability-Landschaft erkunden' )
        && false !== strpos( $front_page, 'href="/features/"' )
        && false !== strpos( $front_page, 'href="/docs/"' ),
    'Front page links feature discovery to the WebGPU landscape and documentation'
);
pulse_layout_check(
    false !== strpos( $front_page, 'tv3-benchmark-trust-strip' )
        && 3 === substr_count( $front_page, 'tv3-benchmark-trust-item"' ),
    'Benchmark section presents three methodology trust signals before the chart'
);
pulse_layout_check(
        false !== strpos( $front_page, 'tv3-download-paths' )
            && 3 === preg_match_all( '/<div class="tv3-download-path(?: [^"]*)?">/', $front_page )
            && false !== strpos( $front_page, '[themisdb_v3_download_cards limit="4"' ),
        'Download section provides three artifact paths before four prioritized artifacts'
);
pulse_layout_check(
        false !== strpos( $front_page, 'Aktive Regionen mit datensparsamer Telemetrie' )
            && 3 === substr_count( $front_page, 'tv3-network-status-item">' )
            && false !== strpos( $front_page, '[themisdb_global_network_map' ),
        'Network map is framed by privacy-safe regional telemetry context'
);
pulse_layout_check(
        false !== strpos( file_get_contents( $theme_directory . '/functions.php' ), 'tv3-blog-card--lead' )
            && false !== strpos( file_get_contents( $theme_directory . '/style.css' ), '.tv3-blog-grid-cards .tv3-blog-card--lead' ),
        'Home blog uses a lead article with responsive secondary stories'
);
pulse_layout_check(
    false !== strpos( $front_page, 'tv3-docs-paths' )
        && 3 === substr_count( $front_page, 'class="tv3-docs-path"' )
        && false !== strpos( $front_page, '[themisdb_v3_docs_cards limit="6"' ),
    'Front page documentation uses three explicit paths before a reduced detail library'
);
$pulse_functions = file_get_contents( $theme_directory . '/functions.php' );
pulse_layout_check(
    false !== strpos( $front_page, 'presentation="signals"' )
        && false !== strpos( $pulse_functions, 'tv3-feature-grid--<?php echo esc_attr( $presentation ); ?>' )
        && false !== strpos( $pulse_functions, "'signal' =>" ),
    'Front page feature cards use a compact capability-signal presentation'
);
pulse_layout_check(
    strpos( $front_page, 'tv3-infrastructure-hero' ) < strpos( $front_page, 'themisdb_front_slider' )
        && false !== strpos( $front_page, 'autoplay="no"' ),
    'Front page establishes the product hero before a non-autoplay highlight feed'
);
pulse_layout_check(
    1 === substr_count( $front_page, '<h1' )
        && false !== strpos( $front_page, 'docker pull themisdb/themisdb:v3-latest' ),
    'Front page hero owns the single H1 and exposes a concrete start command'
);
$pulse_pricing_copy = file_get_contents( $theme_directory . '/patterns/pricing-section.php' );
pulse_layout_check(
    false !== strpos( $front_page, 'Cloud oder Enterprise' )
        && false !== strpos( $pulse_pricing_copy, 'Selbst betreiben oder Managed skalieren' ),
    'Front page distinguishes the self-hosted core from managed enterprise operations'
);
$pricing_renderer = file_get_contents( $theme_directory . '/functions.php' );
$pricing_css = file_get_contents( $theme_directory . '/style.css' );
pulse_layout_check(
    false !== strpos( $pricing_renderer, 'tv3-pricing-card__operating-model' )
        && false !== strpos( $pricing_css, 'data-pricing-tier*="cloud"' )
        && false !== strpos( $pricing_css, 'data-pricing-tier*="enterprise"' ),
    'Pricing cards visibly distinguish self-hosted, managed cloud, and enterprise control'
);
pulse_layout_check(
    false !== strpos( file_get_contents( $theme_directory . '/style.css' ), 'font-variant-numeric: tabular-nums slashed-zero' )
        && false !== strpos( file_get_contents( $theme_directory . '/style.css' ), 'text-wrap: balance' ),
    'Technical typography uses balanced display text and tabular numeric values'
);
$downloads_template = file_get_contents( $theme_directory . '/templates/page-downloads.html' );
pulse_layout_check(
    false !== strpos( $downloads_template, '[themisdb_downloads]' )
        && false === strpos( $downloads_template, 'category="downloads"' ),
    'Downloads page uses the dedicated downloads plugin instead of unrelated blog fallbacks'
);
pulse_layout_check(
    false === strpos( $support_template, '[themisdb_v3_support_blog_section]' ),
    'Support page keeps functional support content without unrelated blog cards'
);
$blocked_context = themisdb_v3_get_mixed_cards_context(
    array(
        'tv3_context_view'      => 'post_type',
        'tv3_context_post_type' => 'wp_block',
    )
);
pulse_layout_check(
    '' === $blocked_context['post_type'],
    'Mixed-card context rejects non-viewable post types'
);
foreach ( array( 'create-announcement-test.php', 'setup-ai-coauthors.php' ) as $maintenance_script ) {
    $script = file_get_contents( $theme_directory . '/tools/' . $maintenance_script );
    pulse_layout_check(
        false !== strpos( $script, "'cli' !== PHP_SAPI" ),
        "$maintenance_script is CLI-only"
    );
}
foreach (
    array(
        'api'          => 'api-in-themisdb',
        'architecture' => 'core-in-themisdb',
        'sql'          => 'aql-in-themisdb',
        'docker'       => 'server-in-themisdb',
        'changelog'    => 'updates-in-themisdb',
    ) as $route => $post_slug
) {
    pulse_layout_check(
        false !== strpos( themisdb_v3_get_docs_url( $route ), '/' . $post_slug . '/' ),
        "Docs $route route resolves to an existing product article"
    );
}

$header = parse_blocks( file_get_contents( $theme_directory . '/parts/content-header.html' ) );
$titles = pulse_find_blocks( $header, 'core/post-title' );
pulse_layout_check( count( $titles ) === 1 && $titles[0]['attrs']['level'] === 1, 'Shared header supplies exactly one H1' );
pulse_layout_check( count( pulse_find_blocks( $header, 'core/post-featured-image' ) ) === 1, 'Shared header uses the native optional featured image' );
pulse_layout_check( count( pulse_find_blocks( $header, 'core/post-excerpt' ) ) === 1, 'Shared hero includes a native excerpt' );
pulse_layout_check( false !== has_filter( 'the_content', 'themisdb_v3_integrate_contact_briefings' ), 'Contact page integrates the optional briefing shortcode' );
$embedded_markup = themisdb_v3_normalize_page_content_markup(
	'<header class="site-header">Duplicate brand</header><main class="site-main"><header class="article-header">Hero introduction</header><h1>Embedded title</h1><footer class="article-footer">Article footer</footer></main>',
	true,
	'Embedded page'
);
pulse_layout_check( substr_count( $embedded_markup, '<h1' ) === 1, 'Embedded page layouts retain exactly one title heading' );
pulse_layout_check(
	false === strpos( $embedded_markup, '<main' ) && false === strpos( $embedded_markup, '<footer' ),
	'Embedded page layouts do not introduce duplicate landmarks'
);
pulse_layout_check( false === strpos( $embedded_markup, 'Duplicate brand' ), 'Embedded page layouts discard duplicate site chrome' );
pulse_layout_check( false !== strpos( $embedded_markup, 'Hero introduction' ) && false !== strpos( $embedded_markup, 'Article footer' ), 'Embedded semantic article content remains intact' );
$fallback_markup = themisdb_v3_normalize_page_content_markup( '<main></main>', true, 'Fallback title' );
pulse_layout_check( false !== strpos( $fallback_markup, '<h1 class="screen-reader-text">Fallback title</h1>' ), 'Embedded layouts receive an H1 fallback' );
$template_markup = themisdb_v3_normalize_page_content_markup( '<main><h1>Embedded title</h1></main>', true, 'Template title', true );
pulse_layout_check( 0 === substr_count( $template_markup, '<h1' ) && false !== strpos( $template_markup, '<h2>' ), 'Template-owned page titles demote embedded H1s' );
$standard_markup = themisdb_v3_normalize_page_content_markup( '<h1>Inline title</h1>', false, 'Standard page' );
pulse_layout_check( '<h2>Inline title</h2>' === $standard_markup, 'Standard page content cannot duplicate the template H1' );

$samples = get_posts( array( 'post_type' => array( 'post', 'page' ), 'numberposts' => 1 ) );
pulse_layout_check( ! empty( $samples ), 'A real published item is available for rendering' );
$GLOBALS['post'] = $samples[0];
setup_postdata( $samples[0] );
$markup = do_blocks( '<!-- wp:template-part {"slug":"content-header"} /-->' );
pulse_layout_check( substr_count( $markup, '<h1' ) === 1 && strpos( $markup, esc_html( get_the_title() ) ) !== false, 'WordPress resolves and renders the shared header with the current title' );
wp_reset_postdata();
echo "$checks content layout checks passed.\n";
