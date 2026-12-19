<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TDEB_Admin {
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_post_tdeb_create_campaign', array( __CLASS__, 'create_campaign' ) );
		add_action( 'admin_post_tdeb_queue_campaign', array( __CLASS__, 'queue_campaign' ) );
		add_action( 'admin_post_tdeb_dispatch_campaigns', array( __CLASS__, 'dispatch_campaigns' ) );
		add_action( 'admin_post_tdeb_delete_subscriber', array( __CLASS__, 'delete_subscriber' ) );
	}

	public static function add_menu() {
		add_menu_page(
			__( 'E-Mail Briefings', 'themisdb-email-briefings' ),
			__( 'E-Mail Briefings', 'themisdb-email-briefings' ),
			'manage_options',
			'themisdb-email-briefings',
			array( __CLASS__, 'render_page' ),
			'dashicons-email-alt2',
			57
		);
	}

	public static function register_settings() {
		register_setting(
			'tdeb_settings',
			'tdeb_confirmation_page_url',
			array( 'sanitize_callback' => 'esc_url_raw' )
		);
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'themisdb-email-briefings' ) );
		}

		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'campaigns';
		if ( ! in_array( $tab, array( 'campaigns', 'subscribers', 'settings' ), true ) ) {
			$tab = 'campaigns';
		}
		$url = static function ( $target ) {
			return admin_url( 'admin.php?page=themisdb-email-briefings&tab=' . $target );
		};
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'ThemisDB E-Mail Briefings', 'themisdb-email-briefings' ); ?></h1>
			<?php if ( isset( $_GET['tdeb_notice'] ) ) : ?>
				<div class="notice notice-info is-dismissible"><p><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['tdeb_notice'] ) ) ); ?></p></div>
			<?php endif; ?>
			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Briefing-Verwaltung', 'themisdb-email-briefings' ); ?>">
				<a class="nav-tab <?php echo 'campaigns' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( $url( 'campaigns' ) ); ?>"><?php esc_html_e( 'Kampagnen', 'themisdb-email-briefings' ); ?></a>
				<a class="nav-tab <?php echo 'subscribers' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( $url( 'subscribers' ) ); ?>"><?php esc_html_e( 'Abonnent:innen', 'themisdb-email-briefings' ); ?></a>
				<a class="nav-tab <?php echo 'settings' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( $url( 'settings' ) ); ?>"><?php esc_html_e( 'Einstellungen', 'themisdb-email-briefings' ); ?></a>
			</nav>
			<?php
			if ( 'subscribers' === $tab ) {
				self::render_subscribers();
			} elseif ( 'settings' === $tab ) {
				self::render_settings();
			} else {
				self::render_campaigns();
			}
			?>
		</div>
		<?php
	}

	private static function render_campaigns() {
		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name is fixed by the plugin prefix.
		$campaigns = $wpdb->get_results(
			'SELECT * FROM ' . TDEB_Database::table_campaigns() . ' ORDER BY id DESC LIMIT 50'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		?>
		<h2><?php esc_html_e( 'Neue Kampagne', 'themisdb-email-briefings' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="tdeb_create_campaign">
			<?php wp_nonce_field( 'tdeb_create_campaign' ); ?>
			<table class="form-table">
				<tr><th><label for="tdeb-category"><?php esc_html_e( 'Kategorie', 'themisdb-email-briefings' ); ?></label></th><td>
					<select id="tdeb-category" name="category">
						<?php foreach ( TDEB_Subscribers::categories() as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</td></tr>
				<tr><th><label for="tdeb-subject"><?php esc_html_e( 'Betreff', 'themisdb-email-briefings' ); ?></label></th><td><input id="tdeb-subject" class="regular-text" type="text" name="subject" maxlength="255" required></td></tr>
				<tr><th><label for="tdeb-body"><?php esc_html_e( 'Inhalt', 'themisdb-email-briefings' ); ?></label></th><td><textarea id="tdeb-body" class="large-text" name="body" rows="12" required></textarea></td></tr>
			</table>
			<?php submit_button( __( 'Entwurf erstellen', 'themisdb-email-briefings' ) ); ?>
		</form>
		<h2><?php esc_html_e( 'Kampagnenstatus', 'themisdb-email-briefings' ); ?></h2>
		<table class="widefat striped"><thead><tr>
			<th><?php esc_html_e( 'ID', 'themisdb-email-briefings' ); ?></th>
			<th><?php esc_html_e( 'Kategorie', 'themisdb-email-briefings' ); ?></th>
			<th><?php esc_html_e( 'Betreff', 'themisdb-email-briefings' ); ?></th>
			<th><?php esc_html_e( 'Status', 'themisdb-email-briefings' ); ?></th>
			<th><?php esc_html_e( 'Aktion', 'themisdb-email-briefings' ); ?></th>
		</tr></thead><tbody>
		<?php foreach ( $campaigns as $campaign ) : ?>
			<tr>
				<td><?php echo esc_html( (string) $campaign->id ); ?></td>
				<td><?php echo esc_html( $campaign->category ); ?></td>
				<td><?php echo esc_html( $campaign->subject ); ?></td>
				<td><?php echo esc_html( $campaign->status ); ?></td>
				<td>
					<?php if ( 'draft' === $campaign->status ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="tdeb_queue_campaign">
							<input type="hidden" name="campaign_id" value="<?php echo esc_attr( (string) $campaign->id ); ?>">
							<?php wp_nonce_field( 'tdeb_queue_campaign' ); ?>
							<button class="button"><?php esc_html_e( 'Versand starten', 'themisdb-email-briefings' ); ?></button>
						</form>
					<?php endif; ?>
				</td>
			</tr>
		<?php endforeach; ?>
		<?php
		if ( empty( $campaigns ) ) :
			?>
			<tr><td colspan="5"><?php esc_html_e( 'Noch keine Kampagnen.', 'themisdb-email-briefings' ); ?></td></tr><?php endif; ?>
		</tbody></table>
		<?php
	}

	private static function render_subscribers() {
		global $wpdb;
		$search   = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		if ( strlen( $search ) > 254 ) {
		    $search = '';
		}
		$paged    = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$per_page = 25;
		$table    = TDEB_Database::table_subscribers();
		$where    = '';
		$args     = array();
		if ( '' !== $search ) {
			$where  = ' WHERE email LIKE %s';
			$args[] = '%' . $wpdb->esc_like( $search ) . '%';
		}
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name and column clause are fixed by the plugin.
		$count_query = 'SELECT COUNT(*) FROM ' . $table . $where;
		$total       = (int) $wpdb->get_var( '' !== $search ? $wpdb->prepare( $count_query, $args ) : $count_query );
		$query_args  = array_merge( $args, array( $per_page, ( $paged - 1 ) * $per_page ) );
		$query       = 'SELECT id,email,status,categories,confirmed_at,created_at FROM ' . $table . $where . ' ORDER BY created_at DESC LIMIT %d OFFSET %d';
		$subscribers = $wpdb->get_results( $wpdb->prepare( $query, $query_args ) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		?>
		<h2><?php esc_html_e( 'Abonnent:innen', 'themisdb-email-briefings' ); ?></h2>
		<form method="get" class="search-box">
			<input type="hidden" name="page" value="themisdb-email-briefings">
			<input type="hidden" name="tab" value="subscribers">
			<label class="screen-reader-text" for="tdeb-subscriber-search"><?php esc_html_e( 'E-Mail suchen', 'themisdb-email-briefings' ); ?></label>
			<input id="tdeb-subscriber-search" type="search" name="s" value="<?php echo esc_attr( $search ); ?>">
			<?php submit_button( __( 'Suchen', 'themisdb-email-briefings' ), 'secondary', '', false ); ?>
		</form>
		<table class="widefat striped"><thead><tr>
			<th><?php esc_html_e( 'E-Mail', 'themisdb-email-briefings' ); ?></th><th><?php esc_html_e( 'Status', 'themisdb-email-briefings' ); ?></th><th><?php esc_html_e( 'Kategorien', 'themisdb-email-briefings' ); ?></th><th><?php esc_html_e( 'Bestätigt', 'themisdb-email-briefings' ); ?></th><th><?php esc_html_e( 'Aktion', 'themisdb-email-briefings' ); ?></th>
		</tr></thead><tbody>
		<?php foreach ( $subscribers as $subscriber ) : ?>
			<tr><td><?php echo esc_html( $subscriber->email ); ?></td><td><?php echo esc_html( $subscriber->status ); ?></td><td><?php echo esc_html( $subscriber->categories ); ?></td><td><?php echo esc_html( $subscriber->confirmed_at ? $subscriber->confirmed_at : '—' ); ?></td><td>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="tdeb_delete_subscriber">
					<input type="hidden" name="subscriber_id" value="<?php echo esc_attr( (string) $subscriber->id ); ?>">
					<?php wp_nonce_field( 'tdeb_delete_subscriber' ); ?>
					<button class="button button-link-delete"><?php esc_html_e( 'Löschen', 'themisdb-email-briefings' ); ?></button>
				</form>
			</td></tr>
		<?php endforeach; ?>
		<?php if ( empty( $subscribers ) ) : ?>
			<tr><td colspan="5"><?php esc_html_e( 'Keine Abonnent:innen gefunden.', 'themisdb-email-briefings' ); ?></td></tr>
		<?php endif; ?>
		</tbody></table>
		<?php
		echo wp_kses_post(
			paginate_links(
				array(
					'base'      => add_query_arg(
						array(
							'paged' => '%#%',
							's'     => $search,
						),
						admin_url( 'admin.php?page=themisdb-email-briefings&tab=subscribers' )
					),
					'current'   => $paged,
					'total'     => max( 1, (int) ceil( $total / $per_page ) ),
					'prev_text' => '&laquo;',
					'next_text' => '&raquo;',
				)
			)
		);
		?>
	}

	private static function render_settings() {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
			<?php settings_fields( 'tdeb_settings' ); ?>
			<table class="form-table">
				<tr><th><label for="tdeb-confirmation-page"><?php esc_html_e( 'Bestätigungs-/Abmeldeseite', 'themisdb-email-briefings' ); ?></label></th><td>
					<input id="tdeb-confirmation-page" type="url" class="regular-text" name="tdeb_confirmation_page_url" value="<?php echo esc_attr( get_option( 'tdeb_confirmation_page_url', home_url( '/' ) ) ); ?>">
					<p class="description"><?php esc_html_e( 'Diese Seite sollte den Shortcode [themisdb_email_briefings] enthalten.', 'themisdb-email-briefings' ); ?></p>
				</td></tr>
			</table>
			<?php submit_button(); ?>
		</form>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="tdeb_dispatch_campaigns">
			<?php wp_nonce_field( 'tdeb_dispatch_campaigns' ); ?>
			<?php submit_button( __( 'Wartende Kampagnen jetzt verarbeiten', 'themisdb-email-briefings' ), 'secondary' ); ?>
		</form>
		<?php
	}

	public static function create_campaign() {
		self::guard( 'tdeb_create_campaign' );
		global $wpdb;
		$category   = isset( $_POST['category'] ) ? sanitize_key( wp_unslash( $_POST['category'] ) ) : '';
		$categories = array_keys( TDEB_Subscribers::categories() );
		$subject    = isset( $_POST['subject'] ) ? sanitize_text_field( wp_unslash( $_POST['subject'] ) ) : '';
		$body       = isset( $_POST['body'] ) ? wp_kses_post( wp_unslash( $_POST['body'] ) ) : '';
		if (
			! in_array( $category, $categories, true ) ||
			'' === $subject ||
			strlen( $subject ) > 255 ||
			'' === trim( wp_strip_all_tags( $body ) ) ||
			strlen( $body ) > 100000
		) {
			self::redirect( __( 'Kategorie, Betreff (max. 255 Zeichen) und Inhalt (max. 100.000 Zeichen) sind erforderlich.', 'themisdb-email-briefings' ) );
		}
		$wpdb->insert(
			TDEB_Database::table_campaigns(),
			array(
				'category'   => $category,
				'subject'    => $subject,
				'body'       => $body,
				'status'     => 'draft',
				'created_by' => get_current_user_id(),
				'created_at' => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%s', '%s', '%d', '%s' )
		);
		self::redirect( __( 'Kampagnenentwurf erstellt.', 'themisdb-email-briefings' ) );
	}

	public static function queue_campaign() {
		self::guard( 'tdeb_queue_campaign' );
		$result = TDEB_Mailer::queue_campaign( isset( $_POST['campaign_id'] ) ? absint( $_POST['campaign_id'] ) : 0 );
		self::redirect( is_wp_error( $result ) ? $result->get_error_message() : __( 'Kampagne eingeplant.', 'themisdb-email-briefings' ) );
	}

	public static function dispatch_campaigns() {
		self::guard( 'tdeb_dispatch_campaigns' );
		$sent = TDEB_Mailer::dispatch_queued( 50 );
		/* translators: %d: number of processed briefing deliveries. */
		self::redirect( sprintf( __( '%d Briefings verarbeitet.', 'themisdb-email-briefings' ), (int) $sent ) );
	}

	public static function delete_subscriber() {
		self::guard( 'tdeb_delete_subscriber' );
		global $wpdb;
		$id = isset( $_POST['subscriber_id'] ) ? absint( $_POST['subscriber_id'] ) : 0;
		$wpdb->delete( TDEB_Database::table_deliveries(), array( 'subscriber_id' => $id ), array( '%d' ) );
		$wpdb->delete( TDEB_Database::table_subscribers(), array( 'id' => $id ), array( '%d' ) );
		delete_transient( 'tdeb_unsubscribe_' . $id );
		self::redirect( __( 'Abonnent:in gelöscht.', 'themisdb-email-briefings' ), 'subscribers' );
	}

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'themisdb-email-briefings' ) );
		}
		check_admin_referer( $action );
	}

	private static function redirect( $notice, $tab = 'campaigns' ) {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => 'themisdb-email-briefings',
					'tab'         => $tab,
					'tdeb_notice' => $notice,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
}
