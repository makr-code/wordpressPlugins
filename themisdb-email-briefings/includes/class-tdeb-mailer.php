<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TDEB_Mailer {
	const CRON_HOOK = 'themisdb_email_briefings_dispatch';

	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'dispatch_queued' ) );
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 300, 'hourly', self::CRON_HOOK );
		}
	}

	public static function send_confirmation( $email, $raw_token ) {
		$url = add_query_arg(
			array(
				'theb_action' => 'confirm',
				'token'       => rawurlencode( $raw_token ),
			),
			home_url( '/' )
		);
		/* translators: %s: site name. */
		$subject = sprintf( __( 'Bestätige dein %s E-Mail-Abo', 'themisdb-email-briefings' ), get_bloginfo( 'name' ) );
		/* translators: %s: email confirmation URL. */
		$body = sprintf(
			/* translators: %s: email confirmation URL. */
			__( "Bitte bestätige deine Anmeldung:\n\n%s\n\nWenn du dich nicht angemeldet hast, ignoriere diese Nachricht.", 'themisdb-email-briefings' ),
			$url
		);

		return wp_mail( $email, $subject, $body );
	}

	public static function queue_campaign( $campaign_id ) {
		global $wpdb;

		$table  = TDEB_Database::table_campaigns();
		$result = $wpdb->update(
			$table,
			array( 'status' => 'queued' ),
			array(
				'id'     => absint( $campaign_id ),
				'status' => 'draft',
			),
			array( '%s' ),
			array( '%d', '%s' )
		);

		if ( 1 !== (int) $result ) {
			return new WP_Error( 'queue_failed', __( 'Kampagne konnte nicht eingeplant werden.', 'themisdb-email-briefings' ) );
		}

		return true;
	}

	public static function dispatch_queued( $limit = 50 ) {
		global $wpdb;

		$stale_before = wp_date( 'Y-m-d H:i:s', time() - 30 * MINUTE_IN_SECONDS );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name is fixed by the plugin prefix.
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM ' . TDEB_Database::table_deliveries() . ' WHERE status = %s AND created_at < %s',
				'pending',
				$stale_before
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name is fixed by the plugin prefix.
		$campaigns = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . TDEB_Database::table_campaigns() . ' WHERE status = %s ORDER BY created_at ASC LIMIT 1',
				'queued'
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		if ( empty( $campaigns ) ) {
			return 0;
		}

		$campaign = $campaigns[0];
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table names are fixed by the plugin prefix.
		$subscribers = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT s.*
				FROM ' . TDEB_Database::table_subscribers() . ' s
				LEFT JOIN ' . TDEB_Database::table_deliveries() . ' d
					ON d.campaign_id = %d AND d.subscriber_id = s.id
				WHERE s.status = %s
					AND FIND_IN_SET(%s, s.categories) > 0
					AND d.id IS NULL
				ORDER BY s.id ASC
				LIMIT %d',
				(int) $campaign->id,
				TDEB_Subscribers::STATUS_CONFIRMED,
				$campaign->category,
				max( 1, absint( $limit ) )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

		$sent = 0;
		foreach ( $subscribers as $subscriber ) {
			$delivery_id = self::create_delivery( (int) $campaign->id, (int) $subscriber->id );
			if ( 0 === $delivery_id ) {
				continue;
			}
			$body            = wp_strip_all_tags( (string) $campaign->body );
			$unsubscribe_url = TDEB_Subscribers::unsubscribe_url_for( (int) $subscriber->id );
			/* translators: %s: token-based unsubscribe URL. */
			$body .= "\n\n" . sprintf( __( 'Abmelden: %s', 'themisdb-email-briefings' ), $unsubscribe_url );

			$mail_sent = wp_mail( $subscriber->email, $campaign->subject, $body );
			self::finish_delivery( $delivery_id, $mail_sent, $mail_sent ? '' : 'wp_mail() returned false' );
			if ( $mail_sent ) {
				++$sent;
			}
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table names are fixed by the plugin prefix.
		$remaining = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM ' . TDEB_Database::table_subscribers() . ' s
				LEFT JOIN ' . TDEB_Database::table_deliveries() . ' d
					ON d.campaign_id = %d AND d.subscriber_id = s.id
				WHERE s.status = %s AND FIND_IN_SET(%s, s.categories) > 0 AND d.id IS NULL',
				(int) $campaign->id,
				TDEB_Subscribers::STATUS_CONFIRMED,
				$campaign->category
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		if ( 0 === $remaining ) {
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name is fixed by the plugin prefix.
			$pending = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM ' . TDEB_Database::table_deliveries() . ' WHERE campaign_id = %d AND status = %s',
					(int) $campaign->id,
					'pending'
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
			if ( $pending > 0 ) {
				return $sent;
			}

			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name is fixed by the plugin prefix.
			$failures = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM ' . TDEB_Database::table_deliveries() . ' WHERE campaign_id = %d AND status = %s',
					(int) $campaign->id,
					'failed'
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->update(
				TDEB_Database::table_campaigns(),
				array(
					'status'  => $failures > 0 ? 'sent_with_failures' : 'sent',
					'sent_at' => current_time( 'mysql' ),
				),
				array( 'id' => (int) $campaign->id ),
				array( '%s', '%s' ),
				array( '%d' )
			);
		}

		return $sent;
	}

	private static function create_delivery( $campaign_id, $subscriber_id ) {
		global $wpdb;
		$result = $wpdb->insert(
			TDEB_Database::table_deliveries(),
			array(
				'campaign_id'   => $campaign_id,
				'subscriber_id' => $subscriber_id,
				'status'        => 'pending',
				'created_at'    => current_time( 'mysql' ),
			),
			array( '%d', '%d', '%s', '%s' )
		);
		return 1 === (int) $result ? (int) $wpdb->insert_id : 0;
	}

	private static function finish_delivery( $delivery_id, $sent, $error ) {
		global $wpdb;
		$wpdb->update(
			TDEB_Database::table_deliveries(),
			array(
				'status'        => $sent ? 'sent' : 'failed',
				'error_message' => sanitize_text_field( $error ),
				'sent_at'       => $sent ? current_time( 'mysql' ) : null,
			),
			array( 'id' => (int) $delivery_id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);
	}
}
