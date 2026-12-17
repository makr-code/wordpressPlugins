<?php

if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) || empty( $argv[2] ) ) {
	fwrite( STDERR, "Usage: php site-sync-test.php /path/to/wp-load.php /path/to/plugin\n" );
	exit( 1 );
}

require $argv[1];
require_once trailingslashit( $argv[2] ) . 'themisdb-site-sync.php';

$checks = 0;
function tdss_check( $condition, $message ) {
	global $checks;
	if ( ! $condition ) {
		fwrite( STDERR, 'FAIL: ' . $message . PHP_EOL );
		exit( 1 );
	}
	++$checks;
	echo 'PASS: ' . $message . PHP_EOL;
}

function tdss_release( $revision, $base_revision, $operations, $assets = array() ) {
	$storage = TDSS_State::ensure_storage();
	tdss_check( ! is_wp_error( $storage ), 'Site-sync storage is available' );
	$dir = trailingslashit( $storage ) . 'test-build-' . wp_generate_password( 8, false, false );
	wp_mkdir_p( $dir );
	$manifest = array(
		'schema_version' => TDSS_Package::SCHEMA,
		'site_uuid'      => 'site-' . wp_generate_uuid4(),
		'revision'       => $revision,
		'base_revision'  => $base_revision,
		'kind'           => 0 === $base_revision ? 'bootstrap' : 'delta',
		'created_at'     => gmdate( 'c' ),
		'source_home'    => 'https://source.example',
		'source_site'    => 'https://source.example/wordpress',
		'wp_version'     => get_bloginfo( 'version' ),
		'plugin_version' => TDSS_VERSION,
		'operation_hash' => hash( 'sha256', TDSS_Package::canonical( $operations ) ),
		'assets'         => array(),
	);
	$manifest_assets = array();
	foreach ( $operations as $operation ) {
		if ( empty( $operation['asset']['sha256'] ) || empty( $operation['asset']['relative_path'] ) ) {
			continue;
		}
		$manifest_assets[ $operation['asset']['sha256'] . '|' . $operation['asset']['relative_path'] ] = array(
			'sha256'       => $operation['asset']['sha256'],
			'relative_path' => $operation['asset']['relative_path'],
			'size'         => (int) ( $operation['asset']['size'] ?? 0 ),
			'mime_type'    => (string) ( $operation['asset']['mime_type'] ?? '' ),
		);
	}
	foreach ( $assets as $asset ) {
		$manifest_assets[ $asset['sha256'] . '|' . $asset['relative_path'] ] = array(
			'sha256'       => $asset['sha256'],
			'relative_path' => $asset['relative_path'],
			'size'         => $asset['size'],
			'mime_type'    => $asset['mime_type'],
		);
	}
	$manifest['assets'] = array_values( $manifest_assets );
	$manifest['signature'] = TDSS_Package::sign( $manifest, (string) get_option( 'tdss_signature_secret', '' ) );
	$package = TDSS_Package::create( $dir, $operations, $assets, $manifest );
	tdss_check( ! is_wp_error( $package ), 'Delta package is created' );
	$verified = TDSS_Package::verify( $package['zip_path'], (string) get_option( 'tdss_signature_secret', '' ) );
	tdss_check( ! is_wp_error( $verified ), 'Delta package signature and assets verify' );

	global $wpdb;
	$now = current_time( 'mysql' );
	$wpdb->replace(
		$wpdb->prefix . 'tdss_releases',
		array(
			'revision'      => $revision,
			'base_revision' => $base_revision,
			'release_tag'   => 'site-delta/v' . $revision,
			'asset_name'    => $package['zip_name'],
			'asset_sha256'  => $package['sha256'],
			'package_path'  => $package['zip_path'],
			'status'        => 'verified',
			'error'         => '',
			'created_at'    => $now,
			'updated_at'    => $now,
		)
	);
	@unlink( trailingslashit( $dir ) . 'manifest.json' );
	@unlink( trailingslashit( $dir ) . 'operations.json' );
	@rmdir( $dir );
	return $manifest;
}

TDSS_State::activate();
TDSS_State::ensure_site_uuid();
update_option( 'tdss_policy_version', 0, false );
update_option( 'tdss_allowed_options', array( 'blogdescription' ), false );
update_option( 'tdss_allowed_meta_keys', array( '_thumbnail_id' ), false );
$policy_migration = new ReflectionMethod( 'TDSS_State', 'migrate_policy_defaults' );
$policy_migration->setAccessible( true );
$policy_migration->invoke( null );
tdss_check(
	TDSS_State::option_allowed( 'show_on_front' )
		&& TDSS_State::meta_allowed( 'themisdb_document_metadata' )
		&& TDSS_State::meta_allowed( 'tv3_quality_score' )
		&& TDSS_State::meta_allowed( 'tv3_fidelity_score' ),
	'Existing installations receive new Factory compatibility policy entries'
);
update_option( 'tdss_mode', 'receiver', false );
update_option( 'tdss_signature_secret', 'A1-' . wp_generate_password( 52, true, true ), false );
update_option( 'tdss_receiver_revision', 0, false );
update_option( 'tdss_expected_source_uuid', '', false );
update_option(
	'tdss_allowed_post_types',
	array( 'post', 'attachment', 'guest-author', 'nav_menu_item' ),
	false
);
update_option( 'tdss_allowed_taxonomies', array( 'category', 'post_tag', 'author', 'nav_menu' ), false );
update_option(
	'tdss_allowed_meta_keys',
	array(
		'_thumbnail_id',
		'_wp_attached_file',
		'_wp_attachment_metadata',
		'themisdb_source_path',
		'cap-user_login',
		'cap-display_name',
		'cap-description',
		'_menu_item_type',
		'_menu_item_object_id',
		'_menu_item_object',
	),
	false
);
update_option( 'tdss_allowed_options', array( 'blogdescription', 'page_on_front', 'nav_menu_locations' ), false );
$old_page_on_front = get_option( 'page_on_front' );
$old_nav_menu_locations = get_theme_mod( 'nav_menu_locations', null );

update_option( 'tdss_mode', 'source', false );
$selected_post_id = wp_insert_post(
	array(
		'post_title'   => 'Selected article release',
		'post_content' => '<p>selected</p>',
		'post_status'  => 'draft',
		'post_type'    => 'post',
	)
);
$other_post_id = wp_insert_post(
	array(
		'post_title'   => 'Unselected article',
		'post_content' => '<p>other</p>',
		'post_status'  => 'draft',
		'post_type'    => 'post',
	)
);
$factory_upload = wp_upload_bits( 'tdss-factory-' . strtolower( wp_generate_password( 6, false, false ) ) . '.mp4', null, 'factory-media-e2e' );
$factory_attachment_id = wp_insert_attachment(
	array(
		'post_title'     => 'Factory Video',
		'post_mime_type' => 'video/mp4',
		'post_status'    => 'inherit',
	),
	$factory_upload['file']
);
wp_update_post(
	array(
		'ID'           => $selected_post_id,
		'post_content' => '<video src="' . esc_url( $factory_upload['url'] ) . '"></video><pre>{"id": ' . (int) $other_post_id . ', "name": "Alice"}</pre>',
	)
);
update_post_meta( $selected_post_id, 'themisdb_source_path', 'docs/factory/example.md' );
$guest_author_id = 0;
$author_term_id = 0;
if ( post_type_exists( 'guest-author' ) && taxonomy_exists( 'author' ) ) {
	$guest_login = 'tdss-' . strtolower( wp_generate_password( 8, false, false ) );
	$guest_author_id = wp_insert_post(
		array(
			'post_type'   => 'guest-author',
			'post_status' => 'publish',
			'post_title'  => 'Site Sync Guest Author',
		)
	);
	update_post_meta( $guest_author_id, 'cap-user_login', $guest_login );
	update_post_meta( $guest_author_id, 'cap-display_name', 'Site Sync Guest Author' );
	$author_term = wp_insert_term( 'cap-' . $guest_login, 'author' );
	$author_term_id = is_wp_error( $author_term ) ? 0 : (int) $author_term['term_id'];
	$author_term_id && wp_set_object_terms( $selected_post_id, array( $author_term_id ), 'author' );
}
$build_method = new ReflectionMethod( 'TDSS_Exporter', 'build_operations' );
$build_method->setAccessible( true );
$article_storage = TDSS_State::ensure_storage();
$article_build = $build_method->invoke( null, 0, 1, trailingslashit( $article_storage ), array( $selected_post_id ) );
$article_uuids = array();
foreach ( $article_build['operations'] as $operation ) {
	if ( 'post.upsert' === ( $operation['op'] ?? '' ) ) {
		$article_uuids[] = $operation['entity_uuid'];
	}
}
tdss_check(
	in_array( TDSS_State::post_uuid( $selected_post_id ), $article_uuids, true )
		&& ! in_array( TDSS_State::post_uuid( $other_post_id ), $article_uuids, true ),
	'Editor release exports only the selected article and its dependencies'
);
$factory_post_operation = null;
$factory_attachment_uuid = TDSS_State::post_uuid( $factory_attachment_id );
foreach ( $article_build['operations'] as $factory_operation ) {
	if ( 'post.upsert' === ( $factory_operation['op'] ?? '' ) && TDSS_State::post_uuid( $selected_post_id ) === ( $factory_operation['entity_uuid'] ?? '' ) ) {
		$factory_post_operation = $factory_operation;
	}
}
tdss_check(
	is_array( $factory_post_operation )
		&& 'docs/factory/example.md' === ( $factory_post_operation['meta']['themisdb_source_path']['values'][0] ?? '' ),
	'Factory document metadata is included in article deltas'
);
tdss_check(
	in_array( $factory_attachment_uuid, array_column( $article_build['operations'], 'entity_uuid' ), true ),
	'Factory media referenced by upload URL is included as a dependency'
);
global $wpdb;
$factory_change_table = $wpdb->prefix . 'tdss_changes';
TDSS_State::record_change( 'post', $factory_attachment_id, $factory_attachment_uuid, 'upsert' );
$wpdb->update(
	$factory_change_table,
	array( 'processed_revision' => 47 ),
	array( 'entity_type' => 'post', 'entity_id' => $factory_attachment_id ),
	array( '%d' ),
	array( '%s', '%d' )
);
$incremental_article_build = $build_method->invoke(
	null,
	47,
	48,
	trailingslashit( $article_storage ),
	array( $selected_post_id )
);
$incremental_uuids = array_column( $incremental_article_build['operations'], 'entity_uuid' );
tdss_check(
	in_array( TDSS_State::post_uuid( $selected_post_id ), $incremental_uuids, true )
		&& ! in_array( $factory_attachment_uuid, $incremental_uuids, true ),
	'Incremental article deltas reference synchronized media without repackaging it'
);
$wpdb->delete(
	$factory_change_table,
	array( 'entity_type' => 'post', 'entity_id' => $factory_attachment_id ),
	array( '%s', '%d' )
);
if ( $guest_author_id ) {
	tdss_check(
		in_array( TDSS_State::post_uuid( $guest_author_id ), array_column( $article_build['operations'], 'entity_uuid' ), true ),
		'Co-Authors guest-author entities are included as article dependencies'
	);
}
$menu_term = wp_insert_term(
	'Site Sync Menu Category ' . strtolower( wp_generate_password( 6, false, false ) ),
	'category'
);
$menu_term_id = is_wp_error( $menu_term ) ? 0 : (int) $menu_term['term_id'];
$menu_item_id = wp_insert_post(
	array(
		'post_type'   => 'nav_menu_item',
		'post_status' => 'publish',
		'post_title'  => 'Site Sync Category',
	)
);
update_post_meta( $menu_item_id, '_menu_item_type', 'taxonomy' );
update_post_meta( $menu_item_id, '_menu_item_object_id', $menu_term_id );
update_post_meta( $menu_item_id, '_menu_item_object', 'category' );
$menu_build = $build_method->invoke( null, 0, 1, trailingslashit( $article_storage ), array( $menu_item_id ) );
$menu_term_uuid = $menu_term_id ? (string) get_term_meta( $menu_term_id, '_tdss_entity_uuid', true ) : '';
$menu_post_types = array();
foreach ( $menu_build['operations'] as $menu_operation ) {
	if ( 'post.upsert' === ( $menu_operation['op'] ?? '' ) ) {
		$menu_post_types[] = (string) ( $menu_operation['post']['post_type'] ?? '' );
	}
}
tdss_check(
	'' !== $menu_term_uuid
		&& in_array( $menu_term_uuid, array_column( $menu_build['operations'], 'entity_uuid' ), true )
		&& 'tdss_term:' . $menu_term_uuid === ( $menu_build['operations'][0]['meta']['_menu_item_object_id']['values'][0] ?? '' )
		&& array( 'nav_menu_item' ) === $menu_post_types,
	'Taxonomy menu references include their target term as an export dependency'
);
$source_menu = wp_insert_term(
	'Site Sync Source Menu ' . strtolower( wp_generate_password( 6, false, false ) ),
	'nav_menu'
);
$source_menu_id = is_wp_error( $source_menu ) ? 0 : (int) $source_menu['term_id'];
set_theme_mod( 'nav_menu_locations', array( 'primary' => $source_menu_id ) );
update_option( 'tdss_option_snapshot', array( 'nav_menu_locations' => array() ), false );
$nav_build = $build_method->invoke( null, 1, 2, trailingslashit( $article_storage ), array() );
$nav_option_operation = null;
foreach ( $nav_build['operations'] as $nav_operation ) {
	if ( 'option.set' === ( $nav_operation['op'] ?? '' ) && 'nav_menu_locations' === ( $nav_operation['name'] ?? '' ) ) {
		$nav_option_operation = $nav_operation;
	}
}
tdss_check(
	is_array( $nav_option_operation )
		&& 0 === strpos( (string) ( $nav_option_operation['value']['primary'] ?? '' ), 'tdss_term:' )
		&& in_array(
			substr( (string) $nav_option_operation['value']['primary'], strlen( 'tdss_term:' ) ),
			array_column( $nav_build['operations'], 'entity_uuid' ),
			true
		),
	'Menu locations are exported from the active theme modification as term references'
);
if ( null === $old_nav_menu_locations ) {
	remove_theme_mod( 'nav_menu_locations' );
} else {
	set_theme_mod( 'nav_menu_locations', $old_nav_menu_locations );
}
wp_set_current_user( 1 );
$admin = new TDSS_Admin();
$row_actions = $admin->post_row_actions( array(), get_post( $selected_post_id ) );
tdss_check(
	! empty( $row_actions['tdss_release'] )
		&& false !== strpos( $row_actions['tdss_release'], 'action=tdss_publish_post' ),
	'Post and page lists expose the explicit GitHub delta release action'
);
ob_start();
$admin->render_post_metabox( get_post( $selected_post_id ) );
$metabox = ob_get_clean();
tdss_check(
	false !== strpos( $metabox, 'GitHub Delta-Release erstellen' )
		&& false !== strpos( $metabox, 'action=tdss_publish_post' ),
	'Post editor exposes the explicit GitHub delta release action URL'
);
ob_start();
$admin->render();
$settings = ob_get_clean();
tdss_check(
	false !== strpos( $settings, 'name="clear_github_token"' ),
	'Admin settings expose explicit token removal'
);
wp_trash_post( $selected_post_id );
$build_trash = $build_method->invoke( null, 0, 1, trailingslashit( $article_storage ), array( $selected_post_id ) );
tdss_check(
	'post.delete' === ( $build_trash['operations'][0]['op'] ?? '' ),
	'Article release from trash emits a delete tombstone'
);
wp_delete_post( $selected_post_id, true );
wp_delete_post( $other_post_id, true );
wp_delete_attachment( $factory_attachment_id, true );
$guest_author_id && wp_delete_post( $guest_author_id, true );
$author_term_id && wp_delete_term( $author_term_id, 'author' );
global $wpdb;
$wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}tdss_changes" );
update_option( 'tdss_mode', 'receiver', false );

$slug = 'tdss-test-' . strtolower( wp_generate_password( 8, false, false ) );
$post_uuid = wp_generate_uuid4();
$media_uuid = wp_generate_uuid4();
$relative_path = gmdate( 'Y/m/' ) . $slug . '.png';
$asset_path = trailingslashit( sys_get_temp_dir() ) . $slug . '.png';
$asset_body = "not-a-real-png-" . wp_generate_password( 12, false, false );
file_put_contents( $asset_path, $asset_body );
$asset_hash = hash_file( 'sha256', $asset_path );
$relative_path_2 = gmdate( 'Y/m/' ) . $slug . '-copy.png';
$assets = array(
	array(
		'sha256'       => $asset_hash,
		'relative_path' => $relative_path,
		'size'         => filesize( $asset_path ),
		'mime_type'    => 'image/png',
		'source_path'   => $asset_path,
	)
);
$attachment_operation = array(
	'op'          => 'post.upsert',
	'entity_uuid' => $media_uuid,
	'source_id'   => 1001,
	'revision'    => 1,
	'post'        => array(
		'post_type'      => 'attachment',
		'post_status'    => 'inherit',
		'post_title'     => 'Delta Image',
		'post_name'      => $slug . '-image',
		'post_content'   => '',
		'post_excerpt'   => '',
		'post_date_gmt'  => gmdate( 'Y-m-d H:i:s' ),
		'post_parent'    => 0,
		'parent_uuid'    => '',
		'post_mime_type' => 'image/png',
	),
	'meta' => array(
		'_wp_attached_file' => $relative_path,
	),
	'terms' => array(),
	'asset' => array(
		'sha256'       => $asset_hash,
		'relative_path' => $relative_path,
	),
);
$media_uuid_2 = wp_generate_uuid4();
$attachment_operation_2 = $attachment_operation;
$attachment_operation_2['entity_uuid'] = $media_uuid_2;
$attachment_operation_2['source_id'] = 1003;
$attachment_operation_2['post']['post_name'] = $slug . '-image-copy';
$attachment_operation_2['meta']['_wp_attached_file'] = $relative_path_2;
$attachment_operation_2['asset']['relative_path'] = $relative_path_2;
$guest_uuid = wp_generate_uuid4();
$guest_login = 'tdss-guest-' . strtolower( wp_generate_password( 8, false, false ) );
$guest_term_uuid = wp_generate_uuid4();
$guest_operation = array(
	'op'          => 'post.upsert',
	'entity_uuid' => $guest_uuid,
	'source_id'   => 1004,
	'revision'    => 1,
	'post'        => array(
		'post_type'     => 'guest-author',
		'post_status'   => 'publish',
		'post_title'    => 'Site Sync Guest E2E',
		'post_name'     => 'cap-' . $guest_login,
		'post_content'  => 'Guest author description',
		'post_excerpt'  => '',
		'post_date_gmt' => gmdate( 'Y-m-d H:i:s' ),
		'parent_uuid'   => '',
		'post_mime_type' => '',
	),
	'meta' => array(
		'cap-user_login'    => array( 'single' => true, 'values' => array( $guest_login ) ),
		'cap-display_name'  => array( 'single' => true, 'values' => array( 'Site Sync Guest E2E' ) ),
		'cap-description'   => array( 'single' => true, 'values' => array( 'Synced guest author' ) ),
	),
	'terms' => array(),
	'content_references' => array(),
);
$guest_term_operation = array(
	'op'          => 'term.upsert',
	'entity_uuid' => $guest_term_uuid,
	'revision'    => 1,
	'term'        => array(
		'taxonomy'       => 'author',
		'name'           => 'Site Sync Guest E2E',
		'slug'           => 'cap-' . $guest_login,
		'description'    => '',
		'parent_uuid'    => '',
		'hierarchy_depth' => 0,
	),
);
$post_operation = array(
	'op'          => 'post.upsert',
	'entity_uuid' => $post_uuid,
	'source_id'   => 1002,
	'revision'    => 1,
	'post'        => array(
		'post_type'      => 'post',
		'post_status'    => 'publish',
		'post_title'     => 'Delta First',
		'post_name'      => $slug,
		'post_content'   => '<p>https://source.example/wordpress/original</p><ul><li><input type="checkbox" disabled="disabled" checked="checked" /> complete</li></ul><!-- wp:image {"id":1001} --><figure><img class="wp-image-1001" /></figure><!-- /wp:image -->',
		'post_excerpt'   => 'Delta test',
		'post_date_gmt'  => gmdate( 'Y-m-d H:i:s' ),
		'parent_uuid'    => '',
		'post_mime_type' => '',
	),
	'meta'  => array(
		'_thumbnail_id' => array(
			'single' => true,
			'values' => array( 'tdss_uuid:' . $media_uuid ),
		),
	),
	'terms' => array(
		'author' => array(
			array(
				'uuid'        => $guest_term_uuid,
				'slug'        => 'cap-' . $guest_login,
				'name'        => 'Site Sync Guest E2E',
				'description' => '',
			)
		),
	),
	'content_references' => array(
		array(
			'source_id'   => 1001,
			'entity_uuid' => $media_uuid,
		),
	),
);

$manifest1 = tdss_release( 1, 0, array( $post_operation, $attachment_operation, $attachment_operation_2, $guest_operation, $guest_term_operation ), $assets );
$applied1 = TDSS_Receiver::approve_and_apply( 1 );
tdss_check( ! is_wp_error( $applied1 ), 'Receiver applies the first bootstrap delta' );
tdss_check( 1 === (int) get_option( 'tdss_receiver_revision' ), 'Receiver advances to revision one' );
$post_id = (int) get_posts(
	array(
		'name'        => $slug,
		'post_type'   => 'post',
		'post_status' => 'any',
		'numberposts' => 1,
		'fields'      => 'ids',
	)
)[0];
tdss_check( $post_id > 0, 'Bootstrap creates one target post' );
tdss_check( false !== strpos( get_post_field( 'post_content', $post_id ), untrailingslashit( site_url( '/' ) ) ), 'Source URLs are rewritten on the target' );
$thumbnail_id = (int) get_post_thumbnail_id( $post_id );
tdss_check( $thumbnail_id > 0, 'Referenced media UUID is mapped to the target attachment' );
tdss_check(
	false !== strpos( get_post_field( 'post_content', $post_id ), 'wp-image-' . $thumbnail_id ),
	'Gutenberg content media IDs are rewritten to the target attachment'
);
tdss_check(
	false !== strpos( get_post_field( 'post_content', $post_id ), '<input ' )
		&& false !== strpos( get_post_field( 'post_content', $post_id ), 'type="checkbox"' ),
	'Task-list checkbox markup survives receiver sanitization'
);
$remote_guest_id = (int) $wpdb->get_var(
	$wpdb->prepare(
		"SELECT remote_id FROM {$wpdb->prefix}tdss_entities WHERE entity_type = 'post' AND source_uuid = %s",
		$guest_uuid
	)
);
tdss_check(
	$remote_guest_id > 0
		&& 'guest-author' === get_post_type( $remote_guest_id )
		&& $guest_login === get_post_meta( $remote_guest_id, 'cap-user_login', true ),
	'Co-Authors guest-author is imported with its canonical login metadata'
);
tdss_check(
	! is_wp_error( wp_get_object_terms( $post_id, 'author' ) )
		&& count( wp_get_object_terms( $post_id, 'author' ) ) > 0,
	'Co-Authors author relationship is applied to the target post'
);
if ( function_exists( 'get_coauthors' ) ) {
	$coauthors = get_coauthors( $post_id );
	tdss_check(
		count( $coauthors ) > 0
			&& in_array( $guest_login, array_map( static function ( $coauthor ) {
				return (string) ( $coauthor->user_login ?? '' );
			}, $coauthors ), true ),
		'Co-Authors guest entity exists before the relationship is applied'
	);
}
$upload = wp_upload_dir();
tdss_check( is_file( trailingslashit( $upload['basedir'] ) . $relative_path ), 'Changed upload blob is installed' );
tdss_check( is_file( trailingslashit( $upload['basedir'] ) . $relative_path_2 ), 'Identical blobs are installed at every manifest path' );

$post_operation['revision'] = 2;
$post_operation['post']['post_title'] = 'Delta Updated';
$post_operation['post']['post_content'] = '<p>updated through revision two</p>';
tdss_release( 2, 1, array( $post_operation ) );
$applied2 = TDSS_Receiver::approve_and_apply( 2 );
tdss_check( ! is_wp_error( $applied2 ), 'Receiver applies a sequential delta update' );
tdss_check( $post_id === (int) get_posts(
	array(
		'name'        => $slug,
		'post_type'   => 'post',
		'post_status' => 'any',
		'numberposts' => 1,
		'fields'      => 'ids',
	)
)[0], 'Update reuses the same target post instead of duplicating it' );
tdss_check( 'Delta Updated' === get_post_field( 'post_title', $post_id ), 'Updated title is applied' );

tdss_release(
	3,
	2,
	array(
		array(
			'op'          => 'post.delete',
			'entity_uuid' => $post_uuid,
			'revision'    => 3,
		)
	)
);
$applied3 = TDSS_Receiver::approve_and_apply( 3 );
tdss_check( ! is_wp_error( $applied3 ), 'Receiver applies a tombstone revision' );
tdss_check( 'trash' === get_post_status( $post_id ), 'Delete revision trashes the existing post' );

$rollback_operation = $post_operation;
$rollback_operation['revision'] = 4;
$rollback_operation['post']['post_title'] = 'Rollback me';
tdss_release(
	4,
	3,
	array(
		$rollback_operation,
		array(
			'op'       => 'option.set',
			'name'     => 'siteurl',
			'value'    => 'https://forbidden.example',
			'revision' => 4,
		)
	)
);
$blocked_apply = TDSS_Receiver::approve_and_apply( 4 );
tdss_check( is_wp_error( $blocked_apply ), 'A blocked operation aborts the whole delta apply' );
tdss_check( 3 === (int) get_option( 'tdss_receiver_revision' ), 'Failed apply does not advance receiver revision' );
tdss_check( 'Delta Updated' === get_post_field( 'post_title', $post_id ), 'Rollback restores the previous post state' );

$post_operation['revision'] = 4;
$post_operation['meta'] = array();
$post_operation['post']['post_title'] = 'Delta Restored';
tdss_release( 4, 3, array( $post_operation ) );
$applied4 = TDSS_Receiver::approve_and_apply( 4 );
tdss_check( ! is_wp_error( $applied4 ), 'Failed revision can be retried after a corrected release' );
tdss_check( 'Delta Restored' === get_post_field( 'post_title', $post_id ), 'Restore revision updates the same post' );
tdss_check( 0 === (int) get_post_thumbnail_id( $post_id ), 'Removed allowed metadata is reconciled on the receiver' );

$receiver_menu_uuid = wp_generate_uuid4();
tdss_release(
	5,
	4,
	array(
		array(
			'op'          => 'term.upsert',
			'entity_uuid' => $receiver_menu_uuid,
			'revision'    => 5,
			'term'        => array(
				'taxonomy'       => 'nav_menu',
				'name'           => 'Site Sync Receiver Menu',
				'slug'           => 'site-sync-receiver-menu',
				'description'    => '',
				'parent_uuid'    => '',
				'hierarchy_depth' => 0,
			),
		),
		array(
			'op'       => 'option.set',
			'name'     => 'page_on_front',
			'value'    => 'tdss_uuid:' . $post_uuid,
			'revision' => 5,
		),
		array(
			'op'       => 'option.set',
			'name'     => 'nav_menu_locations',
			'value'    => array( 'primary' => 'tdss_term:' . $receiver_menu_uuid ),
			'revision' => 5,
		),
	)
);
$applied5 = TDSS_Receiver::approve_and_apply( 5 );
tdss_check( ! is_wp_error( $applied5 ), 'Receiver applies an option delta with post UUID resolution' );
tdss_check( $post_id === (int) get_option( 'page_on_front' ), 'Front-page option uses the mapped target post ID' );
$receiver_menu_id = (int) get_theme_mod( 'nav_menu_locations' )['primary'];
tdss_check(
	$receiver_menu_id > 0
		&& 'nav_menu' === get_term( $receiver_menu_id )->taxonomy,
	'Receiver stores menu locations in the active theme modification'
);

$bad_package = array(
	'schema_version' => TDSS_Package::SCHEMA,
	'site_uuid'      => 'site-' . wp_generate_uuid4(),
	'revision'       => 4,
	'base_revision'  => 3,
	'operation_hash' => hash( 'sha256', '{}' ),
	'assets'         => array(),
	'signature'      => 'sha256=invalid',
);
tdss_check( false === TDSS_Package::verify_signature( $bad_package, (string) get_option( 'tdss_signature_secret', '' ) ), 'Invalid manifest signatures are rejected' );

wp_delete_post( $post_id, true );
wp_delete_post( $thumbnail_id, true );
$second_attachment_id = (int) $wpdb->get_var(
	$wpdb->prepare(
		"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_tdss_entity_uuid' AND meta_value = %s LIMIT 1",
		$media_uuid_2
	)
);
$second_attachment_id && wp_delete_post( $second_attachment_id, true );
wp_delete_post( $remote_guest_id, true );
@unlink( trailingslashit( $upload['basedir'] ) . $relative_path );
@unlink( trailingslashit( $upload['basedir'] ) . $relative_path_2 );
@unlink( $asset_path );
delete_option( 'tdss_mode' );
delete_option( 'tdss_signature_secret' );
delete_option( 'tdss_receiver_revision' );
delete_option( 'tdss_expected_source_uuid' );
delete_option( 'tdss_allowed_post_types' );
delete_option( 'tdss_allowed_taxonomies' );
delete_option( 'tdss_allowed_meta_keys' );
delete_option( 'tdss_allowed_options' );
delete_option( 'tdss_policy_version' );
update_option( 'page_on_front', $old_page_on_front, false );
if ( null === $old_nav_menu_locations ) {
	remove_theme_mod( 'nav_menu_locations' );
} else {
	set_theme_mod( 'nav_menu_locations', $old_nav_menu_locations );
}
global $wpdb;
$wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}tdss_entities" );
$wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}tdss_releases" );
$wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}tdss_changes" );

echo "{$checks} site sync checks passed." . PHP_EOL;
