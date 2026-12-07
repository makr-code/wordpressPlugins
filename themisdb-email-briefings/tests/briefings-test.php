<?php

if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) || ! is_readable( $argv[1] ) ) {
	fwrite( STDERR, "Usage: php briefings.test.php /path/to/wp-load.php\n" );
	exit( 1 );
}

require $argv[1];

$checks = 0;
$check  = static function ( $condition, $message ) use ( &$checks ) {
	if ( ! $condition ) {
		fwrite( STDERR, 'FAIL: ' . $message . PHP_EOL );
		exit( 1 );
	}
	++$checks;
	echo 'PASS: ' . $message . PHP_EOL;
};

$check( class_exists( 'TDEB_Frontend' ), 'Briefings plugin bootstrap is active' );
$check( shortcode_exists( 'themisdb_email_briefings' ), 'Public briefing shortcode is registered' );
$admin_source  = file_get_contents( TDEB_DIR . 'includes/class-tdeb-admin.php' );
$plugin_source = file_get_contents( TDEB_FILE );
$check( false !== strpos( $admin_source, 'paginate_links(' ) && false === strpos( $admin_source, 'LIMIT 100' ), 'Subscriber administration paginates all retained records' );
$check( false !== strpos( $plugin_source, 'Requires at least: 5.8' ), 'Declared WordPress minimum matches runtime APIs' );
$check( has_action( 'admin_post_nopriv_themisdb_email_briefings_subscribe' ) !== false, 'Guest subscription uses a protected admin-post handler' );
$check( has_action( TDEB_Mailer::CRON_HOOK ) !== false, 'Briefing queue has a cron dispatcher' );
$check( TDEB_Subscribers::normalize_categories( array( 'security', 'invalid', 'newsletter', 'security' ) ) === array( 'newsletter', 'security' ), 'Unknown subscription categories are rejected and duplicates removed' );
$check( 64 === strlen( TDEB_Subscribers::hash_token( 'audit-token' ) ), 'Consent tokens use fixed-length HMAC hashes' );
$html = TDEB_Frontend::render_shortcode( array() );
$check( false !== strpos( $html, 'name="consent"' ) && false !== strpos( $html, 'name="_wpnonce"' ), 'Signup requires explicit consent and carries a WordPress nonce' );
$check( false !== strpos( $html, esc_html( TDEB_Frontend::consent_text() ) ), 'Displayed consent wording comes from the audit-text provider' );
$check( false !== strpos( $html, 'name="categories[]"' ) && false !== strpos( $html, 'name="company"' ), 'Signup offers categories and a honeypot' );
$token = TDEB_Subscribers::unsubscribe_token_for( 42 );
$check( 42 === absint( strstr( $token, '.', true ) ) && strlen( $token ) > 64, 'Unsubscribe tokens are stable and encode a verifiable subscriber identity' );

$audit_email  = 'briefings-audit-' . wp_generate_uuid4() . '@example.invalid';
$subscription = TDEB_Subscribers::subscribe(
	$audit_email,
	array( 'newsletter', 'security' ),
	'integration-test',
	'127.0.0.1',
	TDEB_Frontend::consent_text()
);
$check( ! is_wp_error( $subscription ), 'A consented subscription is persisted' );
if ( ! is_wp_error( $subscription ) ) {
	$subscriber = TDEB_Subscribers::get_subscriber( $subscription['id'] );
	$check( TDEB_Subscribers::STATUS_PENDING === $subscriber->status, 'New subscriptions remain pending until confirmation' );
	$check( TDEB_Frontend::consent_text() === $subscriber->consent_text, 'Stored consent text exactly matches the displayed wording' );
	$check( TDEB_Subscribers::confirm( $subscription['token'] ), 'Confirmation activates a pending subscription' );
	$repeat                  = TDEB_Subscribers::subscribe(
		$audit_email,
		array( 'security' ),
		'third-party-repeat',
		'127.0.0.2',
		'Unauthorized repeat request'
	);
	$subscriber_after_repeat = TDEB_Subscribers::get_subscriber( $subscription['id'] );
	$check(
		! is_wp_error( $repeat )
		&& ! empty( $repeat['already_subscribed'] )
		&& TDEB_Subscribers::STATUS_CONFIRMED === $subscriber_after_repeat->status
		&& 'newsletter,security' === $subscriber_after_repeat->categories,
		'Public resubmission cannot disable or rewrite a confirmed subscription'
	);

	global $wpdb;
	$wpdb->insert(
		TDEB_Database::table_campaigns(),
		array(
			'category'   => TDEB_Subscribers::CATEGORY_NEWSLETTER,
			'subject'    => 'Briefings queue audit',
			'body'       => 'Queue audit body',
			'status'     => 'draft',
			'created_by' => 0,
			'created_at' => current_time( 'mysql' ),
		),
		array( '%s', '%s', '%s', '%s', '%d', '%s' )
	);
	$campaign_id = (int) $wpdb->insert_id;
	$mail_filter = static function () {
		return true;
	};
	add_filter( 'pre_wp_mail', $mail_filter );
	$check( TDEB_Mailer::queue_campaign( $campaign_id ), 'Draft campaigns can be queued once' );
	$wpdb->insert(
		TDEB_Database::table_deliveries(),
		array(
			'campaign_id'   => $campaign_id,
			'subscriber_id' => (int) $subscription['id'],
			'status'        => 'pending',
			'created_at'    => current_time( 'mysql' ),
		),
		array( '%d', '%d', '%s', '%s' )
	);
	$pending_claim = (int) $wpdb->insert_id;
	$check( 0 === TDEB_Mailer::dispatch_queued( 50 ), 'Active pending claims are not sent by another dispatcher' );
	// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name is fixed by the plugin prefix.
	$pending_campaign = $wpdb->get_var(
		$wpdb->prepare( 'SELECT status FROM ' . TDEB_Database::table_campaigns() . ' WHERE id = %d', $campaign_id )
	);
	// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
	$check( 'queued' === $pending_campaign, 'Pending deliveries keep campaigns queued' );
	$wpdb->delete( TDEB_Database::table_deliveries(), array( 'id' => $pending_claim ), array( '%d' ) );
	$check( 1 === TDEB_Mailer::dispatch_queued( 50 ), 'Queued campaign sends to one confirmed subscriber' );
	$check( 0 === TDEB_Mailer::dispatch_queued( 50 ), 'Delivery rows prevent duplicate sends' );
	remove_filter( 'pre_wp_mail', $mail_filter );
	// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table names are fixed by the plugin prefix.
	$delivery = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . TDEB_Database::table_deliveries() . ' WHERE campaign_id = %d', $campaign_id ) );
	$campaign = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . TDEB_Database::table_campaigns() . ' WHERE id = %d', $campaign_id ) );
	// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
	$check( $delivery && 'sent' === $delivery->status, 'Successful deliveries are audited' );
	$check( $campaign && 'sent' === $campaign->status, 'Successful campaign completion is recorded' );
	$wpdb->delete( TDEB_Database::table_deliveries(), array( 'campaign_id' => $campaign_id ), array( '%d' ) );
	$wpdb->delete( TDEB_Database::table_campaigns(), array( 'id' => $campaign_id ), array( '%d' ) );

	$wpdb->insert(
		TDEB_Database::table_campaigns(),
		array(
			'category'   => TDEB_Subscribers::CATEGORY_SECURITY,
			'subject'    => 'Briefings failure audit',
			'body'       => 'Failure audit body',
			'status'     => 'draft',
			'created_by' => 0,
			'created_at' => current_time( 'mysql' ),
		),
		array( '%s', '%s', '%s', '%s', '%d', '%s' )
	);
	$failed_campaign_id  = (int) $wpdb->insert_id;
	$mail_failure_filter = static function () {
		return false;
	};
	add_filter( 'pre_wp_mail', $mail_failure_filter );
	TDEB_Mailer::queue_campaign( $failed_campaign_id );
	TDEB_Mailer::dispatch_queued( 50 );
	remove_filter( 'pre_wp_mail', $mail_failure_filter );
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name is fixed by the plugin prefix.
	$failed_campaign = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . TDEB_Database::table_campaigns() . ' WHERE id = %d', $failed_campaign_id ) );
	$check( $failed_campaign && 'sent_with_failures' === $failed_campaign->status, 'Mail failures remain visible in campaign status' );
	$wpdb->delete( TDEB_Database::table_deliveries(), array( 'campaign_id' => $failed_campaign_id ), array( '%d' ) );
	$wpdb->delete( TDEB_Database::table_campaigns(), array( 'id' => $failed_campaign_id ), array( '%d' ) );

	$check( TDEB_Subscribers::unsubscribe( TDEB_Subscribers::unsubscribe_token_for( $subscription['id'] ) ), 'Signed unsubscribe links deactivate a subscriber' );
	$wpdb->delete( TDEB_Database::table_subscribers(), array( 'id' => (int) $subscription['id'] ), array( '%d' ) );
}

echo $checks . ' email briefing checks passed.' . PHP_EOL;
