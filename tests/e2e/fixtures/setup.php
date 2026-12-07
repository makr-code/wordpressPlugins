<?php
if (PHP_SAPI !== 'cli' || !defined('THEMISDB_E2E_TEST_ENV') || THEMISDB_E2E_TEST_ENV !== true ||
    !defined('WP_HTTP_BLOCK_EXTERNAL') || WP_HTTP_BLOCK_EXTERNAL !== true ||
    wp_get_environment_type() !== 'local' || DB_HOST !== 'db') {
    WP_CLI::error('Refusing to seed a non-isolated WordPress installation.');
}

if (!get_option('themisdb_e2e_marker')) {
    add_option('themisdb_e2e_marker', wp_generate_password(40, false), '', false);
}
foreach (array('products' => 'Products', 'support' => 'Support') as $slug => $title) {
    $page = get_page_by_path($slug, OBJECT, 'page');
    if (!$page) {
        $id = wp_insert_post(array(
            'post_type' => 'page',
            'post_status' => 'publish',
            'post_name' => $slug,
            'post_title' => $title,
            'post_content' => $slug === 'products' ? '[themisdb_product_detail]' : '',
        ), true);
        if (is_wp_error($id)) {
            WP_CLI::error($id->get_error_message());
        }
        $page = get_post($id);
    }
    if ($page && $slug === 'products') {
        update_post_meta($page->ID, 'tv3_quality_score', '80');
    }
}
WP_CLI::success('Isolated pages are ready.');
