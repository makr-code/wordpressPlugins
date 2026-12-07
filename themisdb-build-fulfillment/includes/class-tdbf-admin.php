<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TDBF_Admin {
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_post_tdbf_dispatch_now', array( __CLASS__, 'dispatch_now' ) );
		add_action( 'admin_post_tdbf_retry_job', array( __CLASS__, 'retry_job' ) );
	}

	public static function register_settings() {
		register_setting( 'tdbf_settings', 'tdbf_github_repository', array( 'sanitize_callback' => 'sanitize_text_field' ) );
		register_setting( 'tdbf_settings', 'tdbf_github_workflow', array( 'sanitize_callback' => 'sanitize_text_field' ) );
		register_setting( 'tdbf_settings', 'tdbf_github_ref', array( 'sanitize_callback' => 'sanitize_text_field' ) );
	}

	public static function add_menu() {
		add_menu_page(
			'Build Fulfillment',
			'Build Fulfillment',
			'manage_options',
			'themisdb-build-fulfillment',
			array( __CLASS__, 'render_page' ),
			'dashicons-hammer',
			57
		);
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.' ) );
		}
		$settings     = TDBF_Dispatcher::settings();
		$secret_ready = defined( 'THEMISDB_BUILD_CALLBACK_SECRET' ) && '' !== THEMISDB_BUILD_CALLBACK_SECRET;
		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name is fixed by the plugin prefix.
		$jobs = $wpdb->get_results( 'SELECT id,correlation_id,license_id,order_id,product_edition,status,attempts,last_error,created_at,dispatched_at,completed_at FROM ' . TDBF_Database::table_jobs() . ' ORDER BY id DESC LIMIT 50' );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		?>
		<div class="wrap">
			<h1>Build Fulfillment</h1>
			<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
				<?php settings_fields( 'tdbf_settings' ); ?>
				<table class="form-table">
					<tr><th><label for="tdbf-repository">GitHub Repository</label></th><td><input id="tdbf-repository" class="regular-text" name="tdbf_github_repository" value="<?php echo esc_attr( $settings['repository'] ); ?>" placeholder="owner/repository"></td></tr>
					<tr><th><label for="tdbf-workflow">Workflow-Datei</label></th><td><input id="tdbf-workflow" class="regular-text" name="tdbf_github_workflow" value="<?php echo esc_attr( $settings['workflow'] ); ?>"></td></tr>
					<tr><th><label for="tdbf-ref">Git Ref</label></th><td><input id="tdbf-ref" class="regular-text" name="tdbf_github_ref" value="<?php echo esc_attr( $settings['ref'] ); ?>"></td></tr>
					<tr><th>Callback Secret</th><td><?php echo esc_html( $secret_ready ? 'Vorhanden' : 'Fehlt (THEMISDB_BUILD_CALLBACK_SECRET)' ); ?></td></tr>
				</table>
				<?php submit_button(); ?>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="tdbf_dispatch_now">
				<?php wp_nonce_field( 'tdbf_dispatch_now' ); ?>
				<?php submit_button( 'Wartende Builds jetzt senden', 'secondary' ); ?>
			</form>
			<h2>Build-Jobs</h2>
			<table class="widefat striped">
				<thead><tr><th>ID</th><th>Build</th><th>Lizenz</th><th>Order</th><th>Edition</th><th>Status</th><th>Versuche</th><th>Fehler</th></tr></thead>
				<tbody>
				<?php foreach ( $jobs as $job ) : ?>
					<tr><td><?php echo esc_html( (string) $job->id ); ?></td><td><code><?php echo esc_html( $job->correlation_id ); ?></code></td><td><?php echo esc_html( (string) $job->license_id ); ?></td><td><?php echo esc_html( (string) $job->order_id ); ?></td><td><?php echo esc_html( $job->product_edition ); ?></td><td><?php echo esc_html( $job->status ); ?>
						<?php if ( 'failed' === $job->status ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="tdbf_retry_job">
								<input type="hidden" name="job_id" value="<?php echo esc_attr( (string) $job->id ); ?>">
								<?php wp_nonce_field( 'tdbf_retry_job' ); ?>
								<button class="button button-small">Wiederholen</button>
							</form>
						<?php endif; ?>
					</td><td><?php echo esc_html( (string) $job->attempts ); ?></td><td><?php echo esc_html( $job->last_error ); ?></td></tr>
				<?php endforeach; ?>
				<?php
				if ( empty( $jobs ) ) :
					?>
					<tr><td colspan="8">Keine Build-Jobs.</td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	public static function dispatch_now() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.' ) );
		}
		check_admin_referer( 'tdbf_dispatch_now' );
		TDBF_Dispatcher::dispatch_pending();
		wp_safe_redirect( admin_url( 'admin.php?page=themisdb-build-fulfillment' ) );
		exit;
	}

	public static function retry_job() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.' ) );
		}
		check_admin_referer( 'tdbf_retry_job' );
		TDBF_Ingestor::retry_job( isset( $_POST['job_id'] ) ? absint( $_POST['job_id'] ) : 0 );
		wp_safe_redirect( admin_url( 'admin.php?page=themisdb-build-fulfillment' ) );
		exit;
	}
}
