<?php
if (!defined('THEMISDB_E2E_TEST_ENV') || THEMISDB_E2E_TEST_ENV !== true ||
    !defined('WP_HTTP_BLOCK_EXTERNAL') || WP_HTTP_BLOCK_EXTERNAL !== true ||
    wp_get_environment_type() !== 'local') {
    exit('The E2E mail capture requires the isolated test configuration.');
}

add_filter('pre_wp_mail', static function ($result, $mail) {
    $mail['e2e_attachments'] = array();
    foreach ((array) $mail['attachments'] as $attachment) {
        $contents = file_get_contents($attachment);
        if ($contents === false) {
            error_log('E2E mail capture could not read an attachment.');
            return false;
        }
        $mail['e2e_attachments'][] = base64_encode($contents);
    }
    $messages = get_option('themisdb_e2e_mail_capture', array());
    $messages[] = $mail;
    update_option('themisdb_e2e_mail_capture', $messages, false);
    return true;
}, PHP_INT_MAX, 2);

add_action('phpmailer_init', static function ($mailer) {
    $mailer->isSendmail();
    $mailer->Sendmail = '/bin/false';
}, PHP_INT_MAX);

$identity = static function () {
    wp_send_json_success(array('marker' => get_option('themisdb_e2e_marker')));
};
add_action('wp_ajax_nopriv_themisdb_e2e_identity', $identity);
add_action('wp_ajax_themisdb_e2e_identity', $identity);

$session_identity = static function () {
    $session = ThemisDB_Support_Customer_Session_Manager::resolve_session_from_request();
    $account = $session
        ? ThemisDB_Support_Customer_Account_Repository::find_by_id((int) $session['customer_account_id'])
        : null;
    $license = $session
        ? ThemisDB_Support_Customer_Auth::valid_license_customer((int) $session['license_id'])
        : null;
    wp_send_json_success(array(
        'session_account_id' => $session ? (int) $session['customer_account_id'] : 0,
        'session_license_id' => $session ? (int) $session['license_id'] : 0,
        'account_status' => $account ? $account['account_status'] : '',
        'account_email' => $account ? $account['customer_email'] : '',
        'license_status' => $license ? $license['license_status'] : '',
        'license_email' => $license ? $license['customer_email'] : '',
        'authenticated' => ThemisDB_Support_Customer_Context::is_customer_authenticated(),
    ));
};
add_action('wp_ajax_nopriv_themisdb_e2e_session', $session_identity);
add_action('wp_ajax_themisdb_e2e_session', $session_identity);
