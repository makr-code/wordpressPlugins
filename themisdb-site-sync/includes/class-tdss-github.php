<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TDSS_GitHub {
	private $repository;
	private $token;

	public function __construct( $repository, $token ) {
		$this->repository = trim( (string) $repository );
		$this->token = (string) $token;
	}

	public function validate() {
		return 1 === preg_match( '/^[A-Za-z0-9_.-]+\\/[A-Za-z0-9_.-]+$/', $this->repository );
	}

	public function test_connection() {
		$result = $this->request( 'GET', '/repos/' . $this->repository, null );
		return is_wp_error( $result ) ? $result : array(
			'full_name' => (string) ( $result['full_name'] ?? '' ),
			'private'   => ! empty( $result['private'] ),
		);
	}

	public function create_or_resume_release( $revision, $zip_path, $asset_name, $sha256 ) {
		$tag = 'site-delta/v' . (int) $revision;
		$release = $this->request( 'GET', '/repos/' . $this->repository . '/releases/tags/' . rawurlencode( $tag ) );
		if ( is_wp_error( $release ) && 'github_http_404' !== $release->get_error_code() ) {
			return $release;
		}

		if ( is_wp_error( $release ) ) {
			$release = $this->request(
				'POST',
				'/repos/' . $this->repository . '/releases',
				array(
					'tag_name'         => $tag,
					'name'             => 'WordPress Site Delta v' . (int) $revision,
					'body'             => 'ThemisDB delta-first WordPress content release. SHA-256: `' . $sha256 . '`',
					'draft'            => true,
					'prerelease'       => false,
					'generate_release_notes' => false,
				)
			);
			if ( is_wp_error( $release ) ) {
				return $release;
			}
		}

		$upload_url = preg_replace( '/\{\?[^}]+\}/', '', (string) ( $release['upload_url'] ?? '' ) );
		$asset = $this->find_asset( $release, $asset_name );
		if ( $asset ) {
			$storage = TDSS_State::ensure_storage();
			if ( is_wp_error( $storage ) ) {
				return $storage;
			}
			$existing_path = trailingslashit( $storage ) . 'resume-' . wp_generate_password( 10, false, false ) . '.zip';
			$downloaded = $this->download_asset( $release, $asset_name, $existing_path );
			if ( is_wp_error( $downloaded ) ) {
				return $downloaded;
			}
			$existing_hash = (string) hash_file( 'sha256', $existing_path );
			@unlink( $existing_path );
			if ( ! hash_equals( strtolower( $sha256 ), strtolower( $existing_hash ) ) ) {
				return new WP_Error( 'github_release_asset_conflict', 'Das vorhandene Draft-Asset unterscheidet sich vom neu erzeugten Delta-Paket.' );
			}
		} else {
			$uploaded = $this->upload_asset( $upload_url, $zip_path, $asset_name );
			if ( is_wp_error( $uploaded ) ) {
				return $uploaded;
			}
		}

		if ( ! empty( $release['draft'] ) ) {
			$published = $this->request(
				'PATCH',
				'/repos/' . $this->repository . '/releases/' . (int) $release['id'],
				array( 'draft' => false )
			);
			if ( is_wp_error( $published ) ) {
				return $published;
			}
			$release = $published;
		}
		return $release;
	}

	public function release_for_revision( $revision ) {
		$release = $this->request(
			'GET',
			'/repos/' . $this->repository . '/releases/tags/' . rawurlencode( 'site-delta/v' . (int) $revision )
		);
		if ( is_wp_error( $release ) || ! empty( $release['draft'] ) ) {
			return is_wp_error( $release )
				? $release
				: new WP_Error( 'github_http_404', 'Release ist nicht veroeffentlicht.' );
		}
		$release['tdss_revision'] = (int) $revision;
		return $release;
	}

	public function list_releases() {
		$result = $this->request( 'GET', '/repos/' . $this->repository . '/releases?per_page=100' );
		if ( is_wp_error( $result ) || ! is_array( $result ) ) {
			return $result;
		}
		$releases = array();
		foreach ( $result as $release ) {
			$tag = (string) ( $release['tag_name'] ?? '' );
			if ( preg_match( '/^site-delta\\/v([0-9]+)$/', $tag, $matches ) && empty( $release['draft'] ) ) {
				$release['tdss_revision'] = (int) $matches[1];
				$releases[] = $release;
			}
		}
		usort(
			$releases,
			function ( $left, $right ) {
				return (int) $left['tdss_revision'] <=> (int) $right['tdss_revision'];
			}
		);
		return $releases;
	}

	public function download_asset( $release, $asset_name, $destination ) {
		$asset = $this->find_asset( $release, $asset_name );
		if ( ! $asset ) {
			return new WP_Error( 'tdss_asset_missing', 'GitHub-Release enthaelt das erwartete Asset nicht.' );
		}
		$url = 'https://api.github.com/repos/' . $this->repository . '/releases/assets/' . (int) $asset['id'];
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 300,
				'redirection'         => 3,
				'reject_unsafe_urls'  => true,
				'limit_response_size' => TDSS_Package::MAX_BYTES + 1,
				'stream'              => true,
				'filename'            => $destination,
				'headers'             => $this->headers(
					array(
						'Accept' => 'application/octet-stream',
					)
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$size = is_file( $destination ) ? (int) filesize( $destination ) : 0;
		if ( 200 !== $status || $size <= 0 || $size > TDSS_Package::MAX_BYTES ) {
			@unlink( $destination );
			return new WP_Error( 'tdss_download_failed', 'GitHub-Asset konnte nicht geladen werden.', array( 'status' => $status ) );
		}
		return $destination;
	}

	private function find_asset( $release, $name ) {
		foreach ( (array) ( $release['assets'] ?? array() ) as $asset ) {
			if ( (string) ( $asset['name'] ?? '' ) === $name ) {
				return $asset;
			}
		}
		return null;
	}

	private function upload_asset( $upload_url, $path, $name ) {
		$upload = wp_parse_url( $upload_url );
		if (
			'https' !== strtolower( (string) ( $upload['scheme'] ?? '' ) ) ||
			'uploads.github.com' !== strtolower( (string) ( $upload['host'] ?? '' ) )
		) {
			return new WP_Error( 'tdss_upload_host_blocked', 'Unerlaubtes GitHub-Upload-Ziel.' );
		}
		$stream = fopen( $path, 'rb' );
		$size = filesize( $path );
		if ( false === $stream || false === $size ) {
			return new WP_Error( 'tdss_asset_read', 'Release-Asset konnte nicht gelesen werden.' );
		}
		if ( $size <= 0 || $size > TDSS_Package::MAX_BYTES ) {
			fclose( $stream );
			return new WP_Error( 'tdss_asset_size', 'Release-Asset ueberschreitet die zulaessige Groesse.' );
		}
		if ( function_exists( 'curl_init' ) ) {
			$headers = $this->headers(
				array(
					'Content-Type'   => 'application/zip',
					'Content-Length' => (string) $size,
				)
			);
			$curl_headers = array();
			foreach ( $headers as $header => $value ) {
				$curl_headers[] = $header . ': ' . $value;
			}
			$curl = curl_init( $upload_url . '?name=' . rawurlencode( $name ) );
			curl_setopt_array(
				$curl,
				array(
					CURLOPT_POST           => true,
					CURLOPT_UPLOAD         => true,
					CURLOPT_CUSTOMREQUEST  => 'POST',
					CURLOPT_INFILE         => $stream,
					CURLOPT_INFILESIZE     => $size,
					CURLOPT_HTTPHEADER     => $curl_headers,
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_TIMEOUT        => 300,
					CURLOPT_FOLLOWLOCATION => false,
				)
			);
			$body = curl_exec( $curl );
			$status = (int) curl_getinfo( $curl, CURLINFO_RESPONSE_CODE );
			$error = curl_error( $curl );
			curl_close( $curl );
			fclose( $stream );
			if ( false === $body ) {
				return new WP_Error( 'tdss_asset_upload', 'Release-Asset konnte nicht gestreamt werden.', array( 'error' => $error ) );
			}
			$decoded = json_decode( (string) $body, true );
			if ( $status >= 200 && $status < 300 ) {
				return is_array( $decoded ) ? $decoded : array();
			}
			$message = is_array( $decoded ) ? (string) ( $decoded['message'] ?? '' ) : '';
			return new WP_Error(
				'github_http_' . $status,
				'' !== $message ? $message : 'GitHub API request failed.',
				array( 'status' => $status )
			);
		}
		rewind( $stream );
		$body = stream_get_contents( $stream );
		fclose( $stream );
		if ( false === $body ) {
			return new WP_Error( 'tdss_asset_read', 'Release-Asset konnte nicht gelesen werden.' );
		}
		$response = wp_safe_remote_request(
			$upload_url . '?name=' . rawurlencode( $name ),
			array(
				'method'              => 'POST',
				'timeout'             => 300,
				'redirection'         => 0,
				'reject_unsafe_urls'  => true,
				'limit_response_size' => 1024 * 1024,
				'headers'             => $this->headers(
					array(
						'Content-Type' => 'application/zip',
					)
				),
				'body' => $body,
			)
		);
		return $this->decode_response( $response );
	}

	private function request( $method, $endpoint, $body = null ) {
		$args = array(
			'method'              => $method,
			'timeout'             => 30,
			'redirection'         => 3,
			'reject_unsafe_urls'  => true,
			'limit_response_size' => 2 * 1024 * 1024,
			'headers'             => $this->headers( array( 'Accept' => 'application/vnd.github+json' ) ),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body'] = wp_json_encode( $body );
		}
		return $this->decode_response(
			wp_safe_remote_request( 'https://api.github.com' . $endpoint, $args )
		);
	}

	private function decode_response( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $status >= 200 && $status < 300 ) {
			return is_array( $body ) ? $body : array();
		}
		$message = is_array( $body ) ? (string) ( $body['message'] ?? '' ) : '';
		return new WP_Error( 'github_http_' . $status, '' !== $message ? $message : 'GitHub API request failed.', array( 'status' => $status ) );
	}

	private function headers( $extra = array() ) {
		$headers = array_merge(
			array(
				'User-Agent' => 'ThemisDB-Site-Sync/' . TDSS_VERSION,
			),
			$extra
		);
		if ( '' !== trim( $this->token ) ) {
			$headers['Authorization'] = 'Bearer ' . trim( $this->token );
		}
		return $headers;
	}
}
