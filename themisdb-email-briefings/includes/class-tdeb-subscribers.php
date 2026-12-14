<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TDEB_Subscribers {
	const STATUS_PENDING      = 'pending';
	const STATUS_CONFIRMED    = 'confirmed';
	const STATUS_UNSUBSCRIBED = 'unsubscribed';
	const CATEGORY_NEWSLETTER = 'newsletter';
	const CATEGORY_SECURITY   = 'security';

	public static function categories() {
		return array(
			self::CATEGORY_NEWSLETTER => __( 'Produkt-News', 'themisdb-email-briefings' ),
			self::CATEGORY_SECURITY   => __( 'Security Advisories', 'themisdb-email-briefings' ),
		);
	}

	public static function hash_token( $token ) {
		$salt = defined( 'AUTH_SALT' ) ? AUTH_SALT : wp_salt();
		return hash_hmac( 'sha256', (string) $token, $salt );
	}

	public static function hash_email( $email ) {
		return hash_hmac( 'sha256', strtolower( trim( (string) $email ) ), wp_salt( 'auth' ) );
	}

	public static function hash_ip( $ip ) {
		return hash_hmac( 'sha256', (string) $ip, wp_salt( 'nonce' ) );
	}

	public static function normalize_categories( $categories ) {
		$allowed = array_keys( self::categories() );
		$values  = array_values(
			array_unique(
				array_filter(
					array_map( 'sanitize_key', (array) $categories ),
					static function ( $value ) use ( $allowed ) {
						return in_array( $value, $allowed, true );
					}
				)
			)
		);
		sort( $values );
		return $values;
	}

	public static function subscribe( $email, $categories, $source, $ip, $consent_text ) {
		global $wpdb;

		$email    = sanitize_email( (string) $email );
		$selected = self::normalize_categories( $categories );
		if ( ! is_email( $email ) || empty( $selected ) ) {
			return new WP_Error( 'invalid_subscription', __( 'Bitte gültige E-Mail-Adresse und Briefing-Kategorie angeben.', 'themisdb-email-briefings' ) );
		}

		$token = wp_generate_password( 40, false, false );
		$hash  = self::hash_email( $email );
		$now   = current_time( 'mysql' );
		$table = TDEB_Database::table_subscribers();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is fixed by the plugin prefix.
		$existing = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE email_hash = %s", $hash ) );
		if ( $existing && self::STATUS_CONFIRMED === $existing->status ) {
			return array(
				'id'                 => (int) $existing->id,
				'email'              => $email,
				'token'              => '',
				'already_subscribed' => true,
			);
		}

		$data    = array(
			'email'                   => $email,
			'email_hash'              => $hash,
			'status'                  => self::STATUS_PENDING,
			'categories'              => implode( ',', $selected ),
			'confirmation_token_hash' => self::hash_token( $token ),
			'unsubscribe_token_hash'  => self::hash_token( wp_generate_password( 40, false, false ) ),
			'consent_text'            => sanitize_textarea_field( (string) $consent_text ),
			'consent_at'              => $now,
			'confirmed_at'            => null,
			'unsubscribed_at'         => null,
			'ip_hash'                 => self::hash_ip( $ip ),
			'source'                  => sanitize_key( (string) $source ),
			'created_at'              => $existing ? $existing->created_at : $now,
			'updated_at'              => $now,
		);
		$formats = array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' );

		$result = $existing
			? $wpdb->update(
				$table,
				$data,
				array(
					'id'                      => (int) $existing->id,
					'status'                  => $existing->status,
					'confirmation_token_hash' => $existing->confirmation_token_hash,
				),
				$formats,
				array( '%d', '%s', '%s' )
			)
			: $wpdb->insert( $table, $data, $formats );
		if ( false === $result ) {
			return new WP_Error( 'subscription_store_failed', __( 'Eintrag konnte nicht gespeichert werden.', 'themisdb-email-briefings' ) );
		}
		if ( $existing && 1 !== (int) $result ) {
			return new WP_Error( 'subscription_changed', __( 'Die Anmeldung wurde zwischenzeitlich verändert. Bitte erneut anfordern.', 'themisdb-email-briefings' ) );
		}

		$id                = $existing ? (int) $existing->id : (int) $wpdb->insert_id;
		$unsubscribe_token = self::unsubscribe_token_for( $id );
		$wpdb->update(
			$table,
			array( 'unsubscribe_token_hash' => self::hash_token( $unsubscribe_token ) ),
			array( 'id' => $id ),
			array( '%s' ),
			array( '%d' )
		);

		return array(
			'id'    => $id,
			'email' => $email,
			'token' => $token,
		);
	}

	public static function confirm( $token ) {
		global $wpdb;

		$table      = TDEB_Database::table_subscribers();
		$token_hash = self::hash_token( $token );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is fixed by the plugin prefix.
		$record = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE confirmation_token_hash = %s AND status = %s",
				$token_hash,
				self::STATUS_PENDING
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $record ) {
			return false;
		}

		$result = $wpdb->update(
			$table,
			array(
				'status'                  => self::STATUS_CONFIRMED,
				'confirmed_at'            => current_time( 'mysql' ),
				'confirmation_token_hash' => '',
				'updated_at'              => current_time( 'mysql' ),
			),
			array(
				'id'                      => (int) $record->id,
				'status'                  => self::STATUS_PENDING,
				'confirmation_token_hash' => $token_hash,
			),
			array( '%s', '%s', '%s', '%s' ),
			array( '%d', '%s', '%s' )
		);
		return 1 === (int) $result;
	}

	public static function unsubscribe( $token ) {
		global $wpdb;

		$table     = TDEB_Database::table_subscribers();
		$separator = strrpos( (string) $token, '.' );
		$id        = $separator ? absint( substr( (string) $token, 0, $separator ) ) : 0;
		if ( $id <= 0 || ! hash_equals( self::unsubscribe_token_for( $id ), (string) $token ) ) {
			return false;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is fixed by the plugin prefix.
		$record = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE id = %d AND unsubscribe_token_hash = %s",
				$id,
				self::hash_token( $token )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $record ) {
			return false;
		}

		return false !== $wpdb->update(
			$table,
			array(
				'status'          => self::STATUS_UNSUBSCRIBED,
				'unsubscribed_at' => current_time( 'mysql' ),
				'updated_at'      => current_time( 'mysql' ),
			),
			array( 'id' => (int) $record->id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);
	}

	public static function unsubscribe_url_for( $subscriber_id ) {
		$token = self::unsubscribe_token_for( $subscriber_id );
		return add_query_arg(
			array(
				'theb_action' => 'unsubscribe',
				'token'       => rawurlencode( $token ),
			),
			home_url( '/' )
		);
	}

	public static function unsubscribe_token_for( $subscriber_id ) {
		$id   = (string) absint( $subscriber_id );
		$salt = defined( 'NONCE_SALT' ) ? NONCE_SALT : wp_salt( 'nonce' );
		return $id . '.' . hash_hmac( 'sha256', $id, $salt );
	}

	public static function get_subscriber( $id ) {
		global $wpdb;
		$table = TDEB_Database::table_subscribers();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is fixed by the plugin prefix.
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", absint( $id ) ) );
	}
}
