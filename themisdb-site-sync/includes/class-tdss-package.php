<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TDSS_Package {
	const SCHEMA = 1;
	const MAX_FILES = 50000;
	const MAX_BYTES = 268435456;

	public static function canonical( $value ) {
		return wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	public static function sign( $manifest, $secret ) {
		$unsigned = $manifest;
		unset( $unsigned['signature'] );
		return 'sha256=' . hash_hmac( 'sha256', self::canonical( $unsigned ), (string) $secret );
	}

	public static function verify_signature( $manifest, $secret ) {
		$signature = sanitize_text_field( (string) ( $manifest['signature'] ?? '' ) );
		return '' !== $signature && hash_equals( self::sign( $manifest, $secret ), $signature );
	}

	public static function safe_relative_path( $path ) {
		$path = wp_normalize_path( (string) $path );
		return '' !== $path
			&& '/' !== substr( $path, 0, 1 )
			&& false === strpos( $path, '..' )
			&& false === strpos( $path, ':' )
			&& ! preg_match( '/\.(?:php|phtml|phar|exe|dll|so|sh|bat|cmd)$/i', $path );
	}

	public static function create( $directory, $operations, $assets, $manifest ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'tdss_zip_extension', 'PHP-Extension ZipArchive ist erforderlich.' );
		}
		$storage = TDSS_State::ensure_storage();
		if ( is_wp_error( $storage ) ) {
			return $storage;
		}
		$zip_path = trailingslashit( $storage ) . sanitize_file_name( 'site-delta-v' . $manifest['revision'] . '.zip' );
		$manifest_path = trailingslashit( $directory ) . 'manifest.json';
		$operations_path = trailingslashit( $directory ) . 'operations.json';
		if (
			false === file_put_contents( $operations_path, self::canonical( $operations ) ) ||
			false === file_put_contents( $manifest_path, self::canonical( $manifest ) )
		) {
			return new WP_Error( 'tdss_package_write', 'Paketdateien konnten nicht geschrieben werden.' );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return new WP_Error( 'tdss_zip_open', 'ZIP konnte nicht erzeugt werden.' );
		}
		$zip->addFile( $manifest_path, 'manifest.json' );
		$zip->addFile( $operations_path, 'operations.json' );
		foreach ( $assets as $asset ) {
			$source = (string) ( $asset['source_path'] ?? '' );
			$name = 'assets/' . (string) ( $asset['sha256'] ?? '' );
			if ( ! is_file( $source ) || ! self::safe_relative_path( $asset['relative_path'] ?? '' ) ) {
				$zip->close();
				@unlink( $zip_path );
				return new WP_Error( 'tdss_asset_invalid', 'Ein Medien-Asset ist ungueltig.' );
			}
			$zip->addFile( $source, $name );
		}
		$zip->close();
		return array(
			'zip_path' => $zip_path,
			'zip_name' => basename( $zip_path ),
			'sha256'   => hash_file( 'sha256', $zip_path ),
			'size'     => filesize( $zip_path ),
		);
	}

	public static function verify( $zip_path, $secret ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'tdss_zip_extension', 'PHP-Extension ZipArchive ist erforderlich.' );
		}
		$size = is_file( $zip_path ) ? (int) filesize( $zip_path ) : 0;
		if ( $size <= 0 || $size > self::MAX_BYTES ) {
			return new WP_Error( 'tdss_package_size', 'Paketgroesse ist ungueltig.' );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path ) ) {
			return new WP_Error( 'tdss_zip_invalid', 'ZIP ist ungueltig.' );
		}
		$total = 0;
		$entries = array();
		if ( $zip->numFiles > self::MAX_FILES ) {
			$zip->close();
			return new WP_Error( 'tdss_zip_files', 'Paket enthaelt zu viele Dateien.' );
		}
		for ( $index = 0; $index < $zip->numFiles; $index++ ) {
			$name = (string) $zip->getNameIndex( $index );
			$stat = $zip->statIndex( $index );
			$valid_name = 'manifest.json' === $name || 'operations.json' === $name || 0 === strpos( $name, 'assets/' );
			if ( ! $valid_name || false !== strpos( $name, '..' ) || substr( $name, 0, 1 ) === '/' ) {
				$zip->close();
				return new WP_Error( 'tdss_zip_entry', 'Paket enthaelt einen ungueltigen Eintrag.' );
			}
			$total += (int) ( $stat['size'] ?? 0 );
			$entries[ $name ] = true;
			if ( $total > self::MAX_BYTES ) {
				$zip->close();
				return new WP_Error( 'tdss_zip_expanded', 'Entpackte Paketgroesse ist zu gross.' );
			}
		}

		$manifest_raw = $zip->getFromName( 'manifest.json' );
		$operations_raw = $zip->getFromName( 'operations.json' );
		$manifest = json_decode( (string) $manifest_raw, true );
		$operations = json_decode( (string) $operations_raw, true );
		if ( ! is_array( $manifest ) || ! is_array( $operations ) || (int) ( $manifest['schema_version'] ?? 0 ) !== self::SCHEMA ) {
			$zip->close();
			return new WP_Error( 'tdss_manifest_invalid', 'Manifest oder Operationen sind ungueltig.' );
		}
		if ( ! self::verify_signature( $manifest, $secret ) ) {
			$zip->close();
			return new WP_Error( 'tdss_signature_invalid', 'Manifest-Signatur ist ungueltig.' );
		}
		$operation_hash = hash( 'sha256', self::canonical( $operations ) );
		if ( ! hash_equals( (string) ( $manifest['operation_hash'] ?? '' ), $operation_hash ) ) {
			$zip->close();
			return new WP_Error( 'tdss_operation_hash', 'Operations-Hash stimmt nicht.' );
		}

		$expected_assets = (array) ( $manifest['assets'] ?? array() );
		$expected_entries = array();
		foreach ( $expected_assets as $asset ) {
			$hash = strtolower( (string) ( $asset['sha256'] ?? '' ) );
			$entry = 'assets/' . $hash;
			$expected_entries[ $entry ] = true;
			$data = $zip->getFromName( $entry );
			if ( false === $data || hash( 'sha256', $data ) !== $hash ) {
				$zip->close();
				return new WP_Error( 'tdss_asset_hash', 'Ein Medien-Asset stimmt nicht mit dem Manifest ueberein.' );
			}
		}
		foreach ( array_keys( $entries ) as $entry ) {
			if ( 0 === strpos( $entry, 'assets/' ) && empty( $expected_entries[ $entry ] ) ) {
				$zip->close();
				return new WP_Error( 'tdss_asset_unexpected', 'Paket enthaelt ein nicht deklariertes Asset.' );
			}
		}
		$zip->close();
		return array(
			'manifest'   => $manifest,
			'operations' => $operations,
		);
	}

	public static function extract( $zip_path, $target ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'tdss_zip_extension', 'PHP-Extension ZipArchive ist erforderlich.' );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path ) ) {
			return new WP_Error( 'tdss_zip_invalid', 'ZIP ist ungueltig.' );
		}
		wp_mkdir_p( $target );
		for ( $index = 0; $index < $zip->numFiles; $index++ ) {
			$name = (string) $zip->getNameIndex( $index );
			$allowed = 'manifest.json' === $name || 'operations.json' === $name || 0 === strpos( $name, 'assets/' );
			if ( ! $allowed || false !== strpos( $name, '..' ) ) {
				$zip->close();
				return new WP_Error( 'tdss_zip_entry', 'Paket enthaelt einen ungueltigen Eintrag.' );
			}
		}
		$result = $zip->extractTo( $target );
		$zip->close();
		return true === $result ? true : new WP_Error( 'tdss_extract_failed', 'Paket konnte nicht entpackt werden.' );
	}
}
