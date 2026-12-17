<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TDSS_Receiver {
	const CRON_HOOK = 'tdss_receiver_sync';

	public static function init() {
		if ( 'receiver' !== TDSS_State::mode() ) {
			return;
		}
		add_action( self::CRON_HOOK, array( __CLASS__, 'sync_releases' ) );
		if ( ! wp_next_scheduled( self::CRON_HOOK ) && '1' === (string) get_option( 'tdss_auto_sync', '0' ) ) {
			wp_schedule_event( time() + 300, 'hourly', self::CRON_HOOK );
		}
		if ( '1' !== (string) get_option( 'tdss_auto_sync', '0' ) ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
	}

	public static function sync_releases() {
		if ( 'receiver' !== TDSS_State::mode() ) {
			return new WP_Error( 'tdss_mode_receiver', 'Receiver-Modus ist fuer den Import erforderlich.' );
		}
		$github = self::github();
		$receiver_revision = (int) get_option( 'tdss_receiver_revision', 0 );
		$release = $github->release_for_revision( $receiver_revision + 1 );
		if ( is_wp_error( $release ) ) {
			return 'github_http_404' === $release->get_error_code()
				? array( 'verified' => 0, 'next_revision' => $receiver_revision + 1 )
				: $release;
		}
		$job = self::fetch_and_verify( $release );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		return array(
			'verified' => 1,
			'next_revision' => $receiver_revision + 2,
		);
	}

	public static function approve_and_apply( $revision ) {
		$job = self::release_by_revision( (int) $revision );
		if ( ! $job || 'verified' !== $job['status'] ) {
			return new WP_Error( 'tdss_release_not_verified', 'Nur ein verifiziertes Delta kann angewendet werden.' );
		}
		return self::apply_verified( (int) $revision );
	}

	private static function fetch_and_verify( $release ) {
		$storage = TDSS_State::ensure_storage();
		if ( is_wp_error( $storage ) ) {
			return $storage;
		}
		$revision = (int) ( $release['tdss_revision'] ?? 0 );
		$asset_name = 'site-delta-v' . $revision . '.zip';
		$destination = trailingslashit( $storage ) . $asset_name;
		$download = self::github()->download_asset( $release, $asset_name, $destination );
		if ( is_wp_error( $download ) ) {
			return $download;
		}
		$secret = (string) get_option( 'tdss_signature_secret', '' );
		if ( 32 > strlen( trim( $secret ) ) ) {
			@unlink( $destination );
			return new WP_Error( 'tdss_secret_invalid', 'Receiver-Signatursecret ist nicht sicher konfiguriert.' );
		}
		$secret = trim( $secret );
		$verified = TDSS_Package::verify( $destination, $secret );
		if ( is_wp_error( $verified ) ) {
			@unlink( $destination );
			return $verified;
		}

		$manifest = $verified['manifest'];
		$site_uuid = sanitize_text_field( (string) ( $manifest['site_uuid'] ?? '' ) );
		$expected_site = (string) get_option( 'tdss_expected_source_uuid', '' );
		if ( '' === $site_uuid ) {
			@unlink( $destination );
			return new WP_Error( 'tdss_site_uuid_missing', 'Release enthielt keine Source-UUID.' );
		}
		if ( '' === $expected_site ) {
			update_option( 'tdss_expected_source_uuid', $site_uuid, false );
		} elseif ( $site_uuid !== $expected_site ) {
			@unlink( $destination );
			return new WP_Error( 'tdss_site_uuid_mismatch', 'Release stammt von einer anderen Source-Site.' );
		}
		if ( (int) ( $manifest['revision'] ?? 0 ) !== $revision ) {
			@unlink( $destination );
			return new WP_Error( 'tdss_revision_mismatch', 'Release-Revision und Asset-Manifest stimmen nicht.' );
		}
		$receiver_revision = (int) get_option( 'tdss_receiver_revision', 0 );
		if ( (int) ( $manifest['base_revision'] ?? -1 ) !== $receiver_revision ) {
			@unlink( $destination );
			return new WP_Error( 'tdss_base_revision', 'Delta-Baseline stimmt nicht mit dem Receiver ueberein.' );
		}

		$body = (string) ( $release['body'] ?? '' );
		$declared_hash = '';
		if ( preg_match( '/SHA-256:\\s*`([a-f0-9]{64})`/i', $body, $matches ) ) {
			$declared_hash = strtolower( $matches[1] );
		}
		$actual_hash = hash_file( 'sha256', $destination );
		if ( '' !== $declared_hash && ! hash_equals( $declared_hash, $actual_hash ) ) {
			@unlink( $destination );
			return new WP_Error( 'tdss_release_hash', 'GitHub-Release-Hash stimmt nicht.' );
		}

		$operation_hash = hash( 'sha256', TDSS_Package::canonical( $verified['operations'] ) );
		if ( ! hash_equals( (string) $manifest['operation_hash'], $operation_hash ) ) {
			@unlink( $destination );
			return new WP_Error( 'tdss_operation_hash', 'Operations-Hash stimmt nicht.' );
		}
		self::store_release(
			$revision,
			$receiver_revision,
			(string) $release['tag_name'],
			$asset_name,
			$actual_hash,
			$destination,
			'verified'
		);
		return self::release_by_revision( $revision );
	}

	private static function apply_verified( $revision ) {
		$storage = TDSS_State::ensure_storage();
		if ( is_wp_error( $storage ) ) {
			return $storage;
		}
		$job = self::release_by_revision( $revision );
		if ( ! $job || ! in_array( $job['status'], array( 'approved', 'verified' ), true ) ) {
			return new WP_Error( 'tdss_apply_state', 'Release ist nicht freigegeben.' );
		}
		if (
			'' === (string) $job['asset_sha256']
			|| ! hash_equals( (string) $job['asset_sha256'], (string) hash_file( 'sha256', (string) $job['package_path'] ) )
		) {
			return new WP_Error( 'tdss_package_changed', 'Verifiziertes Release-Paket wurde nach der Pruefung geaendert.' );
		}
		$secret = trim( (string) get_option( 'tdss_signature_secret', '' ) );
		if ( 32 > strlen( $secret ) ) {
			return new WP_Error( 'tdss_secret_invalid', 'Receiver-Signatursecret ist nicht sicher konfiguriert.' );
		}
		$verified = TDSS_Package::verify( (string) $job['package_path'], $secret );
		if ( is_wp_error( $verified ) ) {
			return $verified;
		}
		$manifest = $verified['manifest'];
		$current_revision = (int) get_option( 'tdss_receiver_revision', 0 );
		if ( (int) $manifest['base_revision'] !== $current_revision ) {
			return new WP_Error( 'tdss_apply_baseline', 'Delta-Baseline ist seit der Verifikation veraltet.' );
		}
		$lock_path = trailingslashit( $storage ) . 'apply.lock';
		$lock = fopen( $lock_path, 'c' );
		if ( ! $lock || ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
			if ( $lock ) {
				fclose( $lock );
			}
			return new WP_Error( 'tdss_apply_locked', 'Ein Site-Sync-Apply laeuft bereits.' );
		}

		$extract_dir = trailingslashit( $storage ) . 'apply-' . wp_generate_password( 10, false, false );
		$rollback = array(
			'posts'     => array(),
			'terms'     => array(),
			'options'   => array(),
			'theme_mods' => array(),
			'files'     => array(),
			'entities'  => array(),
		);
		$extracted = TDSS_Package::extract( (string) $job['package_path'], $extract_dir );
		if ( is_wp_error( $extracted ) ) {
			flock( $lock, LOCK_UN );
			fclose( $lock );
			return $extracted;
		}
		self::update_release(
			$revision,
			array(
				'status' => 'applying',
			)
		);

		try {
			$operations = (array) $verified['operations'];
			$asset_map = array();
			foreach ( (array) ( $manifest['assets'] ?? array() ) as $asset ) {
				$key = strtolower( (string) ( $asset['sha256'] ?? '' ) ) . '|' . (string) ( $asset['relative_path'] ?? '' );
				$asset_map[ $key ] = $asset;
			}

			foreach ( $operations as $operation ) {
				$result = self::apply_asset_operation( $operation, $extract_dir, $asset_map, $rollback );
				if ( is_wp_error( $result ) ) {
					self::rollback( $rollback );
					self::update_release( $revision, array( 'status' => 'failed', 'error' => $result->get_error_message() ) );
					return $result;
				}
			}

			usort(
				$operations,
				function ( $left, $right ) {
					$order = array(
						'term.upsert' => 10,
						'term.delete' => 15,
						'post.upsert' => 20,
						'post.delete' => 30,
						'option.set' => 40,
					);
					$priority = function ( $operation ) use ( $order ) {
						$op = (string) ( $operation['op'] ?? '' );
						if ( 'term.upsert' === $op ) {
							return 10 + min( 8, (int) ( $operation['term']['hierarchy_depth'] ?? 0 ) );
						}
						if ( 'post.upsert' === $op ) {
							$post_type = (string) ( $operation['post']['post_type'] ?? '' );
							$base = 'attachment' === $post_type ? 20 : ( 'guest-author' === $post_type ? 24 : 25 );
							return $base + min( 8, (int) ( $operation['post']['hierarchy_depth'] ?? 0 ) );
						}
						return $order[ $op ] ?? 50;
					};
					return $priority( $left ) <=> $priority( $right );
				}
			);
			foreach ( $operations as $operation ) {
				$result = self::apply_operation(
					$operation,
					$manifest,
					$revision,
					$rollback
				);
				if ( is_wp_error( $result ) ) {
					self::rollback( $rollback );
					self::update_release( $revision, array( 'status' => 'failed', 'error' => $result->get_error_message() ) );
					return $result;
				}
			}
		} finally {
			self::remove_directory( $extract_dir );
			flock( $lock, LOCK_UN );
			fclose( $lock );
		}

		update_option( 'tdss_receiver_revision', $revision, false );
		update_option( 'tdss_last_import_at', gmdate( 'c' ), false );
		foreach ( $rollback['files'] as $file ) {
			if ( '' !== $file['backup'] ) {
				@unlink( $file['backup'] );
			}
		}
		self::update_release( $revision, array( 'status' => 'applied', 'error' => '' ) );
		wp_cache_flush();
		flush_rewrite_rules( false );
		return self::release_by_revision( $revision );
	}

	private static function apply_asset_operation( $operation, $extract_dir, $asset_map, &$rollback ) {
		$asset = is_array( $operation['asset'] ?? null ) ? $operation['asset'] : null;
		if ( ! $asset ) {
			return true;
		}
		$hash = strtolower( (string) ( $asset['sha256'] ?? '' ) );
		$relative = (string) ( $asset['relative_path'] ?? '' );
		$manifest_asset = $asset_map[ $hash . '|' . $relative ] ?? null;
		$relative = (string) ( $manifest_asset['relative_path'] ?? '' );
		if ( ! $manifest_asset || ! preg_match( '/^[a-f0-9]{64}$/', $hash ) || ! TDSS_Package::safe_relative_path( $relative ) ) {
			return new WP_Error( 'tdss_asset_manifest', 'Asset-Referenz ist ungueltig.' );
		}
		$source = trailingslashit( $extract_dir ) . 'assets/' . $hash;
		$upload = wp_upload_dir();
		$target = trailingslashit( (string) $upload['basedir'] ) . $relative;
		$normalized_target = wp_normalize_path( $target );
		$normalized_base = trailingslashit( wp_normalize_path( (string) $upload['basedir'] ) );
		if ( 0 !== strpos( $normalized_target, $normalized_base ) || ! is_file( $source ) ) {
			return new WP_Error( 'tdss_asset_path', 'Asset-Pfad liegt ausserhalb des Upload-Verzeichnisses.' );
		}
		wp_mkdir_p( dirname( $target ) );
		$rollback_file = '';
		if ( is_file( $target ) ) {
			$rollback_file = trailingslashit( TDSS_State::storage_dir() ) . 'rollback-' . wp_generate_uuid4();
			if ( ! copy( $target, $rollback_file ) ) {
				return new WP_Error( 'tdss_asset_rollback', 'Media-Rollback konnte nicht erstellt werden.' );
			}
		}
		$rollback['files'][] = array(
			'target' => $target,
			'backup' => $rollback_file,
		);
		if ( ! copy( $source, $target ) || ! hash_equals( $hash, (string) hash_file( 'sha256', $target ) ) ) {
			return new WP_Error( 'tdss_asset_copy', 'Medien-Asset konnte nicht installiert werden.' );
		}
		return true;
	}

	private static function apply_operation( $operation, $manifest, $revision, &$rollback ) {
		$op = sanitize_text_field( (string) ( $operation['op'] ?? '' ) );
		$uuid = sanitize_text_field( (string) ( $operation['entity_uuid'] ?? '' ) );
		$source_home = untrailingslashit( (string) ( $manifest['source_home'] ?? '' ) );
		$source_site = untrailingslashit( (string) ( $manifest['source_site'] ?? '' ) );
		$target_home = untrailingslashit( home_url( '/' ) );
		$target_site = untrailingslashit( site_url( '/' ) );

		if ( in_array( $op, array( 'post.upsert', 'post.delete' ), true ) && '' === $uuid ) {
			return new WP_Error( 'tdss_post_uuid', 'Post-Operation ohne UUID.' );
		}
		if ( 'post.upsert' === $op ) {
			$data = is_array( $operation['post'] ?? null ) ? $operation['post'] : array();
			$type = sanitize_key( (string) ( $data['post_type'] ?? '' ) );
			if ( ! in_array( $type, TDSS_State::allowed_post_types(), true ) ) {
				return new WP_Error( 'tdss_post_type_blocked', 'Post-Type ist auf dem Receiver nicht freigegeben: ' . $type );
			}
			$existing_id = self::mapped_post_id( $uuid );
			self::remember_entity_mapping( $rollback, 'post', $uuid );
			$rollback['posts'][ $existing_id ?: 'new-' . $uuid ] = self::snapshot_post( $existing_id );
			$parent_uuid = sanitize_text_field( (string) ( $data['parent_uuid'] ?? '' ) );
			$parent_id = '' === $parent_uuid ? 0 : self::mapped_post_id( $parent_uuid );
			if ( '' !== $parent_uuid && ! $parent_id ) {
				return new WP_Error( 'tdss_parent_missing', 'Parent-Post wurde im Delta nicht aufgeloest.' );
			}
			$status = sanitize_key( (string) ( $data['post_status'] ?? 'draft' ) );
			if ( ! in_array( $status, array( 'publish', 'draft', 'pending', 'private', 'future', 'inherit' ), true ) ) {
				$status = 'draft';
			}
			$post_date_gmt = sanitize_text_field( (string) ( $data['post_date_gmt'] ?? '' ) );
			$args = array(
				'ID'              => $existing_id,
				'post_type'       => $type,
				'post_status'     => $status,
				'post_title'      => sanitize_text_field( (string) ( $data['post_title'] ?? '' ) ),
				'post_name'       => sanitize_title( (string) ( $data['post_name'] ?? '' ) ),
				'post_content'    => self::rewrite_content_references(
					self::replace_urls(
						self::sanitize_post_content( (string) ( $data['post_content'] ?? '' ) ),
						$source_home,
						$source_site,
						$target_home,
						$target_site
					),
					(array) ( $operation['content_references'] ?? array() )
				),
				'post_excerpt'    => sanitize_textarea_field( (string) ( $data['post_excerpt'] ?? '' ) ),
				'post_parent'     => (int) $parent_id,
				'menu_order'      => (int) ( $data['menu_order'] ?? 0 ),
				'post_mime_type'  => sanitize_mime_type( (string) ( $data['post_mime_type'] ?? '' ) ),
			);
			if ( '' !== $post_date_gmt && false !== strtotime( $post_date_gmt ) ) {
				$args['post_date_gmt'] = $post_date_gmt;
				$args['post_date'] = get_date_from_gmt( $post_date_gmt );
			}
			$post_id = wp_insert_post( wp_slash( $args ), true );
			if ( is_wp_error( $post_id ) ) {
				return $post_id;
			}
			update_post_meta( $post_id, '_tdss_entity_uuid', $uuid );
			$meta_result = self::apply_post_meta( $post_id, (array) ( $operation['meta'] ?? array() ) );
			if ( is_wp_error( $meta_result ) ) {
				return $meta_result;
			}
			if ( 'attachment' === $type && ! empty( $operation['asset']['sha256'] ) ) {
				$metadata = wp_get_attachment_metadata( $post_id );
				if ( ! is_array( $metadata ) || empty( $metadata ) ) {
					require_once ABSPATH . 'wp-admin/includes/image.php';
					$file = get_attached_file( $post_id, true );
					$metadata = $file ? wp_generate_attachment_metadata( $post_id, $file ) : array();
					if ( ! empty( $metadata ) ) {
						wp_update_attachment_metadata( $post_id, $metadata );
					}
				}
			}
			self::apply_post_terms( $post_id, (array) ( $operation['terms'] ?? array() ), $revision, $rollback );
			self::map_entity( 'post', $uuid, $post_id, $revision, $operation );
			return true;
		}

		if ( 'post.delete' === $op ) {
			$post_id = self::mapped_post_id( $uuid );
			if ( $post_id ) {
				$rollback['posts'][ $post_id ] = self::snapshot_post( $post_id );
				$post = get_post( $post_id );
				$trashed = wp_trash_post( $post_id );
				if ( false === $trashed && $post && 'attachment' === $post->post_type ) {
					$trashed = wp_update_post(
						array(
							'ID'          => $post_id,
							'post_status' => 'trash',
						),
						true
					);
				}
				if ( false === $trashed || is_wp_error( $trashed ) ) {
					return is_wp_error( $trashed )
						? $trashed
						: new WP_Error( 'tdss_post_delete_failed', 'Post konnte nicht tombstoned werden.' );
				}
			}
			return true;
		}

		if ( 'term.upsert' === $op ) {
			$data = is_array( $operation['term'] ?? null ) ? $operation['term'] : array();
			$taxonomy = sanitize_key( (string) ( $data['taxonomy'] ?? '' ) );
			if ( ! taxonomy_exists( $taxonomy ) || ! self::taxonomy_allowed( $taxonomy ) ) {
				return new WP_Error( 'tdss_taxonomy_blocked', 'Taxonomie ist nicht freigegeben.' );
			}
			$term_id = self::mapped_term_id( $uuid, $taxonomy );
			self::remember_entity_mapping( $rollback, 'term', $uuid );
			$rollback['terms'][ $term_id ?: 'new-' . $uuid ] = self::snapshot_term( $term_id, $taxonomy );
			$parent_id = '';
			$parent_uuid = sanitize_text_field( (string) ( $data['parent_uuid'] ?? '' ) );
			if ( '' !== $parent_uuid ) {
				$parent_id = self::mapped_term_id( $parent_uuid, $taxonomy );
				if ( ! $parent_id ) {
					return new WP_Error( 'tdss_parent_term_missing', 'Parent-Term wurde im Delta nicht aufgeloest.' );
				}
			}
			$args = array(
				'name'        => sanitize_text_field( (string) ( $data['name'] ?? '' ) ),
				'slug'        => sanitize_title( (string) ( $data['slug'] ?? '' ) ),
				'description' => wp_kses_post( (string) ( $data['description'] ?? '' ) ),
				'parent'      => (int) $parent_id,
			);
			if ( $term_id ) {
				$result = wp_update_term( $term_id, $taxonomy, $args );
			} else {
				$result = term_exists( $args['slug'], $taxonomy );
				$result = is_array( $result ) ? wp_update_term( (int) $result['term_id'], $taxonomy, $args ) : wp_insert_term( $args['name'], $taxonomy, $args );
			}
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$term_id = (int) $result['term_id'];
			update_term_meta( $term_id, '_tdss_entity_uuid', $uuid );
			self::map_entity( 'term', $uuid, $term_id, $revision, $operation );
			return true;
		}

		if ( 'term.delete' === $op ) {
			$term_id = self::mapped_term_id( $uuid, '' );
			if ( $term_id ) {
				self::remember_entity_mapping( $rollback, 'term', $uuid );
				$term = get_term( $term_id );
				$rollback['terms'][ $term_id ] = self::snapshot_term( $term_id, $term->taxonomy );
				wp_delete_term( $term_id, $term->taxonomy );
				self::delete_entity_mapping( 'term', $uuid );
			}
			return true;
		}

		if ( 'option.set' === $op ) {
			$name = sanitize_text_field( (string) ( $operation['name'] ?? '' ) );
			if (
				! TDSS_State::option_allowed( $name )
				|| 0 === strpos( $name, 'tdss_' )
				|| in_array( $name, array( 'siteurl', 'home', 'active_plugins', 'stylesheet', 'template' ), true )
			) {
				return new WP_Error( 'tdss_option_blocked', 'Option ist nicht freigegeben.' );
			}
			$value = self::resolve_option_value( $name, $operation['value'] ?? null );
			if ( is_wp_error( $value ) ) {
				return $value;
			}
			if ( 'nav_menu_locations' === $name ) {
				$rollback['theme_mods'][ $name ] = get_theme_mod( $name, null );
				set_theme_mod( $name, $value );
			} else {
				$rollback['options'][ $name ] = get_option( $name, null );
				update_option( $name, $value, false );
			}
			return true;
		}
		return new WP_Error( 'tdss_operation_unknown', 'Unbekannte Site-Sync-Operation.' );
	}

	private static function apply_post_meta( $post_id, $meta ) {
		$incoming = array();
		foreach ( array_keys( (array) $meta ) as $incoming_key ) {
			$incoming[ sanitize_text_field( (string) $incoming_key ) ] = true;
		}
		foreach ( array_keys( get_post_meta( $post_id ) ) as $existing_key ) {
			if ( TDSS_State::meta_allowed( $existing_key ) && empty( $incoming[ $existing_key ] ) ) {
				delete_post_meta( $post_id, $existing_key );
			}
		}
		foreach ( (array) $meta as $key => $value ) {
			$key = sanitize_text_field( (string) $key );
			if ( ! TDSS_State::meta_allowed( $key ) || '_tdss_entity_uuid' === $key ) {
				continue;
			}
			$single = false;
			$values = (array) $value;
			if ( is_array( $value ) && array_key_exists( 'values', $value ) ) {
				$single = ! empty( $value['single'] );
				$values = (array) $value['values'];
			}
			delete_post_meta( $post_id, $key );
			foreach ( $values as $item ) {
				$item_string = is_scalar( $item ) ? (string) $item : '';
				if (
					'_menu_item_object_id' === $key
					&& 0 === strpos( $item_string, 'tdss_term:' )
				) {
					$item = self::mapped_term_id( substr( $item_string, strlen( 'tdss_term:' ) ), '' );
					if ( ! $item ) {
						return new WP_Error( 'tdss_menu_object_missing', 'Referenzierter Menue-Term fehlt im Delta.' );
					}
				}
				if (
					in_array( $key, array( '_thumbnail_id', '_menu_item_object_id', '_menu_item_menu_item_parent' ), true )
					&& 0 === strpos( $item_string, 'tdss_uuid:' )
				) {
					$item = self::mapped_post_id( substr( $item_string, strlen( 'tdss_uuid:' ) ) );
					if ( ! $item ) {
						return new WP_Error( 'tdss_meta_reference_missing', 'Referenzierte Content-Entitaet fehlt im Delta.' );
					}
				}
				add_post_meta( $post_id, $key, $item, false );
			}
		}
		return true;
	}

	private static function apply_post_terms( $post_id, $terms, $revision, &$rollback ) {
		foreach ( (array) $terms as $taxonomy => $items ) {
			$taxonomy = sanitize_key( $taxonomy );
			if ( ! self::taxonomy_allowed( $taxonomy ) ) {
				continue;
			}
			$ids = array();
			foreach ( (array) $items as $item ) {
				$uuid = sanitize_text_field( (string) ( $item['uuid'] ?? '' ) );
				$term_id = self::mapped_term_id( $uuid, $taxonomy );
				$new_term = false;
				$result = null;
				if ( ! $term_id ) {
					$slug = sanitize_title( (string) ( $item['slug'] ?? '' ) );
					$existing = term_exists( $slug, $taxonomy );
					if ( $existing ) {
						$term_id = (int) ( is_array( $existing ) ? $existing['term_id'] : $existing );
					} else {
						$result = wp_insert_term(
							sanitize_text_field( (string) ( $item['name'] ?? $item['slug'] ?? 'Term' ) ),
							$taxonomy,
							array(
								'slug'        => $slug,
								'description' => wp_kses_post( (string) ( $item['description'] ?? '' ) ),
							)
						);
						if ( is_wp_error( $result ) ) {
							continue;
						}
						$term_id = (int) $result['term_id'];
						$new_term = true;
					}
					$rollback_key = $new_term ? 'new-' . $uuid : (string) $term_id;
					$rollback['terms'][ $rollback_key ] = $new_term ? null : self::snapshot_term( $term_id, $taxonomy );
					self::remember_entity_mapping( $rollback, 'term', $uuid );
					update_term_meta( $term_id, '_tdss_entity_uuid', $uuid );
					self::map_entity( 'term', $uuid, $term_id, $revision, $item );
				}
				$ids[] = (int) $term_id;
			}

			wp_set_object_terms( $post_id, $ids, $taxonomy, false );
		}
	}

	private static function resolve_option_value( $name, $value ) {
		if ( in_array( $name, array( 'page_on_front', 'page_for_posts' ), true ) ) {
			$value = (string) $value;
			if ( 0 === strpos( $value, 'tdss_uuid:' ) ) {
				$post_id = self::mapped_post_id( substr( $value, strlen( 'tdss_uuid:' ) ) );
				return $post_id
					? $post_id
					: new WP_Error( 'tdss_option_post_missing', 'Seiten-Option referenziert einen fehlenden Post.' );
			}
			return absint( $value );
		}
		if ( 'nav_menu_locations' !== $name || ! is_array( $value ) ) {
			return $value;
		}
		$resolved = array();
		foreach ( $value as $location => $reference ) {
			$reference = (string) $reference;
			if ( 0 === strpos( $reference, 'tdss_term:' ) ) {
				$term_id = self::mapped_term_id( substr( $reference, strlen( 'tdss_term:' ) ), '' );
				if ( ! $term_id ) {
					return new WP_Error( 'tdss_menu_term_missing', 'Menue-Location referenziert einen fehlenden Term.' );
				}
				$resolved[ sanitize_key( $location ) ] = $term_id;
			} else {
				$resolved[ sanitize_key( $location ) ] = (int) $reference;
			}
		}
		return $resolved;
	}

	private static function taxonomy_allowed( $taxonomy ) {
		if ( ! in_array( $taxonomy, TDSS_State::allowed_taxonomies(), true ) ) {
			return false;
		}
		foreach ( TDSS_State::allowed_post_types() as $post_type ) {
			if ( in_array( $taxonomy, get_object_taxonomies( $post_type ), true ) ) {
				return true;
			}
		}
		return false;
	}

	private static function mapped_post_id( $uuid ) {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_tdss_entity_uuid' AND meta_value = %s LIMIT 1",
				$uuid
			)
		);
	}

	private static function mapped_term_id( $uuid, $taxonomy = '' ) {
		global $wpdb;
		$sql = "SELECT remote_id FROM {$wpdb->prefix}tdss_entities WHERE source_uuid = %s";
		$params = array( $uuid );
		if ( '' !== $taxonomy ) {
			$sql .= ' AND entity_type = %s';
			$params[] = 'term';
		} else {
			$sql .= " AND entity_type = 'term'";
		}
		$sql .= ' LIMIT 1';
		$term_id = (int) $wpdb->get_var( $wpdb->prepare( $sql, $params ) );
		$term = $term_id ? get_term( $term_id, '' ) : null;
		if ( $term instanceof WP_Term ) {
			return $term_id;
		}
		if ( $term_id ) {
			self::delete_entity_mapping( 'term', $uuid );
		}
		return 0;
	}

	private static function map_entity( $type, $uuid, $remote_id, $revision, $entity ) {
		global $wpdb;
		$wpdb->replace(
			$wpdb->prefix . 'tdss_entities',
			array(
				'entity_type'   => sanitize_key( $type ),
				'source_uuid'   => sanitize_text_field( $uuid ),
				'remote_id'     => (int) $remote_id,
				'last_revision' => (int) $revision,
				'entity_hash'   => hash( 'sha256', TDSS_Package::canonical( $entity ) ),
				'updated_at'    => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%d', '%d', '%s', '%s' )
		);
	}

	private static function remember_entity_mapping( &$rollback, $type, $uuid ) {
		global $wpdb;
		$key = sanitize_key( $type ) . ':' . sanitize_text_field( $uuid );
		if ( array_key_exists( $key, $rollback['entities'] ) ) {
			return;
		}
		$rollback['entities'][ $key ] = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}tdss_entities WHERE entity_type = %s AND source_uuid = %s",
				sanitize_key( $type ),
				sanitize_text_field( $uuid )
			),
			ARRAY_A
		);
	}

	private static function delete_entity_mapping( $type, $uuid ) {
		global $wpdb;
		$wpdb->delete(
			$wpdb->prefix . 'tdss_entities',
			array(
				'entity_type' => sanitize_key( $type ),
				'source_uuid' => sanitize_text_field( $uuid ),
			),
			array( '%s', '%s' )
		);
	}

	private static function snapshot_post( $post_id ) {
		if ( ! $post_id ) {
			return null;
		}
		$post = get_post( (int) $post_id, ARRAY_A );
		$terms = array();
		foreach ( get_object_taxonomies( $post['post_type'] ?? '' ) as $taxonomy ) {
			$terms[ $taxonomy ] = array_map(
				'intval',
				(array) wp_get_object_terms( (int) $post_id, $taxonomy, array( 'fields' => 'ids' ) )
			);
		}
		return array(
			'post'  => $post,
			'meta'  => get_post_meta( (int) $post_id ),
			'terms' => $terms,
		);
	}

	private static function snapshot_term( $term_id, $taxonomy ) {
		if ( ! $term_id ) {
			return null;
		}
		return array(
			'term' => get_term( (int) $term_id, $taxonomy, ARRAY_A ),
			'meta' => get_term_meta( (int) $term_id ),
		);
	}

	private static function rollback( $rollback ) {
		global $wpdb;
		foreach ( array_reverse( $rollback['files'] ) as $file ) {
			if ( '' !== $file['backup'] && is_file( $file['backup'] ) ) {
				@copy( $file['backup'], $file['target'] );
				@unlink( $file['backup'] );
			} else {
				@unlink( $file['target'] );
			}
		}
		foreach ( $rollback['options'] as $name => $value ) {
			if ( null === $value ) {
				delete_option( $name );
			} else {
				update_option( $name, $value, false );
			}
		}
		foreach ( (array) ( $rollback['theme_mods'] ?? array() ) as $name => $value ) {
			if ( null === $value ) {
				remove_theme_mod( $name );
			} else {
				set_theme_mod( $name, $value );
			}
		}
		foreach ( $rollback['posts'] as $key => $snapshot ) {
			$post_id = is_numeric( $key ) ? (int) $key : 0;
			if ( null === $snapshot ) {
				$new_id = self::mapped_post_id( substr( (string) $key, 4 ) );
				$new_id && wp_delete_post( $new_id, true );
				continue;
			}
			$args = (array) $snapshot['post'];
			$args['ID'] = $post_id;
			wp_update_post( $args, true );
			foreach ( array_keys( get_post_meta( $post_id ) ) as $meta_key ) {
				delete_post_meta( $post_id, $meta_key );
			}
			foreach ( (array) $snapshot['meta'] as $meta_key => $values ) {
				foreach ( $values as $value ) {
					add_post_meta( $post_id, $meta_key, maybe_unserialize( $value ) );
				}
			}
			foreach ( (array) $snapshot['terms'] as $taxonomy => $ids ) {
				wp_set_object_terms( $post_id, array_map( 'intval', (array) $ids ), $taxonomy, false );
			}
		}
		foreach ( $rollback['terms'] as $key => $snapshot ) {
			if ( null === $snapshot ) {
				$term_uuid = 0 === strpos( (string) $key, 'new-' ) ? substr( (string) $key, 4 ) : '';
				$term_id = '' === $term_uuid ? 0 : self::mapped_term_id( $term_uuid, '' );
				$term = $term_id ? get_term( $term_id ) : null;
				if ( $term instanceof WP_Term ) {
					wp_delete_term( $term_id, $term->taxonomy );
				}
				continue;
			}
			wp_update_term(
				(int) $key,
				(string) $snapshot['term']['taxonomy'],
				$snapshot['term']
			);
			foreach ( array_keys( get_term_meta( (int) $key ) ) as $meta_key ) {
				delete_term_meta( (int) $key, $meta_key );
			}
			foreach ( (array) $snapshot['meta'] as $meta_key => $values ) {
				foreach ( $values as $value ) {
					add_term_meta( (int) $key, $meta_key, maybe_unserialize( $value ) );
				}
			}
		}
		foreach ( $rollback['entities'] as $key => $snapshot ) {
			$parts = explode( ':', $key, 2 );
			$where = array(
				'entity_type' => sanitize_key( $parts[0] ?? '' ),
				'source_uuid' => sanitize_text_field( $parts[1] ?? '' ),
			);
			$wpdb->delete( $wpdb->prefix . 'tdss_entities', $where, array( '%s', '%s' ) );
			if ( is_array( $snapshot ) ) {
				$wpdb->insert(
					$wpdb->prefix . 'tdss_entities',
					$snapshot,
					array( '%d', '%s', '%s', '%d', '%d', '%s', '%s' )
				);
			}
		}
		wp_cache_flush();
	}

	private static function replace_urls( $value, $source_home, $source_site, $target_home, $target_site ) {
		$replace = array();
		if ( '' !== $source_home && $source_home !== $target_home ) {
			$replace[ $source_home ] = $target_home;
		}
		if ( '' !== $source_site && $source_site !== $target_site ) {
			$replace[ $source_site ] = $target_site;
		}
		return strtr( $value, $replace );
	}

	private static function sanitize_post_content( $content ) {
		$allowed = wp_kses_allowed_html( 'post' );
		$allowed['input'] = array(
			'type'       => true,
			'checked'    => true,
			'disabled'   => true,
			'class'      => true,
			'aria-label' => true,
		);
		return wp_kses( $content, $allowed );
	}

	private static function rewrite_content_references( $content, $references ) {
		$id_map = array();
		foreach ( (array) $references as $reference ) {
			$source_id = (int) ( $reference['source_id'] ?? 0 );
			$uuid = sanitize_text_field( (string) ( $reference['entity_uuid'] ?? '' ) );
			$target_id = '' === $uuid ? 0 : self::mapped_post_id( $uuid );
			if ( $source_id > 0 && $target_id > 0 ) {
				$id_map[ $source_id ] = $target_id;
			}
		}
		foreach ( $id_map as $source_id => $target_id ) {
			$content = preg_replace(
				'/\\bwp-image-' . preg_quote( (string) $source_id, '/' ) . '\\b/',
				'wp-image-' . (int) $target_id,
				$content
			);
			$content = preg_replace(
				'/"id"\\s*:\\s*' . preg_quote( (string) $source_id, '/' ) . '\\b/',
				'"id":' . (int) $target_id,
				$content
			);
		}
		return preg_replace_callback(
			'/"ids"\\s*:\\s*\\[([0-9,\\s]+)\\]/',
			function ( $matches ) use ( $id_map ) {
				$ids = array_map( 'intval', preg_split( '/\\s*,\\s*/', $matches[1] ) );
				$ids = array_map(
					function ( $id ) use ( $id_map ) {
						return $id_map[ $id ] ?? $id;
					},
					$ids
				);
				return '"ids":[' . implode( ',', $ids ) . ']';
			},
			$content
		);
	}

	private static function github() {
		return new TDSS_GitHub(
			(string) get_option( 'tdss_repository', '' ),
			(string) get_option( 'tdss_github_token', '' )
		);
	}

	private static function store_release( $revision, $base_revision, $tag, $asset, $sha256, $path, $status ) {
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
				'status'        => sanitize_key( $status ),
				'error'         => '',
				'created_at'    => $now,
				'updated_at'    => $now,
			),
			array( '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	private static function release_by_revision( $revision ) {
		global $wpdb;
		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}tdss_releases WHERE revision = %d",
				(int) $revision
			),
			ARRAY_A
		);
	}

	private static function update_release( $revision, $changes ) {
		global $wpdb;
		$data = array_merge( $changes, array( 'updated_at' => current_time( 'mysql' ) ) );
		$formats = array();
		foreach ( $data as $value ) {
			$formats[] = is_int( $value ) ? '%d' : '%s';
		}
		$wpdb->update(
			$wpdb->prefix . 'tdss_releases',
			$data,
			array( 'revision' => (int) $revision ),
			$formats,
			array( '%d' )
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
