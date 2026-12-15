<?php
/**
 * Plugin Name: ThemisDB Quality Meter
 * Plugin URI: https://github.com/makr-code/wordpressPlugins
 * Update URI: https://github.com/makr-code/wordpressPlugins
 * Description: KI-gestützte Qualitätsbewertung mit interaktivem Benutzer-Feedback-Slider.
 * Version: 1.0.11
 * Author: makr-code
 * Author URI: https://github.com/makr-code/wordpressPlugins
 * License: MIT
 * License URI: https://opensource.org/licenses/MIT
 * Text Domain: aqm
 * Domain Path: /languages
 * Requires at least: 5.0
 * Requires PHP: 7.4
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'AQM_VERSION',   '1.0.11' );
define( 'AQM_FILE',      __FILE__ );
define( 'AQM_DIR',       plugin_dir_path( __FILE__ ) );
define( 'AQM_URL',       plugin_dir_url( __FILE__ ) );
define( 'AQM_ASSETS',    AQM_URL . 'assets/' );

// Load updater class (prefer shared copy for uniform behavior across plugins).
if (!class_exists('ThemisDB_Plugin_Updater')) {
    $themisdb_updater_shared = dirname(AQM_DIR) . '/includes/class-themisdb-plugin-updater.php';
    $themisdb_updater_local = AQM_DIR . 'includes/class-themisdb-plugin-updater.php';

    if (file_exists($themisdb_updater_shared)) {
        require_once $themisdb_updater_shared;
    } elseif (file_exists($themisdb_updater_local)) {
        require_once $themisdb_updater_local;
    }
}

// Initialize automatic updates
if (class_exists('ThemisDB_Plugin_Updater')) {
    new ThemisDB_Plugin_Updater(
        AQM_FILE,
        'themisdb-quality-meter',
        AQM_VERSION
    );
}

require_once AQM_DIR . 'includes/class-aqm-config.php';
require_once AQM_DIR . 'includes/class-aqm-meta.php';
require_once AQM_DIR . 'includes/class-aqm-rest.php';
require_once AQM_DIR . 'includes/class-aqm-shortcode.php';
require_once AQM_DIR . 'includes/class-aqm-assets.php';

add_action( 'init',          array( 'AQM_Meta',      'register' ) );
add_action( 'rest_api_init', array( 'AQM_Rest',      'register_routes' ) );
add_action( 'init',          array( 'AQM_Shortcode', 'register' ) );
add_action(
    'template_redirect',
    static function (): void {
        if ( ! is_admin() && is_singular() ) {
            AQM_Rest::ensure_visitor_cookie();
        }
    }
);
add_action( 'wp_enqueue_scripts', array( 'AQM_Assets', 'enqueue' ) );

/**
 * Resolve AI model labels to Co-Authors Plus guest-author logins.
 *
 * @param mixed $model_names Model names as a list or delimited string.
 * @return array<int,string>
 */
function aqm_resolve_ai_coauthor_logins( $model_names ): array {
    $items = is_string( $model_names )
        ? ( preg_split( '/[\r\n,;]+/', $model_names ) ?: array() )
        : ( is_array( $model_names ) ? $model_names : array() );
    $map = array(
        'gemini' => 'google-gemini',
        'copilot' => 'github-copilot',
        'gemma4' => 'gemma4-lektor',
        'swarmui' => 'swarmui-grafiker',
        'claude' => 'anthropic-claude',
        'anthropic' => 'anthropic-claude',
        'gpt4o' => 'openai-gpt-4o',
        'llama' => 'meta-llama-3',
        'llama3' => 'meta-llama-3',
        'mistral' => 'mistral-large',
        'deepseek' => 'deepseek-r1',
        'dalle' => 'openai-dall-e',
        'stablediffusion' => 'stable-diffusion',
        'midjourney' => 'midjourney',
        'flux' => 'blackforest-flux',
    );
    $resolved = array();
    foreach ( $items as $item ) {
        $candidate = preg_replace( '/[^a-z0-9]+/', '', strtolower( (string) $item ) );
        if ( '' === $candidate ) {
            continue;
        }
        foreach ( $map as $alias => $login ) {
            if ( false !== strpos( $candidate, $alias ) || false !== strpos( $alias, $candidate ) ) {
                $resolved[] = $login;
                break;
            }
        }
    }
    return array_values( array_unique( $resolved ) );
}

/**
 * Persist AI model labels through Co-Authors Plus when it is available.
 *
 * @param int   $post_id Post ID.
 * @param mixed $model_names Model names.
 * @return void
 */
function aqm_assign_ai_coauthors_to_post( int $post_id, $model_names ): void {
    $post_id = absint( $post_id );
    if ( $post_id <= 0 || ! isset( $GLOBALS['coauthors_plus'] ) || ! is_object( $GLOBALS['coauthors_plus'] ) ) {
        return;
    }
    $logins = aqm_resolve_ai_coauthor_logins( $model_names );
    if ( ! empty( $logins ) && method_exists( $GLOBALS['coauthors_plus'], 'add_coauthors' ) ) {
        $GLOBALS['coauthors_plus']->add_coauthors( $post_id, $logins, true, 'user_login' );
    }
}

function aqm_sync_ai_coauthors_on_save( int $post_id, WP_Post $post ): void {
    if ( ! in_array( $post->post_type, array( 'post', 'page' ), true ) ) {
        return;
    }
    $models = get_post_meta( $post_id, AQM_Config::ai_coauthors_meta(), true );
    if ( '' !== trim( (string) $models ) ) {
        aqm_assign_ai_coauthors_to_post( $post_id, $models );
    }
}
add_action( 'save_post', 'aqm_sync_ai_coauthors_on_save', 20, 2 );
