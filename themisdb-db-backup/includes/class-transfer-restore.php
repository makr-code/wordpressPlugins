<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ThemisDB_DB_Transfer_Restore {
	const DEFAULT_MAX_BYTES = 2147483648;
	const DEFAULT_MAX_DUMP_BYTES = 4294967296;
	const MAX_SQL_STATEMENT_BYTES = 67108864;

	public static function apply( $transfer_id ) {
		$storage = ThemisDB_DB_Transfer_Service::validate_transfer_storage();
		if (is_wp_error($storage)) {
		    return $storage;
		}
		if (is_multisite()) {
			return new WP_Error('transfer_multisite_disabled', 'Transfer-Apply ist im Multisite-MVP deaktiviert.');
		}

		$job = ThemisDB_DB_Transfer_Service::job( $transfer_id );
		if ( ! $job || 'approved' !== $job['status'] ) {
			return new WP_Error( 'transfer_not_ready', 'Transfer ist nicht verifiziert und freigegeben.' );
		}
		$lock_handle = self::acquire_apply_lock();
		if ( false === $lock_handle ) {
			return new WP_Error( 'transfer_apply_locked', 'Transfer wird bereits angewendet.' );
		}
		register_shutdown_function(array(__CLASS__, 'release_apply_lock'), $lock_handle);

		$zip_path = ThemisDB_DB_Transfer_Service::package_path( $transfer_id );
		if ( ! is_file( $zip_path ) ) {
			return new WP_Error( 'transfer_file_missing', 'Transfer-Paket fehlt.' );
		}
		$size = filesize( $zip_path );
		if ( $size <= 0 || $size > (int) apply_filters( 'themisdb_db_transfer_max_bytes', self::DEFAULT_MAX_BYTES ) ) {
			return new WP_Error( 'transfer_size_invalid', 'Transfer-Paket ueberschreitet das Groessenlimit.' );
		}
		if ( ! hash_equals( (string) $job['sha256'], (string) hash_file( 'sha256', $zip_path ) ) ) {
			return new WP_Error( 'transfer_recheck_failed', 'Transfer-Paket hat sich nach der Verifikation geaendert.' );
		}

		$maintenance = ABSPATH . '.maintenance';
		$maintenance_existed = is_file($maintenance);
		if (!$maintenance_existed && false === file_put_contents($maintenance, '<?php $upgrading = ' . time() . ';')) {
			return new WP_Error('maintenance_failed', 'Wartungsmodus konnte nicht aktiviert werden.');
		}
		$bootstrap = self::install_recovery_bootstrap();
		if (is_wp_error($bootstrap)) {
			if (!$maintenance_existed) {
				@unlink($maintenance);
			}
			return $bootstrap;
		}

		$rollback = ThemisDB_DB_Backup_Service::create_backup(
			'before-transfer-apply',
			false,
			true,
			ThemisDB_DB_Transfer_Service::get_transfer_dir(),
			false
		);
		if ( is_wp_error( $rollback ) ) {
			if (!$maintenance_existed) {
				@unlink($maintenance);
			}
			@unlink(self::recovery_bootstrap_path());
			return $rollback;
		}

		$extract_dir = trailingslashit( ThemisDB_DB_Transfer_Service::get_transfer_dir() ) . $job['id'] . '-extract';
		self::remove_directory( $extract_dir );
		wp_mkdir_p( $extract_dir );
		$extracted = self::extract_package( $zip_path, $extract_dir );
		if ( is_wp_error( $extracted ) ) {
			if (!$maintenance_existed) {
				@unlink($maintenance);
			}
			@unlink(self::recovery_bootstrap_path());
			return $extracted;
		}

		$target_options      = self::capture_target_options();
		$target_home         = home_url( '/' );
		$target_site         = site_url( '/' );
		$source_home         = untrailingslashit( (string) ( $job['source']['home_url'] ?? '' ) );
		$source_site         = untrailingslashit( (string) ( $job['source']['site_url'] ?? '' ) );
		$job['status']       = 'applying';
		$job['rollback_zip'] = $rollback['zip_filename'];
		$job['rollback_path'] = $rollback['zip_path'];
		$job['rollback_manifest'] = $rollback;
		$job['maintenance_existed'] = $maintenance_existed;
		$job['updated_at']   = current_time( 'mysql' );
		ThemisDB_DB_Transfer_Service::save_job( $job );

		$imported = self::import_sql(
			trailingslashit( $extract_dir ) . 'dump.sql',
			(array) ( $job['manifest']['tables'] ?? array() ),
			(string) ( $job['manifest']['table_prefix'] ?? '' )
		);

		if ( is_wp_error( $imported ) ) {
			$rollback_result = self::restore_rollback( $rollback );
			if ( is_wp_error( $rollback_result ) ) {
				$critical = new WP_Error(
					'rollback_failed',
					$imported->get_error_message() . ' Rollback fehlgeschlagen: ' . $rollback_result->get_error_message()
				);
				$job['status'] = 'critical';
				$job['error'] = $critical->get_error_message();
				ThemisDB_DB_Transfer_Service::save_job( $job );
				return $critical;
			}
			if (!$maintenance_existed) {
				@unlink( $maintenance );
			}
			@unlink(self::recovery_bootstrap_path());
			$job['status']     = 'failed';
			$job['error']      = $imported->get_error_message();
			$job['updated_at'] = current_time( 'mysql' );
			ThemisDB_DB_Transfer_Service::save_job( $job );
			return $imported;
		}

		$options_restored = self::restore_target_options($target_options);
		if (is_wp_error($options_restored)) {
		    $rollback_result = self::restore_rollback($rollback);
		    if (is_wp_error($rollback_result)) {
		        $job['status'] = 'critical';
		        $job['error'] = $options_restored->get_error_message() . ' Rollback fehlgeschlagen: ' . $rollback_result->get_error_message();
		        ThemisDB_DB_Transfer_Service::save_job($job);
		        return new WP_Error('rollback_failed', $job['error']);
		    }
		    if (!$maintenance_existed) {
		        @unlink($maintenance);
		    }
		    @unlink(self::recovery_bootstrap_path());
		    $job['status'] = 'failed';
		    $job['error'] = $options_restored->get_error_message();
		    ThemisDB_DB_Transfer_Service::save_job($job);
		    return $options_restored;
		}
		$replace = self::replace_site_urls( $source_home, $source_site, $target_home, $target_site );
		if ( is_wp_error( $replace ) ) {
			$rollback_result = self::restore_rollback( $rollback );
			if ( is_wp_error( $rollback_result ) ) {
				$job['status'] = 'critical';
				$job['error'] = $replace->get_error_message() . ' Rollback fehlgeschlagen: ' . $rollback_result->get_error_message();
				ThemisDB_DB_Transfer_Service::save_job( $job );
				return new WP_Error('rollback_failed', $job['error']);
			}
			if (!$maintenance_existed) {
				@unlink( $maintenance );
			}
			@unlink(self::recovery_bootstrap_path());
			$job['status'] = 'failed';
			$job['error']  = $replace->get_error_message();
			ThemisDB_DB_Transfer_Service::save_job( $job );
			return $replace;
		}

		flush_rewrite_rules( true );
		wp_cache_flush();
		if (!$maintenance_existed) {
			@unlink( $maintenance );
		}
		self::remove_directory( $extract_dir );
		$job['status']     = 'applied';
		$job['applied_at'] = current_time( 'mysql' );
		$job['updated_at'] = current_time( 'mysql' );
		unset( $job['error'] );
		ThemisDB_DB_Transfer_Service::save_job( $job );

		return $job;
	}

	public static function approve( $transfer_id ) {
		$job = ThemisDB_DB_Transfer_Service::job( $transfer_id );
		if ( ! $job || 'verified' !== $job['status'] ) {
			return new WP_Error( 'transfer_not_verified', 'Nur ein verifiziertes Transfer-Paket kann freigegeben werden.' );
		}

		$job['status']      = 'approved';
		$job['approved_at'] = current_time( 'mysql' );
		$job['approved_by'] = get_current_user_id();
		ThemisDB_DB_Transfer_Service::save_job( $job );
		return $job;
	}

	public static function recover_interrupted() {
		if (is_multisite()) {
			return;
		}
		foreach (self::list_transfers() as $job) {
			if ('applying' !== ($job['status'] ?? '')) {
				continue;
			}
			$lock_handle = self::acquire_apply_lock();
			if (false === $lock_handle) {
				continue;
			}
			$rollback = isset($job['rollback_manifest']) && is_array($job['rollback_manifest'])
				? $job['rollback_manifest']
				: null;
			$result = $rollback ? self::restore_rollback($rollback) : new WP_Error('rollback_manifest_missing', 'Rollback-Referenz fehlt.');
			$job['updated_at'] = current_time('mysql');
			if (is_wp_error($result)) {
				$job['status'] = 'critical';
				$job['error'] = 'Automatische Recovery fehlgeschlagen: ' . $result->get_error_message();
			} else {
				$job['status'] = 'failed';
				$job['error'] = 'Unterbrochener Apply wurde aus dem Ziel-Rollback wiederhergestellt.';
				if (empty($job['maintenance_existed'])) {
					@unlink(ABSPATH . '.maintenance');
				}
				@unlink(self::recovery_bootstrap_path());
			}
			ThemisDB_DB_Transfer_Service::save_job($job);
			self::release_apply_lock($lock_handle);
		}
	}

	public static function list_transfers() {
		ThemisDB_DB_Transfer_Service::ensure_transfer_dir();
		$jobs = array();
		foreach ( (array) glob( trailingslashit( ThemisDB_DB_Transfer_Service::get_transfer_dir() ) . '*.json' ) as $file ) {
			$job = json_decode( (string) file_get_contents( $file ), true );
			if ( is_array( $job ) && !empty($job['id']) ) {
				$jobs[] = $job;
			}
		}
		usort(
			$jobs,
			function ( $a, $b ) {
				return strcmp( (string) ( $b['created_at'] ?? '' ), (string) ( $a['created_at'] ?? '' ) );
			}
		);
		return $jobs;
	}

	public static function validate_sql_dump( $zip_path, $manifest ) {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path ) ) {
			return new WP_Error( 'zip_invalid', 'ZIP ist ungueltig.' );
		}
		$stream = $zip->getStream( 'dump.sql' );
		if ( false === $stream ) {
			$zip->close();
			return new WP_Error( 'sql_missing', 'SQL-Dump fehlt.' );
		}
		$result = self::process_sql_stream(
			$stream,
			(array) ( $manifest['tables'] ?? array() ),
			null,
			(string) ( $manifest['table_prefix'] ?? $GLOBALS['wpdb']->prefix )
		);
		fclose( $stream );
		$zip->close();
		return $result;
	}

	private static function extract_package( $zip_path, $target ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'zip_missing', 'ZipArchive fehlt.' );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path ) ) {
			return new WP_Error( 'zip_open_failed', 'Transfer-ZIP konnte nicht geoeffnet werden.' );
		}
		$allowed = array( 'dump.sql', 'backup-meta.json' );
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = $zip->getNameIndex( $i );
			if ( ! in_array( $name, $allowed, true ) ) {
				$zip->close();
				return new WP_Error( 'zip_entry_blocked', 'Transfer-ZIP enthaelt unerlaubte Dateien.' );
			}
		}
		if ( ! $zip->extractTo( $target ) ) {
			$zip->close();
			return new WP_Error( 'zip_extract_failed', 'Transfer-ZIP konnte nicht entpackt werden.' );
		}
		$zip->close();
		return true;
	}

	private static function import_sql( $sql_file, $allowed_tables = array(), $source_prefix = '' ) {
		if ( ! is_file( $sql_file ) || ! is_readable( $sql_file ) ) {
			return new WP_Error( 'sql_missing', 'SQL-Dump fehlt.' );
		}

		$db = self::database_connection();
		if ( is_wp_error( $db ) ) {
			return $db;
		}
		$db->set_charset( 'utf8mb4' );
		$db->query( "SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION,NO_AUTO_VALUE_ON_ZERO'" );

		$fh = fopen( $sql_file, 'rb' );
		$result = self::process_sql_stream(
			$fh,
			$allowed_tables,
			function ( $sql ) use ( $db ) {
				if ( ! $db->query( $sql ) ) {
					return new WP_Error( 'sql_import_failed', 'SQL-Import fehlgeschlagen: ' . $db->error );
				}
				return true;
			},
			$source_prefix
		);
		fclose( $fh );
		$db->close();
		return $result;
	}

	private static function process_sql_stream( $stream, $allowed_tables, $execute, $source_prefix = '' ) {
		$allowed = array_fill_keys( array_map( 'strval', (array) $allowed_tables ), true );
		$source_prefix = '' === $source_prefix ? $GLOBALS['wpdb']->prefix : $source_prefix;
		$statement = '';
		$quote     = '';
		$escaped   = false;
		$total_bytes = 0;

		$run_statement = function ( $raw ) use ( $allowed, $execute, $source_prefix ) {
			$sql = trim( preg_replace( '/^\s*(?:--[^\r\n]*(?:\r?\n|$))+/m', '', $raw ) );
			if ( '' === $sql ) {
				return true;
			}
			$valid = self::validate_statement( $sql, $allowed, $source_prefix );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
			if ( null === $execute ) {
				return true;
			}
			return $execute( self::rewrite_table_identifiers( $sql, $allowed, $source_prefix ) );
		};

		while ( ! feof( $stream ) ) {
			$chunk  = fread( $stream, 65536 );
			$length = strlen( $chunk );
			$total_bytes += $length;
			if ( $total_bytes > self::DEFAULT_MAX_DUMP_BYTES ) {
				return new WP_Error( 'sql_dump_too_large', 'SQL-Dump ueberschreitet das Groessenlimit.' );
			}
			for ( $i = 0; $i < $length; $i++ ) {
				$char       = $chunk[ $i ];
				$statement .= $char;
				if ( strlen( $statement ) > self::MAX_SQL_STATEMENT_BYTES ) {
					return new WP_Error( 'sql_statement_too_large', 'SQL-Anweisung ueberschreitet das Groessenlimit.' );
				}
				if ( $escaped ) {
					$escaped = false;
					continue;
				}
				if ( '\\' === $char && '' !== $quote ) {
					$escaped = true;
					continue;
				}
				if ( '' !== $quote ) {
					if ( $char === $quote ) {
						$quote = '';
					}
					continue;
				}
				if ( "'" === $char || '"' === $char || '`' === $char ) {
					$quote = $char;
					continue;
				}
				if ( ';' === $char ) {
					$result = $run_statement( $statement );
					if ( is_wp_error( $result ) ) {
						return $result;
					}
					$statement = '';
				}
			}
		}
		if ( trim( $statement ) !== '' ) {
			$result = $run_statement( $statement );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		return true;
	}

	private static function validate_statement( $sql, $allowed, $source_prefix = '' ) {
		global $wpdb;
		$probe = trim( rtrim( trim( $sql ), ';' ) );
		if ( preg_match( '/^SET\s+(?:NAMES\s+utf8mb4|SESSION\s+sql_mode\s*=|FOREIGN_KEY_CHECKS\s*=)/i', $probe ) ) {
			return true;
		}
		$table = '';
		$matches = array();
		if ( preg_match( '/^DROP\s+TABLE\s+IF\s+EXISTS\s+`([^`]+)`$/i', $probe, $matches ) ) {
			$table = $matches[1];
		} elseif ( preg_match( '/^CREATE\s+TABLE\s+`([^`]+)`/i', $probe, $matches ) ) {
			$table = $matches[1];
		} elseif ( preg_match( '/^INSERT\s+INTO\s+`([^`]+)`/i', $probe, $matches ) ) {
			$table = $matches[1];
		}
		if (
			'' === $table
			|| '' === $source_prefix
			|| 0 !== strpos( $table, $source_prefix )
			|| ( ! empty( $allowed ) && ! isset( $allowed[ $table ] ) )
		) {
			return new WP_Error(
				'sql_statement_blocked',
				'SQL-Dump enthaelt eine nicht freigegebene Anweisung oder Tabelle: ' . substr( $sql, 0, 120 )
			);
		}
		return true;
	}

	private static function rewrite_table_identifiers( $sql, $allowed, $source_prefix ) {
		global $wpdb;
		$target_prefix = (string) $wpdb->prefix;
		if ( $source_prefix === $target_prefix || empty( $allowed ) ) {
			return $sql;
		}

		$table_map = array();
		foreach ( array_keys( $allowed ) as $source_table ) {
			if ( 0 !== strpos( $source_table, $source_prefix ) ) {
				continue;
			}
			$table_map[ $source_table ] = $target_prefix . substr( $source_table, strlen( $source_prefix ) );
		}

		$output = '';
		$length = strlen( $sql );
		$quote  = '';
		for ( $index = 0; $index < $length; $index++ ) {
			$character = $sql[ $index ];
			if ( '' !== $quote ) {
				$output .= $character;
				if ( '\\' === $character && $index + 1 < $length ) {
					$output .= $sql[ ++$index ];
					continue;
				}
				if ( $character === $quote ) {
					$quote = '';
				}
				continue;
			}
			if ( "'" === $character || '"' === $character ) {
				$quote = $character;
				$output .= $character;
				continue;
			}
			if ( '`' !== $character ) {
				$output .= $character;
				continue;
			}
			$end = strpos( $sql, '`', $index + 1 );
			if ( false === $end ) {
				$output .= substr( $sql, $index );
				break;
			}
			$identifier = substr( $sql, $index + 1, $end - $index - 1 );
			$replacement = $table_map[ $identifier ] ?? $identifier;
			$output .= '`' . $replacement . '`';
			$index = $end;
		}
		return $output;
	}

	private static function database_connection() {
		if (!class_exists('mysqli')) {
		    return new WP_Error('mysqli_missing', 'mysqli ist fuer den Transfer-Apply erforderlich.');
		}

		$host   = DB_HOST;
		$port   = 3306;
		$socket = null;
		if ( false !== strpos( $host, ':' ) ) {
			list($host, $port_or_socket) = explode( ':', $host, 2 );
			if ( is_numeric( $port_or_socket ) ) {
				$port = (int) $port_or_socket;
			} else {
				$socket = $port_or_socket;
			}
		}
		$db        = mysqli_init();
		$connected = mysqli_real_connect(
			$db,
			$host,
			DB_USER,
			DB_PASSWORD,
			DB_NAME,
			$port,
			$socket
		);
		if ( ! $connected ) {
			return new WP_Error( 'db_connect_failed', 'Datenbankverbindung fuer Restore fehlgeschlagen: ' . mysqli_connect_error() );
		}
		return $db;
	}

	private static function capture_target_options() {
		global $wpdb;
		$rows      = $wpdb->get_results( "SELECT option_name, option_value, autoload FROM {$wpdb->options}", ARRAY_A );
		$preserved = array();
		foreach ( (array) $rows as $row ) {
			if ( ThemisDB_DB_Transfer_Service::preserve_option( $row['option_name'] ) ) {
				$preserved[] = $row;
			}
		}
		return $preserved;
	}

	private static function restore_target_options( $options ) {
		global $wpdb;
		foreach ( $options as $option ) {
			$result = $wpdb->replace(
				$wpdb->options,
				array(
					'option_name'  => $option['option_name'],
					'option_value' => $option['option_value'],
					'autoload'     => $option['autoload'],
				),
				array( '%s', '%s', '%s' )
			);
			if (false === $result) {
				return new WP_Error('target_options_restore_failed', 'Zieloptionen konnten nicht erhalten werden.');
			}
		}
		wp_cache_flush();
		return true;
	}

	private static function acquire_apply_lock() {
		ThemisDB_DB_Transfer_Service::ensure_transfer_dir();
		$path = trailingslashit(ThemisDB_DB_Transfer_Service::get_transfer_dir()) . 'apply.lock';
		$handle = fopen($path, 'c');
		if (!$handle || !flock($handle, LOCK_EX | LOCK_NB)) {
			if ($handle) {
				fclose($handle);
			}
			return false;
		}
		return $handle;
	}

	public static function release_apply_lock($handle) {
		if (is_resource($handle)) {
			flock($handle, LOCK_UN);
			fclose($handle);
		}
	}

	private static function replace_site_urls( $source_home, $source_site, $target_home, $target_site ) {
		global $wpdb;
		$replacements = array();
		if ( '' !== $source_home && $source_home !== untrailingslashit( $target_home ) ) {
			$replacements[ $source_home ] = untrailingslashit( $target_home );
		}
		if ( '' !== $source_site && $source_site !== untrailingslashit( $target_site ) ) {
			$replacements[ $source_site ] = untrailingslashit( $target_site );
		}
		if ( empty( $replacements ) ) {
			return true;
		}

		$tables = array(
			$wpdb->posts    => array( 'guid', 'post_content', 'post_excerpt' ),
			$wpdb->postmeta => array( 'meta_value' ),
			$wpdb->options  => array( 'option_value' ),
			$wpdb->usermeta => array( 'meta_value' ),
			$wpdb->comments => array( 'comment_content', 'comment_author_url' ),
		);
		foreach ( $tables as $table => $columns ) {
			foreach ( $columns as $column ) {
				$rows = $wpdb->get_results( "SELECT * FROM `{$table}` WHERE `{$column}` LIKE '%http%'", ARRAY_A );
				foreach ( (array) $rows as $row ) {
					$value   = $row[ $column ];
					$updated = self::replace_value( $value, $replacements );
					if ( $updated === $value ) {
						continue;
					}
					$primary = isset( $row['ID'] ) ? 'ID' : 'umeta_id';
					if ( ! isset( $row[ $primary ] ) && isset( $row['meta_id'] ) ) {
						$primary = 'meta_id';
					} elseif ( ! isset( $row[ $primary ] ) && isset( $row['option_id'] ) ) {
						$primary = 'option_id';
					} elseif ( ! isset( $row[ $primary ] ) && isset( $row['comment_ID'] ) ) {
						$primary = 'comment_ID';
					}
					if ( isset( $row[ $primary ] ) ) {
						$result = $wpdb->update( $table, array( $column => $updated ), array( $primary => $row[ $primary ] ), array( '%s' ), array( '%d' ) );
						if ( false === $result ) {
							return new WP_Error( 'url_replace_failed', 'URL-Ersetzung ist fehlgeschlagen.' );
						}
					}
				}
			}
		}
		return true;
	}

	private static function replace_value( $value, $replacements ) {
		$unserialized = maybe_unserialize( $value );
		if ( is_array( $unserialized ) || is_object( $unserialized ) ) {
			$copy    = $unserialized;
			$updated = self::replace_recursive( $copy, $replacements );
			return serialize( $updated );
		}
		return strtr( (string) $value, $replacements );
	}

	private static function replace_recursive( $value, $replacements ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$value[ $key ] = self::replace_recursive( $item, $replacements );
			}
			return $value;
		}
		if ( is_object( $value ) ) {
			foreach ( get_object_vars( $value ) as $key => $item ) {
				$value->$key = self::replace_recursive( $item, $replacements );
			}
			return $value;
		}
		return is_string( $value ) ? strtr( $value, $replacements ) : $value;
	}

	private static function restore_rollback( $entry ) {
		$zip = !empty($entry['zip_path'])
		    ? (string) $entry['zip_path']
		    : trailingslashit(ThemisDB_DB_Backup_Service::get_storage_dir()) . $entry['zip_filename'];
		if ( ! is_file( $zip ) ) {
			return new WP_Error('rollback_file_missing', 'Rollback-Backup fehlt.');
		}
		$temp = trailingslashit(ThemisDB_DB_Transfer_Service::get_transfer_dir()) . 'rollback-' . wp_generate_password(8, false, false);
		wp_mkdir_p( $temp );
		$extracted = self::extract_package($zip, $temp);
		if (is_wp_error($extracted)) {
			self::remove_directory($temp);
			return $extracted;
		}
		$meta = json_decode((string) file_get_contents(trailingslashit($temp) . 'backup-meta.json'), true);
		if (!is_array($meta) || empty($meta['tables'])) {
			self::remove_directory($temp);
			return new WP_Error('rollback_manifest_invalid', 'Rollback-Manifest ist ungueltig.');
		}
		$result = self::import_sql(
			trailingslashit($temp) . 'dump.sql',
			(array) ($meta['tables'] ?? array()),
			(string) ($meta['table_prefix'] ?? '')
		);
		self::remove_directory( $temp );
		return $result;
	}

	private static function recovery_bootstrap_path() {
		return trailingslashit(WP_CONTENT_DIR) . 'mu-plugins/themisdb-db-transfer-recovery.php';
	}

	private static function install_recovery_bootstrap() {
		$mu_dir = trailingslashit(WP_CONTENT_DIR) . 'mu-plugins';
		if (!wp_mkdir_p($mu_dir)) {
			return new WP_Error('recovery_bootstrap_dir', 'MU-Plugin-Verzeichnis fuer Recovery konnte nicht erstellt werden.');
		}
		$plugin_root = wp_normalize_path(THEMISDB_DB_BACKUP_PLUGIN_DIR);
		$content = "<?php\n"
			. "add_action('plugins_loaded', function () {\n"
			. '    $root = ' . var_export($plugin_root, true) . ";\n"
			. '    require_once $root . ' . var_export('includes/class-backup-service.php', true) . ";\n"
			. '    require_once $root . ' . var_export('includes/class-transfer-service.php', true) . ";\n"
			. '    require_once $root . ' . var_export('includes/class-transfer-restore.php', true) . ";\n"
			. "    ThemisDB_DB_Transfer_Restore::recover_interrupted();\n"
			. "}, PHP_INT_MAX);\n";
		if (false === file_put_contents(self::recovery_bootstrap_path(), $content, LOCK_EX)) {
			return new WP_Error('recovery_bootstrap_write', 'Recovery-Bootstrap konnte nicht installiert werden.');
		}
		return true;
	}

	private static function remove_directory( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $item ) {
			$item->isDir() ? @rmdir( $item->getPathname() ) : @unlink( $item->getPathname() );
		}
		@rmdir( $dir );
	}
}
