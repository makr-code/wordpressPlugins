<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TDSS_Exporter {
	const LOCK_FILE = 'export.lock';

	public static function publish_delta( $post_ids = array() ) {
		$post_ids = array_values( array_unique( array_map( 'absint', (array) $post_ids ) ) );
		if ( 'source' !== TDSS_State::mode() ) {
			return new WP_Error( 'tdss_mode_source', 'Source-Modus ist fuer den Export erforderlich.' );
		}
		$repository = sanitize_text_field( (string) get_option( 'tdss_repository', '' ) );
		$token = (string) get_option( 'tdss_github_token', '' );
		$secret = trim( (string) get_option( 'tdss_signature_secret', '' ) );
		if ( strlen( $secret ) < 32 ) {
			return new WP_Error( 'tdss_secret_invalid', 'Das Signatur-Secret muss mindestens 32 Zeichen lang sein.' );
		}
		$github = new TDSS_GitHub( $repository, $token );
		if ( ! $github->validate() || '' === trim( $token ) ) {
			return new WP_Error( 'tdss_github_config', 'GitHub-Repository und Token sind erforderlich.' );
		}

		$storage = TDSS_State::ensure_storage();
		if ( is_wp_error( $storage ) ) {
			return $storage;
		}
		$lock_path = trailingslashit( $storage ) . self::LOCK_FILE;
		$lock = fopen( $lock_path, 'c' );
		if ( ! $lock || ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
			if ( $lock ) {
				fclose( $lock );
			}
			return new WP_Error( 'tdss_export_locked', 'Es laeuft bereits ein Delta-Export.' );
		}

		try {
			$base_revision = (int) get_option( 'tdss_source_revision', 0 );
			$revision = $base_revision + 1;
			$pending = get_option( 'tdss_pending_export', array() );
			if (
				is_array( $pending )
				&& (int) ( $pending['revision'] ?? 0 ) === $revision
				&& (array) ( $pending['post_ids'] ?? array() ) !== $post_ids
			) {
				return new WP_Error( 'tdss_export_pending', 'Ein anderer Delta-Release fuer diese Revision wartet noch auf Abschluss.' );
			}
			if (
				is_array( $pending )
				&& (int) ( $pending['revision'] ?? 0 ) === $revision
				&& (array) ( $pending['post_ids'] ?? array() ) === $post_ids
				&& is_file( (string) ( $pending['package']['zip_path'] ?? '' ) )
			) {
				$package = $pending['package'];
				$built = array(
					'change_ids' => (array) ( $pending['change_ids'] ?? array() ),
					'option_snapshot' => (array) ( $pending['option_snapshot'] ?? array() ),
					'operations' => array_fill( 0, (int) ( $pending['operation_count'] ?? 0 ), array() ),
					'assets' => array_fill( 0, (int) ( $pending['asset_count'] ?? 0 ), array() ),
				);
			} else {
				$work_dir = trailingslashit( $storage ) . 'build-' . wp_generate_password( 10, false, false );
				wp_mkdir_p( $work_dir );
				$built = self::build_operations( $base_revision, $revision, $work_dir, $post_ids );
				if ( is_wp_error( $built ) ) {
					self::remove_directory( $work_dir );
					return $built;
				}
				if ( empty( $built['operations'] ) ) {
					self::remove_directory( $work_dir );
					return new WP_Error( 'tdss_delta_empty', 'Seit der letzten Revision wurden keine freigegebenen Aenderungen gefunden.' );
				}

				$manifest = array(
					'schema_version' => TDSS_Package::SCHEMA,
					'site_uuid'      => TDSS_State::ensure_site_uuid(),
					'revision'       => $revision,
					'base_revision'  => $base_revision,
					'kind'           => ! empty( $post_ids ) ? 'article' : ( 0 === $base_revision ? 'bootstrap' : 'delta' ),
					'created_at'     => gmdate( 'c' ),
					'source_home'    => untrailingslashit( home_url( '/' ) ),
					'source_site'    => untrailingslashit( site_url( '/' ) ),
					'wp_version'     => get_bloginfo( 'version' ),
					'plugin_version' => TDSS_VERSION,
					'operation_hash' => hash( 'sha256', TDSS_Package::canonical( $built['operations'] ) ),
					'assets'         => array_values( $built['asset_manifest'] ),
				);
				$manifest['signature'] = TDSS_Package::sign( $manifest, $secret );

				$package = TDSS_Package::create( $work_dir, $built['operations'], $built['assets'], $manifest );
				self::remove_directory( $work_dir );
				if ( is_wp_error( $package ) ) {
					return $package;
				}
				update_option(
					'tdss_pending_export',
					array(
						'revision'        => $revision,
						'package'         => $package,
						'change_ids'      => $built['change_ids'],
						'option_snapshot' => $built['option_snapshot'],
						'operation_count' => count( $built['operations'] ),
						'asset_count'     => count( $built['assets'] ),
						'post_ids'        => $post_ids,
					),
					false
				);
			}

			$release = $github->create_or_resume_release(
				$revision,
				$package['zip_path'],
				$package['zip_name'],
				$package['sha256']
			);
			if ( is_wp_error( $release ) ) {
				return $release;
			}

			self::store_release(
				$revision,
				$base_revision,
				(string) ( $release['tag_name'] ?? 'site-delta/v' . $revision ),
				$package['zip_name'],
				$package['sha256'],
				$package['zip_path']
			);
			update_option( 'tdss_source_revision', $revision, false );
			update_option( 'tdss_last_export_at', gmdate( 'c' ), false );
			self::mark_changes_processed( $built['change_ids'], $revision );
			update_option( 'tdss_option_snapshot', $built['option_snapshot'], false );
			delete_option( 'tdss_pending_export' );
			return array(
				'revision'      => $revision,
				'base_revision' => $base_revision,
				'tag'           => (string) ( $release['tag_name'] ?? '' ),
				'asset'         => $package['zip_name'],
				'sha256'        => $package['sha256'],
				'operations'    => count( $built['operations'] ),
				'assets'        => count( $built['assets'] ),
			);
		} finally {
			flock( $lock, LOCK_UN );
			fclose( $lock );
		}
	}

	public static function publish_post_delta( $post_id ) {
		$post = get_post( (int) $post_id );
		if ( ! $post || ! in_array( $post->post_type, TDSS_State::allowed_post_types(), true ) ) {
			return new WP_Error( 'tdss_post_not_allowed', 'Dieser Post-Typ ist nicht fuer Site Sync freigegeben.' );
		}
		$action = 'trash' === $post->post_status ? 'delete' : 'upsert';
		TDSS_State::record_change( 'post', (int) $post_id, TDSS_State::post_uuid( (int) $post_id ), $action );
		return self::publish_delta( array( (int) $post_id ) );
	}

	public static function test_github() {
		$github = new TDSS_GitHub(
			(string) get_option( 'tdss_repository', '' ),
			(string) get_option( 'tdss_github_token', '' )
		);
		if ( ! $github->validate() ) {
			return new WP_Error( 'tdss_repository_invalid', 'GitHub-Repository ist ungueltig.' );
		}
		return $github->test_connection();
	}

	private static function build_operations( $base_revision, $revision, $work_dir, $selected_post_ids = array() ) {
		global $wpdb;
		$change_table = $wpdb->prefix . 'tdss_changes';
		$change_ids = array();
		$changes = array();
		$is_bootstrap = 0 === (int) $base_revision && empty( $selected_post_ids );
		$posts = array();
		$terms = array();

		if ( ! empty( $selected_post_ids ) ) {
			foreach ( $selected_post_ids as $post_id ) {
				$post = get_post( $post_id );
				if ( ! $post || ! in_array( $post->post_type, TDSS_State::allowed_post_types(), true ) ) {
					continue;
				}
				$change = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT id, action FROM {$change_table} WHERE entity_type = 'post' AND entity_id = %d AND processed_revision = 0",
						$post_id
					),
					ARRAY_A
				);
				$changes[] = array(
					'id'          => (int) ( $change['id'] ?? 0 ),
					'entity_type' => 'post',
					'entity_id'   => $post_id,
					'entity_uuid' => TDSS_State::post_uuid( $post_id ),
					'action'      => sanitize_key( (string) ( $change['action'] ?? ( 'trash' === $post->post_status ? 'delete' : 'upsert' ) ) ),
				);
			}
		} elseif ( $is_bootstrap ) {
			$query = new WP_Query(
				array(
					'post_type'      => TDSS_State::allowed_post_types(),
					'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future', 'inherit' ),
					'posts_per_page' => -1,
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'fields'         => 'ids',
					'no_found_rows'  => true,
				)
			);
			foreach ( $query->posts as $post_id ) {
				$changes[] = array(
					'id'          => 0,
					'entity_type' => 'post',
					'entity_id'   => (int) $post_id,
					'entity_uuid' => TDSS_State::post_uuid( (int) $post_id ),
					'action'      => 'upsert',
				);
			}
			$taxonomies = self::allowed_taxonomies();
			$bootstrap_terms = get_terms(
				array(
					'taxonomy'   => $taxonomies,
					'hide_empty' => false,
				)
			);
			foreach ( (array) $bootstrap_terms as $term ) {
				if ( is_wp_error( $term ) || ! $term instanceof WP_Term ) {
					continue;
				}
				$changes[] = array(
					'id'          => 0,
					'entity_type' => 'term',
					'entity_id'   => (int) $term->term_id,
					'entity_uuid' => self::term_uuid( $term ),
					'action'      => 'upsert',
				);
			}
		} else {
			$changes = (array) $wpdb->get_results(
				$wpdb->prepare( "SELECT * FROM {$change_table} WHERE processed_revision = 0 ORDER BY id ASC", array() ),
				ARRAY_A
			);
		}

		$assets = array();
		$asset_manifest = array();
		$seen_posts = array();
		$seen_terms = array();
		$operations = array();

		foreach ( $changes as $change ) {
			$change_id = (int) ( $change['id'] ?? 0 );
			if ( $change_id > 0 ) {
				$change_ids[] = $change_id;
			}
			$type = (string) ( $change['entity_type'] ?? '' );
			$id = (int) ( $change['entity_id'] ?? 0 );
			$uuid = (string) ( $change['entity_uuid'] ?? '' );
			$action = (string) ( $change['action'] ?? 'upsert' );

			if ( 'post' === $type ) {
				$post = get_post( $id );
				if ( 'delete' === $action || ! $post ) {
					$operations[] = array(
						'op'          => 'post.delete',
						'entity_uuid' => $uuid,
						'revision'    => $revision,
					);
					$seen_posts[ $id ] = true;
					continue;
				}
				self::collect_post_operation(
					$post,
					$revision,
					$operations,
					$assets,
					$asset_manifest,
					$seen_posts
				);
			} elseif ( 'term' === $type ) {
				$term = get_term( $id );
				if ( 'delete' === $action || ! $term || is_wp_error( $term ) ) {
					$operations[] = array(
						'op'          => 'term.delete',
						'entity_uuid' => $uuid,
						'revision'    => $revision,
					);
					continue;
				}
				self::collect_term_operation( $term, $revision, $operations, $seen_terms );
			}
		}

		$dependency_queue = array();
		foreach ( $operations as $operation ) {
			if ( 'post.upsert' !== ( $operation['op'] ?? '' ) ) {
				continue;
			}
			$post = get_post( (int) ( $operation['source_id'] ?? 0 ) );
			if ( ! $post ) {
				continue;
			}
			foreach ( self::dependency_post_ids( $post ) as $dependency_id ) {
				if ( self::dependency_needs_operation( (int) $dependency_id, $base_revision ) ) {
					$dependency_queue[] = (int) $dependency_id;
				}
			}
			$post_terms = wp_get_object_terms(
				$post->ID,
				array_values(
					array_intersect(
						get_object_taxonomies( $post->post_type ),
						TDSS_State::allowed_taxonomies()
					)
				)
			);
			foreach ( is_wp_error( $post_terms ) ? array() : $post_terms as $term ) {
				if ( $term instanceof WP_Term ) {
					self::collect_term_tree( $term, $revision, $operations, $seen_terms );
				}
			}
			if ( 'nav_menu_item' === $post->post_type && 'taxonomy' === (string) get_post_meta( $post->ID, '_menu_item_type', true ) ) {
				$term_id = (int) get_post_meta( $post->ID, '_menu_item_object_id', true );
				$taxonomy = sanitize_key( (string) get_post_meta( $post->ID, '_menu_item_object', true ) );
				$menu_term = $term_id && $taxonomy ? get_term( $term_id, $taxonomy ) : null;
				if ( $menu_term instanceof WP_Term ) {
					self::collect_term_tree( $menu_term, $revision, $operations, $seen_terms );
				}
			}
		}
		$dependency_queue = array_values( array_unique( array_filter( $dependency_queue ) ) );
		for ( $index = 0; $index < count( $dependency_queue ); $index++ ) {
			$dependency = get_post( (int) $dependency_queue[ $index ] );
			if ( ! $dependency ) {
				continue;
			}
			self::collect_post_operation(
				$dependency,
				$revision,
				$operations,
				$assets,
				$asset_manifest,
				$seen_posts
			);
			foreach ( self::dependency_post_ids( $dependency ) as $dependency_id ) {
				if (
					self::dependency_needs_operation( (int) $dependency_id, $base_revision )
					&& ! in_array( (int) $dependency_id, $dependency_queue, true )
				) {
					$dependency_queue[] = (int) $dependency_id;
				}
			}
		}

		$current_options = (array) get_option( 'tdss_option_snapshot', array() );
		if ( empty( $selected_post_ids ) ) {
			$current_options = array();
			foreach ( TDSS_State::allowed_options() as $name ) {
				$current_options[ $name ] = 'nav_menu_locations' === $name
					? get_theme_mod( 'nav_menu_locations', array() )
					: get_option( $name );
			}
		}
		$old_options = (array) get_option( 'tdss_option_snapshot', array() );
		foreach ( $current_options as $name => $value ) {
			if ( 'nav_menu_locations' === $name && is_array( $value ) ) {
				foreach ( $value as $menu_id ) {
					$menu_term = get_term( (int) $menu_id, 'nav_menu' );
					if ( $menu_term instanceof WP_Term ) {
						self::collect_term_tree( $menu_term, $revision, $operations, $seen_terms );
					}
				}
			}
			$old_hash = hash( 'sha256', TDSS_Package::canonical( $old_options[ $name ] ?? null ) );
			$new_hash = hash( 'sha256', TDSS_Package::canonical( $value ) );
			if ( ! isset( $old_options[ $name ] ) || $old_hash !== $new_hash ) {
				$operations[] = array(
					'op'       => 'option.set',
					'name'     => $name,
					'value'    => self::export_option_value( $name, $value ),
					'revision' => $revision,
				);
			}
		}

		return array(
			'operations'     => array_values( $operations ),
			'assets'         => array_values( $assets ),
			'asset_manifest' => array_values( $asset_manifest ),
			'change_ids'     => array_values( array_unique( $change_ids ) ),
			'option_snapshot' => $current_options,
		);
	}

	private static function collect_post_operation( $post, $revision, &$operations, &$assets, &$asset_manifest, &$seen ) {
		$post_id = (int) $post->ID;
		if ( ! empty( $seen[ $post_id ] ) ) {
			return;
		}
		$seen[ $post_id ] = true;
		$meta = array();
		foreach ( get_post_meta( $post_id ) as $key => $values ) {
			if ( ! TDSS_State::meta_allowed( $key ) ) {
				continue;
			}
			$values = array_map( 'maybe_unserialize', $values );
			foreach ( $values as $index => $value ) {
				$values[ $index ] = self::export_meta_value( $key, $value, $post_id );
			}
			$meta[ $key ] = array(
				'single' => 1 === count( $values ),
				'values' => $values,
			);
		}

		$terms = array();
		foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
			if ( ! in_array( $taxonomy, TDSS_State::allowed_taxonomies(), true ) ) {
				continue;
			}
			$objects = wp_get_object_terms( $post_id, $taxonomy );
			if ( is_wp_error( $objects ) ) {
				continue;
			}
			$terms[ $taxonomy ] = array();
			foreach ( $objects as $term ) {
				$terms[ $taxonomy ][] = array(
					'uuid'        => self::term_uuid( $term ),
					'slug'        => $term->slug,
					'name'        => $term->name,
					'description' => $term->description,
					'parent_uuid' => $term->parent ? (string) get_term_meta( (int) $term->parent, '_tdss_entity_uuid', true ) : '',
				);
			}
		}

		$operation = array(
			'op'          => 'post.upsert',
			'entity_uuid' => TDSS_State::post_uuid( $post_id ),
			'source_id'   => $post_id,
			'revision'    => $revision,
			'post'        => array(
				'post_type'      => $post->post_type,
				'post_status'    => $post->post_status,
				'post_title'     => $post->post_title,
				'post_name'      => $post->post_name,
				'post_content'   => $post->post_content,
				'post_excerpt'   => $post->post_excerpt,
				'post_date_gmt'  => $post->post_date_gmt,
				'post_modified_gmt' => $post->post_modified_gmt,
				'menu_order'     => (int) $post->menu_order,
				'parent_uuid'    => $post->post_parent ? TDSS_State::post_uuid( (int) $post->post_parent ) : '',
				'hierarchy_depth' => self::post_depth( $post ),
				'post_mime_type' => $post->post_mime_type,
			),
			'meta'  => $meta,
			'terms' => $terms,
			'content_references' => array(),
		);
		foreach ( self::dependency_post_ids( $post ) as $dependency_id ) {
			$dependency = get_post( $dependency_id );
			if ( $dependency ) {
				$operation['content_references'][] = array(
					'source_id'   => (int) $dependency_id,
					'entity_uuid' => TDSS_State::post_uuid( (int) $dependency_id ),
				);
			}
		}

		if ( 'attachment' === $post->post_type ) {
			$file = get_attached_file( $post_id, true );
			$upload = wp_upload_dir();
			$base = wp_normalize_path( (string) $upload['basedir'] );
			$normalized = wp_normalize_path( (string) $file );
			if ( is_file( $file ) && 0 === strpos( $normalized, trailingslashit( $base ) ) ) {
				$relative = ltrim( substr( $normalized, strlen( $base ) ), '/' );
				$hash = hash_file( 'sha256', $file );
				$operation['asset'] = array(
					'sha256'       => $hash,
					'relative_path' => $relative,
					'size'         => filesize( $file ),
					'mime_type'    => (string) get_post_mime_type( $post_id ),
				);
				$assets[ $hash ] = array(
					'sha256'       => $hash,
					'relative_path' => $relative,
					'source_path'   => $file,
				);
				$asset_manifest[ $hash . '|' . $relative ] = array(
					'sha256'       => $hash,
					'relative_path' => $relative,
					'size'         => filesize( $file ),
					'mime_type'    => (string) get_post_mime_type( $post_id ),
				);
			}
		}
		$operations[] = $operation;
	}

	private static function collect_term_operation( $term, $revision, &$operations, &$seen ) {
		$id = (int) $term->term_id;
		if ( ! empty( $seen[ $id ] ) ) {
			return;
		}
		$seen[ $id ] = true;
		$parent = $term->parent ? get_term( (int) $term->parent, $term->taxonomy ) : null;
		$operations[] = array(
			'op'          => 'term.upsert',
			'entity_uuid' => self::term_uuid( $term ),
			'revision'    => $revision,
			'term'        => array(
				'taxonomy'    => $term->taxonomy,
				'name'        => $term->name,
				'slug'        => $term->slug,
				'description' => $term->description,
				'parent_uuid' => $parent instanceof WP_Term ? self::term_uuid( $parent ) : '',
				'hierarchy_depth' => self::term_depth( $term ),
			),
		);
	}

	private static function term_uuid( $term ) {
		$uuid = (string) get_term_meta( (int) $term->term_id, '_tdss_entity_uuid', true );
		if ( '' === $uuid ) {
			$uuid = wp_generate_uuid4();
			update_term_meta( (int) $term->term_id, '_tdss_entity_uuid', $uuid );
		}
		return $uuid;
	}

	private static function dependency_attachment_ids( $post ) {
		$ids = array();
		$featured = (int) get_post_meta( $post->ID, '_thumbnail_id', true );
		if ( $featured > 0 ) {
			$ids[] = $featured;
		}
		$content = (string) $post->post_content;
		preg_match_all( '/wp-image-([0-9]+)/', $content, $matches );
		$ids = array_merge( $ids, array_map( 'intval', $matches[1] ?? array() ) );
		preg_match_all( '/<!--\\s*wp:[^\\s>]+(?:\\s+(\\{.*?\\}))?\\s*(?:\\/)?-->/s', $content, $blocks );
		foreach ( $blocks[1] ?? array() as $attributes_json ) {
			$attributes = json_decode( $attributes_json, true );
			if ( is_array( $attributes ) ) {
				$ids = array_merge( $ids, self::attachment_ids_from_block_attributes( $attributes ) );
			}
		}
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	private static function attachment_ids_from_block_attributes( $value ) {
		$ids = array();
		foreach ( (array) $value as $key => $child ) {
			if ( 'id' === $key && is_numeric( $child ) ) {
				$ids[] = (int) $child;
				continue;
			}
			if ( 'ids' === $key && is_array( $child ) ) {
				$ids = array_merge( $ids, array_map( 'intval', array_filter( $child, 'is_numeric' ) ) );
				continue;
			}
			if ( is_array( $child ) ) {
				$ids = array_merge( $ids, self::attachment_ids_from_block_attributes( $child ) );
			}
		}
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	private static function dependency_post_ids( $post ) {
		$ids = self::dependency_attachment_ids( $post );
		if ( $post->post_parent > 0 ) {
			$ids[] = (int) $post->post_parent;
		}
		foreach ( array( '_menu_item_object_id', '_menu_item_menu_item_parent' ) as $key ) {
			$id = (int) get_post_meta( $post->ID, $key, true );
			if (
				'_menu_item_object_id' === $key
				&& 'taxonomy' === (string) get_post_meta( $post->ID, '_menu_item_type', true )
			) {
				continue;
			}
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		$ids = array_merge( $ids, self::attachment_ids_from_urls( (string) $post->post_content ) );
		$ids = array_merge( $ids, self::guest_author_dependency_ids( $post ) );
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	private static function guest_author_dependency_ids( $post ) {
		if (
			'guest-author' === $post->post_type
			|| ! taxonomy_exists( 'author' )
			|| ! post_type_exists( 'guest-author' )
			|| ! in_array( 'author', TDSS_State::allowed_taxonomies(), true )
		) {
			return array();
		}
		$terms = wp_get_object_terms( $post->ID, 'author' );
		if ( is_wp_error( $terms ) ) {
			return array();
		}
		$ids = array();
		foreach ( (array) $terms as $term ) {
			$login = preg_replace( '/^cap-/', '', (string) $term->slug );
			$candidates = array_values( array_unique( array_filter( array( $login, (string) $term->slug ) ) ) );
			foreach ( $candidates as $candidate ) {
				$guest_ids = get_posts(
					array(
						'post_type'      => 'guest-author',
						'post_status'    => 'any',
						'posts_per_page' => 1,
						'fields'         => 'ids',
						'meta_key'       => 'cap-user_login',
						'meta_value'     => $candidate,
					)
				);
				if ( ! empty( $guest_ids[0] ) ) {
					$ids[] = (int) $guest_ids[0];
					break;
				}
			}
		}
		return array_values( array_unique( $ids ) );
	}

	private static function attachment_ids_from_urls( $content ) {
		global $wpdb;
		$ids = array();
		preg_match_all(
			'~(?:https?://[^\\s"\'<>]+)?/wp-content/uploads/([^\\s"\'<>?#]+)~i',
			(string) $content,
			$matches
		);
		foreach ( array_slice( (array) ( $matches[1] ?? array() ), 0, 200 ) as $relative ) {
			$relative = ltrim( wp_normalize_path( rawurldecode( (string) $relative ) ), '/' );
			$id = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1",
					$relative
				)
			);
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	private static function collect_term_tree( $term, $revision, &$operations, &$seen ) {
		$current = $term;
		$lineage = array();
		while ( $current instanceof WP_Term ) {
			$lineage[] = $current;
			$current = $current->parent ? get_term( (int) $current->parent, $term->taxonomy ) : null;
		}
		foreach ( array_reverse( $lineage ) as $item ) {
			self::collect_term_operation( $item, $revision, $operations, $seen );
		}
	}

	private static function term_depth( $term ) {
		$depth = 0;
		$current = $term;
		$seen = array();
		while ( $current instanceof WP_Term && $current->parent && empty( $seen[ $current->term_id ] ) ) {
			$seen[ $current->term_id ] = true;
			++$depth;
			$current = get_term( (int) $current->parent, $term->taxonomy );
		}
		return $depth;
	}

	private static function post_depth( $post ) {
		$depth = 0;
		$current = $post;
		$seen = array();
		while ( $current instanceof WP_Post && $current->post_parent && empty( $seen[ $current->ID ] ) ) {
			$seen[ $current->ID ] = true;
			++$depth;
			$current = get_post( (int) $current->post_parent );
		}
		$menu_parent = (int) get_post_meta( $post->ID, '_menu_item_menu_item_parent', true );
		$current = $menu_parent ? get_post( $menu_parent ) : null;
		while ( $current instanceof WP_Post && empty( $seen[ $current->ID ] ) ) {
			$seen[ $current->ID ] = true;
			++$depth;
			$menu_parent = (int) get_post_meta( $current->ID, '_menu_item_menu_item_parent', true );
			$current = $menu_parent ? get_post( $menu_parent ) : null;
		}
		return $depth;
	}

	private static function allowed_taxonomies() {
		$taxonomies = array();
		foreach ( TDSS_State::allowed_post_types() as $post_type ) {
			$taxonomies = array_merge( $taxonomies, get_object_taxonomies( $post_type ) );
		}
		return array_values(
			array_intersect(
				array_unique( array_filter( $taxonomies ) ),
				TDSS_State::allowed_taxonomies()
			)
		);
	}

	private static function export_meta_value( $key, $value, $post_id ) {
		if ( '_menu_item_object_id' === $key && (int) $value > 0 ) {
			$type = (string) get_post_meta( $post_id, '_menu_item_type', true );
			$taxonomy = (string) get_post_meta( $post_id, '_menu_item_object', true );
			if ( 'taxonomy' === $type && taxonomy_exists( $taxonomy ) ) {
				$term = get_term( (int) $value, $taxonomy );
				if ( $term instanceof WP_Term ) {
					return 'tdss_term:' . self::term_uuid( $term );
				}
			}
		}
		if ( in_array( $key, array( '_thumbnail_id', '_menu_item_object_id', '_menu_item_menu_item_parent' ), true ) && (int) $value > 0 ) {
			$referenced = get_post( (int) $value );
			if ( $referenced ) {
				return 'tdss_uuid:' . TDSS_State::post_uuid( (int) $value );
			}
		}
		return $value;
	}

	private static function export_option_value( $name, $value ) {
		if ( in_array( $name, array( 'page_on_front', 'page_for_posts' ), true ) && (int) $value > 0 ) {
			$post = get_post( (int) $value );
			return $post ? 'tdss_uuid:' . TDSS_State::post_uuid( $post->ID ) : '';
		}
		if ( 'nav_menu_locations' !== $name || ! is_array( $value ) ) {
			return $value;
		}
		$mapped = array();
		foreach ( $value as $location => $menu_id ) {
			$uuid = (string) get_term_meta( (int) $menu_id, '_tdss_entity_uuid', true );
			if ( '' === $uuid && (int) $menu_id > 0 ) {
				$uuid = wp_generate_uuid4();
				update_term_meta( (int) $menu_id, '_tdss_entity_uuid', $uuid );
			}
			$mapped[ sanitize_key( $location ) ] = '' === $uuid ? '' : 'tdss_term:' . $uuid;
		}
		return $mapped;
	}

	private static function mark_changes_processed( $change_ids, $revision ) {
		global $wpdb;
		$change_ids = array_map( 'absint', (array) $change_ids );
		if ( empty( $change_ids ) ) {
			return;
		}
		$table = $wpdb->prefix . 'tdss_changes';
		$placeholders = implode( ',', array_fill( 0, count( $change_ids ), '%d' ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET processed_revision = %d WHERE id IN ({$placeholders})", array_merge( array( $revision ), $change_ids ) ) );
	}

	private static function dependency_needs_operation( $post_id, $base_revision ) {
		if ( 0 === (int) $base_revision ) {
			return true;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'tdss_changes';
		$processed_revision = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT processed_revision FROM {$table} WHERE entity_type = 'post' AND entity_id = %d",
				(int) $post_id
			)
		);
		return null === $processed_revision || 0 === (int) $processed_revision;
	}

	private static function store_release( $revision, $base_revision, $tag, $asset, $sha256, $path ) {
		global $wpdb;
		$now = current_time( 'mysql' );
		$wpdb->replace(
			$wpdb->prefix . 'tdss_releases',
			array(
				'revision'      => (int) $revision,
				'base_revision' => (int) $base_revision,
				'release_tag'   => sanitize_text_field( $tag ),
				'asset_name'    => sanitize_file_name( $asset ),
				'asset_sha256'  => strtolower( sanitize_text_field( $sha256 ) ),
				'package_path'  => $path,
				'status'        => 'published',
				'error'         => '',
				'created_at'    => $now,
				'updated_at'    => $now,
			),
			array( '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	private static function remove_directory( $directory ) {
		if ( ! is_dir( $directory ) ) {
			return;
		}
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $item ) {
			$item->isDir() ? @rmdir( $item->getPathname() ) : @unlink( $item->getPathname() );
		}
		@rmdir( $directory );
	}
}
