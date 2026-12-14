<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ThemisDB_DB_Transfer_Client {
    const CRON_HOOK = 'themisdb_db_backup_transfer_push';
    const JOB_OPTION = 'themisdb_db_backup_push_job';
    const CHUNKS_PER_RUN = 2;

    public static function init() {
        add_action(self::CRON_HOOK, array(__CLASS__, 'process_queued'));
    }

    public static function queue_push($remote_url, $secret) {
        if (
            '' === trim($remote_url)
            || !ThemisDB_DB_Transfer_Service::valid_secret($secret)
            || 'https' !== wp_parse_url($remote_url, PHP_URL_SCHEME)
        ) {
            return new WP_Error('remote_invalid', 'Remote-URL muss HTTPS sein und ein starkes Transfer-Secret benoetigen.');
        }
        $job = get_option(self::JOB_OPTION, array());
        if (in_array($job['status'] ?? '', array('preparing', 'uploading', 'verifying'), true)) {
            return new WP_Error('push_already_running', 'Es laeuft bereits ein Remote-Transfer.');
        }
        update_option(
            self::JOB_OPTION,
            array(
                'id' => strtolower(str_replace('-', '', wp_generate_uuid4())),
                'status' => 'preparing',
                'remote_url' => untrailingslashit(esc_url_raw($remote_url)),
                'chunk' => 0,
                'created_at' => current_time('mysql'),
                'updated_at' => current_time('mysql'),
            ),
            false
        );
        wp_schedule_single_event(time() + 5, self::CRON_HOOK);
        return get_option(self::JOB_OPTION);
    }

    public static function get_job() {
        $job = get_option(self::JOB_OPTION, array());
        return is_array($job) ? $job : array();
    }

    public static function test_connection($remote_url, $secret) {
        $remote_url = untrailingslashit(esc_url_raw($remote_url));
        if (
            '' === $remote_url
            || !ThemisDB_DB_Transfer_Service::valid_secret($secret)
            || 'https' !== wp_parse_url($remote_url, PHP_URL_SCHEME)
        ) {
            return new WP_Error('remote_invalid', 'HTTPS-URL und starkes Transfer-Secret sind erforderlich.');
        }
        $response = self::request('POST', $remote_url . '/ping/', '{}', $secret);
        if (is_wp_error($response)) {
            return $response;
        }
        if (200 !== (int) ($response['status_code'] ?? 0)) {
            return new WP_Error('remote_test_failed', 'Remote-Verbindung fehlgeschlagen: ' . $response['body']);
        }
        $data = json_decode((string) $response['body'], true);
        if (!is_array($data) || empty($data['ok'])) {
            return new WP_Error('remote_test_invalid', 'Remote-Receiver antwortete nicht mit einem gueltigen Status.');
        }
        return $data;
    }

    public static function process_queued() {
        $job = self::get_job();
        if (empty($job['id']) || !in_array($job['status'] ?? '', array('preparing', 'uploading', 'verifying'), true)) {
            return;
        }
        wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::CRON_HOOK);
        if ('cli' !== PHP_SAPI && 'preparing' === ($job['status'] ?? '')) {
            $job['status'] = 'failed';
            $job['error'] = 'Transfer muss ueber einen WP-CLI-System-Cron ausgefuehrt werden; Plesk-FPM ist nicht geeignet.';
            $job['updated_at'] = current_time('mysql');
            update_option(self::JOB_OPTION, $job, false);
            return;
        }
        wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::CRON_HOOK);
        $lock_path = trailingslashit(ThemisDB_DB_Transfer_Service::get_transfer_dir()) . 'push.lock';
        $lock_handle = fopen($lock_path, 'c');
        if (!$lock_handle || !flock($lock_handle, LOCK_EX | LOCK_NB)) {
            if ($lock_handle) {
                fclose($lock_handle);
            }
            return;
        }

        $result = 'preparing' === $job['status']
            ? self::prepare_queued($job)
            : self::continue_upload($job);

        if (is_wp_error($result)) {
            $latest = 'uploading' === ($job['status'] ?? '') ? self::get_job() : $job;
            $latest['error'] = $result->get_error_message();
            $latest['attempts'] = (int) ($latest['attempts'] ?? 0) + 1;
            $latest['updated_at'] = current_time('mysql');
            if ('uploading' === ($job['status'] ?? '') && (int) $latest['attempts'] < 10) {
                $latest['status'] = 'uploading';
                update_option(self::JOB_OPTION, $latest, false);
                flock($lock_handle, LOCK_UN);
                fclose($lock_handle);
                return;
            }
            $latest['status'] = 'failed';
            update_option(self::JOB_OPTION, $latest, false);
            flock($lock_handle, LOCK_UN);
            fclose($lock_handle);
            return;
        }
        if (!empty($result['status']) && in_array($result['status'], array('preparing', 'uploading', 'verifying'), true)) {
            update_option(self::JOB_OPTION, $result, false);
        } else {
            update_option(self::JOB_OPTION, $result, false);
        }
        flock($lock_handle, LOCK_UN);
        fclose($lock_handle);
    }

    private static function prepare_queued($job) {
        @set_time_limit(0);
        ignore_user_abort(true);
        $secret = (string) get_option('themisdb_db_backup_remote_secret', '');
        $snapshot = ThemisDB_DB_Transfer_Service::create_transfer_snapshot();
        if (is_wp_error($snapshot)) {
            return $snapshot;
        }
        $source_path = (string) ($snapshot['zip_path'] ?? trailingslashit(ThemisDB_DB_Transfer_Service::get_transfer_dir()) . $snapshot['zip_filename']);
        $job['snapshot_path'] = $source_path;
        $job['snapshot'] = $snapshot;
        $job['sha256'] = hash_file('sha256', $source_path);
        $job['size'] = filesize($source_path);
        $job['chunks'] = (int) ceil($job['size'] / ThemisDB_DB_Transfer_Service::CHUNK_SIZE);
        $job['chunk'] = 0;
        global $wpdb;
        $manifest = array(
            'transfer_id' => $job['id'],
            'sha256' => $job['sha256'],
            'size' => $job['size'],
            'chunks' => $job['chunks'],
            'site_url' => site_url('/'),
            'home_url' => home_url('/'),
            'wp_version' => get_bloginfo('version'),
            'plugin_version' => THEMISDB_DB_BACKUP_VERSION,
            'table_prefix' => $wpdb->prefix,
        );
        $ping = self::test_connection($job['remote_url'], $secret);
        if (is_wp_error($ping)) {
            return $ping;
        }
        $started = self::request('POST', $job['remote_url'] . '/transfers/', wp_json_encode($manifest), $secret);
        if (is_wp_error($started) || 200 > (int) ($started['status_code'] ?? 0) || 300 <= (int) ($started['status_code'] ?? 0)) {
            return is_wp_error($started) ? $started : new WP_Error('transfer_begin_failed', 'Transfer konnte nicht begonnen werden: ' . $started['body']);
        }
        $job['status'] = 'uploading';
        $job['updated_at'] = current_time('mysql');
        return $job;
    }

    private static function continue_upload($job) {
        $secret = (string) get_option('themisdb_db_backup_remote_secret', '');
        $path = (string) ($job['snapshot_path'] ?? '');
        if (!is_file($path) || !is_readable($path)) {
            return new WP_Error('snapshot_missing', 'Snapshot fuer fortgesetzten Upload fehlt.');
        }
        $fh = fopen($path, 'rb');
        fseek($fh, (int) $job['chunk'] * ThemisDB_DB_Transfer_Service::CHUNK_SIZE);
        $limit = min((int) $job['chunks'], (int) $job['chunk'] + self::CHUNKS_PER_RUN);
        for ($chunk = (int) $job['chunk']; $chunk < $limit; $chunk++) {
            $data = fread($fh, ThemisDB_DB_Transfer_Service::CHUNK_SIZE);
            $result = self::request(
                'PUT',
                $job['remote_url'] . '/transfers/' . rawurlencode($job['id']) . '/chunks/' . $chunk . '/',
                $data,
                $secret,
                array(
                    'X-ThemisDB-Chunk-SHA256' => hash('sha256', $data),
                    'Content-Type' => 'application/octet-stream',
                )
            );
            if (is_wp_error($result) || 200 > (int) ($result['status_code'] ?? 0) || 300 <= (int) ($result['status_code'] ?? 0)) {
                fclose($fh);
                return is_wp_error($result) ? $result : new WP_Error('transfer_chunk_failed', 'Chunk ' . $chunk . ' konnte nicht uebertragen werden: ' . $result['body']);
            }
            $job['chunk'] = $chunk + 1;
            $job['updated_at'] = current_time('mysql');
            update_option(self::JOB_OPTION, $job, false);
        }
        fclose($fh);
        if ((int) $job['chunk'] < (int) $job['chunks']) {
            return $job;
        }

        $verified = self::request('POST', $job['remote_url'] . '/transfers/' . rawurlencode($job['id']) . '/verify/', '{}', $secret);
        if (is_wp_error($verified) || 200 > (int) ($verified['status_code'] ?? 0) || 300 <= (int) ($verified['status_code'] ?? 0)) {
            return is_wp_error($verified) ? $verified : new WP_Error('transfer_verify_failed', 'Remote-Verifikation fehlgeschlagen: ' . $verified['body']);
        }
        $job['status'] = 'verified';
        $job['updated_at'] = current_time('mysql');
        return $job;
    }

	public static function push( $remote_url, $secret ) {
		$remote_url = untrailingslashit( esc_url_raw( $remote_url ) );
		$secret     = (string) $secret;
		if ( '' === $remote_url || ! ThemisDB_DB_Transfer_Service::valid_secret( $secret ) || 'https' !== wp_parse_url( $remote_url, PHP_URL_SCHEME ) ) {
			return new WP_Error( 'remote_invalid', 'Remote-URL muss HTTPS sein und ein Transfer-Secret benoetigen.' );
		}

		$snapshot = ThemisDB_DB_Transfer_Service::create_transfer_snapshot();
		if ( is_wp_error( $snapshot ) ) {
			return $snapshot;
		}
		$source_path = (string) ( $snapshot['zip_path'] ?? trailingslashit( ThemisDB_DB_Transfer_Service::get_transfer_dir() ) . $snapshot['zip_filename'] );
		$hash        = hash_file( 'sha256', $source_path );
		$size        = filesize( $source_path );
		$chunks      = (int) ceil( $size / ThemisDB_DB_Transfer_Service::CHUNK_SIZE );
		$transfer_id = wp_generate_uuid4();

		global $wpdb;
		$manifest = array(
			'transfer_id'    => $transfer_id,
			'sha256'         => $hash,
			'size'           => $size,
			'chunks'         => $chunks,
			'site_url'       => site_url( '/' ),
			'home_url'       => home_url( '/' ),
			'wp_version'     => get_bloginfo( 'version' ),
			'plugin_version' => THEMISDB_DB_BACKUP_VERSION,
			'table_prefix'   => $wpdb->prefix,
		);
		$body     = wp_json_encode( $manifest );
		$ping = self::test_connection( $remote_url, $secret );
		if ( is_wp_error( $ping ) ) {
			return $ping;
		}

		$started = self::request( 'POST', $remote_url . '/transfers/', $body, $secret );
		if ( is_wp_error( $started ) || 200 > (int) ( $started['status_code'] ?? 0 ) || 300 <= (int) ( $started['status_code'] ?? 0 ) ) {
			return is_wp_error( $started ) ? $started : new WP_Error( 'transfer_begin_failed', 'Transfer konnte nicht begonnen werden: ' . $started['body'] );
		}

		$fh = fopen( $source_path, 'rb' );
		if ( ! $fh ) {
			return new WP_Error( 'snapshot_open_failed', 'Transfer-Snapshot konnte nicht gelesen werden.' );
		}
		for ( $chunk = 0; $chunk < $chunks; $chunk++ ) {
			$data   = fread( $fh, ThemisDB_DB_Transfer_Service::CHUNK_SIZE );
			$result = self::request(
				'PUT',
				$remote_url . '/transfers/' . rawurlencode( $transfer_id ) . '/chunks/' . $chunk . '/',
				$data,
				$secret,
				array(
					'X-ThemisDB-Chunk-SHA256' => hash( 'sha256', $data ),
					'Content-Type'            => 'application/octet-stream',
				)
			);
			if ( is_wp_error( $result ) || 200 > (int) ( $result['status_code'] ?? 0 ) || 300 <= (int) ( $result['status_code'] ?? 0 ) ) {
				fclose( $fh );
				return is_wp_error( $result ) ? $result : new WP_Error( 'transfer_chunk_failed', 'Chunk ' . $chunk . ' konnte nicht uebertragen werden: ' . $result['body'] );
			}
		}
		fclose( $fh );

		$verified = self::request( 'POST', $remote_url . '/transfers/' . rawurlencode( $transfer_id ) . '/verify/', '{}', $secret );
		if ( is_wp_error( $verified ) || 200 > (int) ( $verified['status_code'] ?? 0 ) || 300 <= (int) ( $verified['status_code'] ?? 0 ) ) {
			return is_wp_error( $verified ) ? $verified : new WP_Error( 'transfer_verify_failed', 'Remote-Verifikation fehlgeschlagen: ' . $verified['body'] );
		}

		return array(
			'transfer_id' => $transfer_id,
			'remote_url'  => $remote_url,
			'size'        => $size,
			'chunks'      => $chunks,
			'snapshot'    => $snapshot,
			'status'      => 'verified',
		);
	}

	private static function request( $method, $url, $body, $secret, $extra_headers = array() ) {
		$headers  = array_merge(
			ThemisDB_DB_Transfer_Service::secret_headers( $secret, home_url( '/' ), $body ),
			$extra_headers
		);
		$response = wp_safe_remote_request(
			$url,
			array(
				'method'             => $method,
				'timeout'            => 30,
				'redirection'        => 0,
				'reject_unsafe_urls' => true,
				'headers'            => $headers,
				'body'               => $body,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		return array(
			'status_code' => (int) wp_remote_retrieve_response_code( $response ),
			'body'        => (string) wp_remote_retrieve_body( $response ),
		);
	}
}
