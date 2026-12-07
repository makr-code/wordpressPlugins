<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TDEB_Frontend {
	public static function init() {
		add_shortcode( 'themisdb_email_briefings', array( __CLASS__, 'render_shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_post_themisdb_email_briefings_subscribe', array( __CLASS__, 'handle_subscribe' ) );
		add_action( 'admin_post_nopriv_themisdb_email_briefings_subscribe', array( __CLASS__, 'handle_subscribe' ) );
		add_action( 'init', array( __CLASS__, 'handle_token_action' ) );
	}

	public static function enqueue_assets() {
		if ( is_admin() || ! is_singular() ) {
			return;
		}

		$post          = get_queried_object();
		$has_shortcode = $post instanceof WP_Post
			&& has_shortcode( (string) $post->post_content, 'themisdb_email_briefings' );
		if ( ! $has_shortcode && ! is_page( 'contact' ) ) {
			return;
		}

		wp_enqueue_style(
			'themisdb-email-briefings',
			TDEB_URL . 'assets/frontend.css',
			array(),
			(string) filemtime( TDEB_DIR . 'assets/frontend.css' )
		);
	}

	public static function render_shortcode( $atts ) {
		$atts    = shortcode_atts(
			array(
				'title'       => __( 'ThemisDB Briefings', 'themisdb-email-briefings' ),
				'description' => __( 'Produkt-News und Security Advisories, nur mit Double-Opt-in.', 'themisdb-email-briefings' ),
			),
			$atts,
			'themisdb_email_briefings'
		);
		$status  = isset( $_GET['theb_status'] ) ? sanitize_key( wp_unslash( $_GET['theb_status'] ) ) : '';
		$message = '';
		if ( 'confirm' === $status ) {
			$message = __( 'Anmeldung bestätigt. Vielen Dank.', 'themisdb-email-briefings' );
		} elseif ( 'unsubscribed' === $status ) {
			$message = __( 'Abmeldung abgeschlossen.', 'themisdb-email-briefings' );
		} elseif ( 'check-email' === $status ) {
			$message = __( 'Falls die Adresse angenommen wurde, ist eine Bestätigungs-E-Mail unterwegs.', 'themisdb-email-briefings' );
		} elseif ( 'error' === $status ) {
			$message = __( 'Die Anfrage konnte nicht verarbeitet werden.', 'themisdb-email-briefings' );
		}

		ob_start();
		?>
		<section class="themisdb-briefings" aria-labelledby="themisdb-briefings-title">
			<div class="themisdb-briefings__intro">
				<p class="themisdb-briefings__eyebrow"><?php esc_html_e( 'Newsletter + Security', 'themisdb-email-briefings' ); ?></p>
				<h2 id="themisdb-briefings-title"><?php echo esc_html( $atts['title'] ); ?></h2>
				<p><?php echo esc_html( $atts['description'] ); ?></p>
			</div>
			<?php if ( '' !== $message ) : ?>
				<p class="themisdb-briefings__notice" role="status"><?php echo esc_html( $message ); ?></p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="themisdb-briefings__form">
				<input type="hidden" name="action" value="themisdb_email_briefings_subscribe">
				<input type="hidden" name="return_url" value="<?php echo esc_url( self::current_url() ); ?>">
				<?php wp_nonce_field( 'themisdb_email_briefings_subscribe' ); ?>
				<div class="themisdb-briefings__trap" aria-hidden="true">
					<label for="theb-company"><?php esc_html_e( 'Firma', 'themisdb-email-briefings' ); ?></label>
					<input id="theb-company" type="text" name="company" tabindex="-1" autocomplete="off">
				</div>
				<label for="theb-email"><?php esc_html_e( 'E-Mail-Adresse', 'themisdb-email-briefings' ); ?></label>
				<input id="theb-email" type="email" name="email" autocomplete="email" required>
				<fieldset>
					<legend><?php esc_html_e( 'Gewünschte Briefings', 'themisdb-email-briefings' ); ?></legend>
					<?php foreach ( TDEB_Subscribers::categories() as $key => $label ) : ?>
						<label>
							<input type="checkbox" name="categories[]" value="<?php echo esc_attr( $key ); ?>">
							<?php echo esc_html( $label ); ?>
						</label>
					<?php endforeach; ?>
				</fieldset>
				<label class="themisdb-briefings__consent">
					<input type="checkbox" name="consent" value="1" required>
					<?php esc_html_e( 'Ich willige in den Versand ein und kann mich jederzeit über jeden Briefing-Link abmelden.', 'themisdb-email-briefings' ); ?>
				</label>
				<button type="submit" class="themisdb-briefings__submit"><?php esc_html_e( 'Anmeldung anfordern', 'themisdb-email-briefings' ); ?></button>
			</form>
		</section>
		<?php
		return (string) ob_get_clean();
	}

	public static function handle_subscribe() {
		check_admin_referer( 'themisdb_email_briefings_subscribe' );
		$return_url = self::return_url_from_request();

		$honeypot = isset( $_POST['company'] ) ? trim( (string) wp_unslash( $_POST['company'] ) ) : '';
		$consent  = isset( $_POST['consent'] ) ? absint( $_POST['consent'] ) : 0;
		if ( '' !== $honeypot || 1 !== $consent || ! self::check_rate_limit() ) {
			wp_safe_redirect( add_query_arg( 'theb_status', 'check-email', $return_url ) );
			exit;
		}

		$email        = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$categories   = isset( $_POST['categories'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['categories'] ) ) : array();
		$consent_text = __( 'Double-Opt-in für ausgewählte ThemisDB E-Mail-Briefings; Abmeldung über jeden Versand.', 'themisdb-email-briefings' );
		$result       = TDEB_Subscribers::subscribe(
			$email,
			$categories,
			'shortcode',
			self::client_ip(),
			$consent_text
		);

		$status = 'check-email';
		if ( ! is_wp_error( $result ) ) {
			if ( empty( $result['already_subscribed'] ) ) {
				$mail_sent = TDEB_Mailer::send_confirmation( $result['email'], $result['token'] );
				$status    = $mail_sent ? 'check-email' : 'error';
			}
		}

		wp_safe_redirect( add_query_arg( 'theb_status', $status, $return_url ) );
		exit;
	}

	public static function handle_token_action() {
		$action = isset( $_GET['theb_action'] ) ? sanitize_key( wp_unslash( $_GET['theb_action'] ) ) : '';
		$token  = isset( $_GET['token'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['token'] ) ) ) : '';
		if ( '' === $action || '' === $token ) {
			return;
		}

		$status = 'error';
		if ( 'confirm' === $action && TDEB_Subscribers::confirm( $token ) ) {
			$status = 'confirm';
		} elseif ( 'unsubscribe' === $action && TDEB_Subscribers::unsubscribe( $token ) ) {
			$status = 'unsubscribed';
		}

		$destination = get_option( 'tdeb_confirmation_page_url', home_url( '/' ) );
		wp_safe_redirect( add_query_arg( 'theb_status', $status, esc_url_raw( $destination ) ) );
		exit;
	}

	private static function check_rate_limit() {
		$key   = 'tdeb_rate_' . TDEB_Subscribers::hash_ip( self::client_ip() );
		$count = (int) get_transient( $key );
		if ( $count >= 5 ) {
			return false;
		}
		set_transient( $key, $count + 1, HOUR_IN_SECONDS );
		return true;
	}

	private static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : 'unknown';
	}

	private static function return_url_from_request() {
		$url = isset( $_POST['return_url'] ) ? esc_url_raw( wp_unslash( $_POST['return_url'] ) ) : '';
		return wp_validate_redirect( $url, home_url( '/' ) );
	}

	private static function current_url() {
		$scheme = is_ssl() ? 'https' : 'http';
		$host   = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
		$path   = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		return $host ? $scheme . '://' . $host . $path : home_url( '/' );
	}
}
