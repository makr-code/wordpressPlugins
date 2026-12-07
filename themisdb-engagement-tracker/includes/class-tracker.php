<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * REST endpoint and JS enqueueing for engagement event tracking.
 */
class TDET_Tracker {

    const META_VIEWS       = '_themisdb_views';
    const META_READS       = '_themisdb_read_completions';
    const META_PLAYS       = '_themisdb_podcast_plays';
    const META_COMPLETIONS = '_themisdb_podcast_completions';

    const VALID_EVENTS = [ 'view', 'read', 'podcast_play', 'podcast_complete' ];
    private static ?self $instance = null;

    public static function get_instance(): self {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action( 'rest_api_init',     [ $this, 'register_routes' ] );
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_tracker_js' ] );
    }

    // -------------------------------------------------------------------------
    // REST route
    // -------------------------------------------------------------------------

    public function register_routes(): void {
        register_rest_route(
            'themisdb/v1',
            '/track',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'handle_track' ],
                'permission_callback' => [ $this, 'check_track_permission' ],
                'args'                => [
                    'post_id' => [
                        'required'          => true,
                        'validate_callback' => fn( $v ) => is_numeric( $v ) && (int) $v > 0,
                        'sanitize_callback' => 'absint',
                    ],
                    'event' => [
                        'required'          => true,
                        'validate_callback' => fn( $v ) => in_array( $v, self::VALID_EVENTS, true ),
                        'sanitize_callback' => 'sanitize_key',
                    ],
                ],
            ]
        );
    }

    public function check_track_permission( WP_REST_Request $request ): bool {
        $nonce = (string) $request->get_header( 'X-WP-Nonce' );
        $visitor_token = (string) $request->get_header( 'X-TDET-Visitor' );
        $expected = self::get_request_visitor_token();
        return (bool) wp_verify_nonce( $nonce, 'wp_rest' ) &&
            '' !== $expected &&
            hash_equals( $expected, $visitor_token );
    }

    public function handle_track( WP_REST_Request $request ): WP_REST_Response {
        $post_id = $request->get_param( 'post_id' );
        $event   = $request->get_param( 'event' );

        $post = get_post( $post_id );
        if ( ! $post || 'publish' !== $post->post_status ) {
            return new WP_REST_Response( [ 'error' => 'invalid_post' ], 404 );
        }

        $meta_map = [
            'view'             => self::META_VIEWS,
            'read'             => self::META_READS,
            'podcast_play'     => self::META_PLAYS,
            'podcast_complete' => self::META_COMPLETIONS,
        ];

        $meta_key = $meta_map[ $event ] ?? null;
        if ( ! $meta_key ) {
            return new WP_REST_Response( [ 'error' => 'unknown_event' ], 400 );
        }

        $event_key = 'tdet_seen_' . hash(
            'sha256',
            self::get_request_visitor_token() . '|' . $post_id . '|' . $event
        );
        if ( get_transient( $event_key ) ) {
            return new WP_REST_Response( [ 'ok' => true, 'duplicate' => true ], 200 );
        }
        set_transient( $event_key, 1, DAY_IN_SECONDS );

        $current = (int) get_post_meta( $post_id, $meta_key, true );
        update_post_meta( $post_id, $meta_key, $current + 1 );

        // Recalculate and persist engagement bonus after every event.
        $bonus = TDET_Score::calculate_bonus( $post_id );
        update_post_meta( $post_id, '_themisdb_engagement_score', $bonus );

        return new WP_REST_Response( [ 'ok' => true, 'bonus' => $bonus ], 200 );
    }

    // -------------------------------------------------------------------------
    // Frontend JS
    // -------------------------------------------------------------------------

    public function enqueue_tracker_js(): void {
        if ( ! is_singular() ) {
            return;
        }

        $post_id = get_the_ID();

        wp_enqueue_script(
            'tdet-tracker',
            TDET_URL . 'assets/js/tracker.js',
            [],
            TDET_VERSION,
            true
        );

        wp_localize_script(
            'tdet-tracker',
            'tdetConfig',
            [
                'restUrl'    => rest_url( 'themisdb/v1/track' ),
                'nonce'      => wp_create_nonce( 'wp_rest' ),
                'visitorToken' => self::get_request_visitor_token(),
                'postId'     => (int) $post_id,
                'hasPodcast' => ! empty( get_post_meta( $post_id, 'audio_url', true ) ),
            ]
        );
    }

    private static function get_request_visitor_token(): string {
        $ip = isset( $_SERVER['REMOTE_ADDR'] )
            ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) )
            : '';
        $ua = isset( $_SERVER['HTTP_USER_AGENT'] )
            ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) )
            : '';
        if ( '' === $ip || '' === $ua ) {
            return '';
        }
        return hash_hmac( 'sha256', substr( $ip . '|' . $ua, 0, 255 ), wp_salt( 'nonce' ) );
    }
}
