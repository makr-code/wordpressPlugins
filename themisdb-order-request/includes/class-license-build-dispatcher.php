<?php
/**
 * Compatibility entry point for licensed build fulfillment.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ThemisDB_License_Build_Dispatcher {
	/**
	 * Queue a license-bound build through ThemisDB Build Fulfillment.
	 *
	 * The legacy workflow_dispatch/repository_dispatch payload is intentionally
	 * removed because it exposed raw license keys and customer PII in GitHub.
	 */
	public static function dispatch_for_license( $license_id, $mode_override = '' ) {
		unset( $mode_override );

		if ( ! class_exists( 'TDBF_Jobs' ) ) {
			return array(
				'success' => false,
				'message' => 'ThemisDB Build Fulfillment ist nicht aktiv.',
			);
		}

		$result = TDBF_Jobs::enqueue_for_license( absint( $license_id ) );
		if ( is_wp_error( $result ) ) {
			return array(
				'success' => false,
				'message' => $result->get_error_message(),
			);
		}

		return array(
			'success' => true,
			'job_id'  => (int) $result,
			'message' => 'Lizenz-Build sicher eingeplant.',
		);
	}
}
