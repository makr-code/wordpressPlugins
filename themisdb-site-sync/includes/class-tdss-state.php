<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TDSS_State {
	const SCHEMA_VERSION = 1;
	const POLICY_VERSION = 5;

	public static function activate() {
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$changes = $wpdb->prefix . 'tdss_changes';
		$entities = $wpdb->prefix . 'tdss_entities';
		$releases = $wpdb->prefix . 'tdss_releases';

		dbDelta(
			"CREATE TABLE {$changes} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				entity_type varchar(32) NOT NULL,
				entity_id bigint(20) unsigned NOT NULL DEFAULT 0,
				entity_uuid varchar(64) NOT NULL DEFAULT '',
				action varchar(16) NOT NULL,
				changed_at datetime NOT NULL,
				processed_revision bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY entity_change (entity_type, entity_id),
				KEY processed_revision (processed_revision)
			) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$entities} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				entity_type varchar(32) NOT NULL,
				source_uuid varchar(64) NOT NULL,
				remote_id bigint(20) unsigned NOT NULL DEFAULT 0,
				last_revision bigint(20) unsigned NOT NULL DEFAULT 0,
				entity_hash varchar(64) NOT NULL DEFAULT '',
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY source_entity (entity_type, source_uuid),
				KEY remote_id (remote_id)
			) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$releases} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				revision bigint(20) unsigned NOT NULL,
				base_revision bigint(20) unsigned NOT NULL,
				release_tag varchar(191) NOT NULL,
				asset_name varchar(191) NOT NULL DEFAULT '',
				asset_sha256 varchar(64) NOT NULL DEFAULT '',
				package_path text NOT NULL,
				status varchar(32) NOT NULL,
				error text NOT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY release_revision (revision),
				UNIQUE KEY release_tag (release_tag)
			) {$charset};"
		);

		add_option( 'tdss_schema_version', self::SCHEMA_VERSION, '', 'no' );
	}

	public static function init() {
		self::ensure_site_uuid();
		self::migrate_policy_defaults();
		add_action( 'save_post', array( __CLASS__, 'record_post_change' ), 20, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'record_post_delete' ), 20, 2 );
		add_action( 'trashed_post', array( __CLASS__, 'record_post_delete' ), 20, 2 );
		add_action( 'untrashed_post', array( __CLASS__, 'record_post_restore' ), 20, 2 );
		add_action( 'saved_term', array( __CLASS__, 'record_term_change' ), 20, 4 );
		add_action( 'pre_delete_term', array( __CLASS__, 'record_term_delete' ), 20, 2 );
		add_action( 'wp_update_nav_menu', array( __CLASS__, 'record_menu_change' ), 20, 2 );
	}

	private static function migrate_policy_defaults() {
		if ( (int) get_option( 'tdss_policy_version', 0 ) >= self::POLICY_VERSION ) {
			return;
		}
		$additions = array(
			'tdss_allowed_post_types' => array(
				'guest-author',
			),
			'tdss_allowed_taxonomies' => array(
				'author',
			),
			'tdss_allowed_options' => array(
				'blogname',
				'show_on_front',
			),
			'tdss_allowed_meta_keys' => array(
				'themisdb_author',
				'themisdb_coauthors',
				'tv3_ai_coauthors',
				'themisdb_ai_coauthors',
				'coauthors',
				'themisdb_date',
				'themisdb_created_at',
				'themisdb_modified_at',
				'themisdb_published_at',
				'themisdb_language',
				'themisdb_source_path',
				'themisdb_source_origin',
				'themisdb_document_hash',
				'themisdb_raw_markdown',
				'themisdb_related_docs',
				'themisdb_relation_graph',
				'themisdb_custom_taxonomies',
				'themisdb_document_metadata',
				'tv3_quality_score',
				'tv3_impact_score',
				'tv3_readability_score',
				'tv3_fidelity_score',
				'tv3_quality_summary',
				'cap-user_login',
				'cap-user_email',
				'cap-display_name',
				'cap-first_name',
				'cap-last_name',
				'cap-website',
				'cap-description',
			),
		);
		foreach ( $additions as $option => $required ) {
			$current = get_option( $option, false );
			if ( false === $current || ! is_array( $current ) ) {
				continue;
			}
			update_option(
				$option,
				array_values( array_unique( array_merge( array_map( 'strval', $current ), $required ) ) ),
				false
			);
		}
		update_option( 'tdss_policy_version', self::POLICY_VERSION, false );
	}

	public static function uninstall() {
		global $wpdb;
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}tdss_changes" );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}tdss_entities" );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}tdss_releases" );

		delete_post_meta_by_key( '_tdss_entity_uuid' );
		$wpdb->delete( $wpdb->termmeta, array( 'meta_key' => '_tdss_entity_uuid' ), array( '%s' ) );
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'tdss\\_%' ESCAPE '\\\\'" );
	}

	public static function mode() {
		return sanitize_key( (string) get_option( 'tdss_mode', 'disabled' ) );
	}

	public static function ensure_site_uuid() {
		$uuid = (string) get_option( 'tdss_site_uuid', '' );
		if ( '' === $uuid ) {
			$uuid = wp_generate_uuid4();
			update_option( 'tdss_site_uuid', $uuid, false );
		}
		return $uuid;
	}

	public static function post_uuid( $post_id ) {
		$post_id = (int) $post_id;
		$uuid = (string) get_post_meta( $post_id, '_tdss_entity_uuid', true );
		if ( '' === $uuid ) {
			$uuid = wp_generate_uuid4();
			update_post_meta( $post_id, '_tdss_entity_uuid', $uuid );
		}
		return $uuid;
	}

	public static function allowed_post_types() {
		$types = (array) get_option(
			'tdss_allowed_post_types',
			array( 'post', 'page', 'attachment', 'video', 'screencast', 'tutorial', 'announcement', 'pod_episode', 'wp_navigation', 'nav_menu_item', 'guest-author' )
		);
		return array_values( array_filter( array_map( 'sanitize_key', $types ) ) );
	}

	public static function allowed_options() {
		$options = (array) get_option(
			'tdss_allowed_options',
			array( 'blogname', 'blogdescription', 'show_on_front', 'page_on_front', 'page_for_posts', 'nav_menu_locations' )
		);
		return array_values( array_filter( array_map( 'sanitize_text_field', $options ) ) );
	}

	public static function allowed_taxonomies() {
		$taxonomies = (array) get_option(
			'tdss_allowed_taxonomies',
			array(
				'category',
				'post_tag',
				'nav_menu',
				'themisdb_feature',
				'themisdb_usecase',
				'themisdb_industry',
				'themisdb_techspec',
				'author',
			)
		);
		return array_values( array_filter( array_map( 'sanitize_key', $taxonomies ) ) );
	}

	public static function allowed_meta_patterns() {
		$patterns = (array) get_option(
			'tdss_allowed_meta_keys',
			array(
				'_thumbnail_id',
				'_wp_attached_file',
				'_wp_attachment_metadata',
				'_menu_item_type',
				'_menu_item_menu_item_parent',
				'_menu_item_object_id',
				'_menu_item_object',
				'_menu_item_url',
				'_menu_item_target',
				'_menu_item_classes',
				'_menu_item_xfn',
				'themisdb_author',
				'themisdb_coauthors',
				'tv3_ai_coauthors',
				'themisdb_ai_coauthors',
				'coauthors',
				'themisdb_date',
				'themisdb_created_at',
				'themisdb_modified_at',
				'themisdb_published_at',
				'themisdb_language',
				'themisdb_source_path',
				'themisdb_source_origin',
				'themisdb_document_hash',
				'themisdb_raw_markdown',
				'themisdb_related_docs',
				'themisdb_relation_graph',
				'themisdb_custom_taxonomies',
				'themisdb_document_metadata',
				'tv3_quality_score',
				'tv3_impact_score',
				'tv3_readability_score',
				'tv3_fidelity_score',
				'tv3_quality_summary',
				'cap-user_login',
				'cap-user_email',
				'cap-display_name',
				'cap-first_name',
				'cap-last_name',
				'cap-website',
				'cap-description',
			)
		);
		return array_values( array_filter( array_map( 'sanitize_text_field', $patterns ) ) );
	}

	public static function option_allowed( $name ) {
		foreach ( self::allowed_options() as $pattern ) {
			if ( '*' === substr( $pattern, -1 ) ) {
				if ( 0 === strpos( $name, substr( $pattern, 0, -1 ) ) ) {
					return true;
				}
			} elseif ( $name === $pattern ) {
				return true;
			}
		}
		return false;
	}

	public static function meta_allowed( $name ) {
		foreach ( self::allowed_meta_patterns() as $pattern ) {
			if ( '*' === substr( $pattern, -1 ) ) {
				if ( 0 === strpos( $name, substr( $pattern, 0, -1 ) ) ) {
					return true;
				}
			} elseif ( $name === $pattern ) {
				return true;
			}
		}
		return false;
	}

	public static function storage_dir() {
		if ( defined( 'THEMISDB_SITE_SYNC_STORAGE_DIR' ) ) {
			$dir = (string) THEMISDB_SITE_SYNC_STORAGE_DIR;
			if ( ! path_is_absolute( $dir ) ) {
				$dir = wp_normalize_path( $dir );
			}
		} else {
			$upload = wp_upload_dir();
			$dir = trailingslashit( $upload['basedir'] ) . 'themisdb-site-sync';
		}
		return untrailingslashit( $dir );
	}

	public static function ensure_storage() {
		$dir = self::storage_dir();
		if ( '' === $dir || ! path_is_absolute( $dir ) ) {
			return new WP_Error( 'tdss_storage_invalid', 'Site-Sync-Speicherpfad muss absolut sein.' );
		}
		if ( ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'tdss_storage_create_failed', 'Site-Sync-Speicher konnte nicht erstellt werden.' );
		}

		$web_root = trailingslashit( wp_normalize_path( (string) realpath( ABSPATH ) ) );
		$real_dir = trailingslashit( wp_normalize_path( (string) realpath( $dir ) ) );
		if ( 'production' === wp_get_environment_type() && 0 === strpos( $real_dir, $web_root ) ) {
			return new WP_Error( 'tdss_storage_public', 'Produktions-Site-Sync-Speicher muss ausserhalb des Webroots liegen.' );
		}

		$htaccess = trailingslashit( $dir ) . '.htaccess';
		if ( ! is_file( $htaccess ) ) {
			file_put_contents( $htaccess, "Require all denied\nDeny from all\n" );
		}
		return $dir;
	}

	public static function record_post_change( $post_id, $post, $update ) {
		$post_id = (int) $post_id;
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( 'source' !== self::mode() || ! $post instanceof WP_Post || ! in_array( $post->post_type, self::allowed_post_types(), true ) ) {
			return;
		}
		self::record_change( 'post', $post_id, self::post_uuid( $post_id ), 'upsert' );
	}

	public static function record_post_delete( $post_id, $post = null ) {
		$post_id = (int) $post_id;
		if ( 'source' !== self::mode() ) {
			return;
		}
		$post = $post instanceof WP_Post ? $post : get_post( $post_id );
		if ( ! $post || ! in_array( $post->post_type, self::allowed_post_types(), true ) ) {
			return;
		}
		self::record_change( 'post', $post_id, self::post_uuid( $post_id ), 'delete' );
	}

	public static function record_post_restore( $post_id, $post = null ) {
		self::record_post_change( (int) $post_id, $post instanceof WP_Post ? $post : get_post( $post_id ), true );
	}

	public static function record_term_change( $term_id, $tt_id = 0, $taxonomy = '', $update = false ) {
		if ( 'source' !== self::mode() ) {
			return;
		}
		$term = get_term( (int) $term_id, (string) $taxonomy );
		if ( ! $term || is_wp_error( $term ) ) {
			return;
		}
		$uuid = (string) get_term_meta( (int) $term_id, '_tdss_entity_uuid', true );
		if ( '' === $uuid ) {
			$uuid = wp_generate_uuid4();
			update_term_meta( (int) $term_id, '_tdss_entity_uuid', $uuid );
		}
		self::record_change( 'term', (int) $term_id, $uuid, 'upsert' );
	}

	public static function record_term_delete( $term_id, $taxonomy = '' ) {
		if ( 'source' !== self::mode() ) {
			return;
		}
		$uuid = (string) get_term_meta( (int) $term_id, '_tdss_entity_uuid', true );
		self::record_change( 'term', (int) $term_id, '' === $uuid ? (string) $term_id : $uuid, 'delete' );
	}

	public static function record_menu_change( $menu_id ) {
		if ( 'source' === self::mode() ) {
			self::record_term_change( (int) $menu_id, 'nav_menu' );
		}
	}

	public static function record_change( $entity_type, $entity_id, $entity_uuid, $action ) {
		global $wpdb;
		$table = $wpdb->prefix . 'tdss_changes';
		$wpdb->replace(
			$table,
			array(
				'entity_type'       => sanitize_key( $entity_type ),
				'entity_id'         => (int) $entity_id,
				'entity_uuid'       => sanitize_text_field( $entity_uuid ),
				'action'            => sanitize_key( $action ),
				'changed_at'        => current_time( 'mysql' ),
				'processed_revision' => 0,
			),
			array( '%s', '%d', '%s', '%s', '%s', '%d' )
		);
	}

	public static function release_rows( $status = '' ) {
		global $wpdb;
		$table = $wpdb->prefix . 'tdss_releases';
		if ( '' !== $status ) {
			return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = %s ORDER BY revision DESC", $status ), ARRAY_A );
		}
		return $wpdb->get_results( "SELECT * FROM {$table} ORDER BY revision DESC LIMIT 100", ARRAY_A );
	}
}
