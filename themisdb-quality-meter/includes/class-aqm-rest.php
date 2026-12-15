<?php
/**
 * AQM_Rest – REST-Endpunkte für:
 *   GET  /aqm/v1/feedback?post_id=N   → Session-Feedback lesen
 *   POST /aqm/v1/feedback             → User-Feedback speichern (anonym, session-basiert)
 *   POST /aqm/v1/scores               → KI-Scores schreiben (edit_posts erforderlich)
 *
 * Rückwärtskompatibilität: themisdb/v1/quality-feedback wird als Alias mitregistriert.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AQM_Rest {
    private static $request_visitor_token = '';

    public static function register_routes(): void {
        $ns = AQM_Config::rest_namespace();

        // ── User-Feedback ────────────────────────────────────────────────────
        register_rest_route( $ns, '/feedback', array(
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array( __CLASS__, 'get_feedback' ),
                'permission_callback' => array( __CLASS__, 'feedback_permission' ),
                'args'                => array(
                    'post_id' => array( 'required' => true, 'type' => 'integer', 'minimum' => 1 ),
                ),
            ),
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array( __CLASS__, 'save_feedback' ),
                'permission_callback' => array( __CLASS__, 'feedback_permission' ),
                'args'                => self::feedback_args(),
            ),
        ) );

        // ── KI-Scores schreiben (Import-Pipeline / externe KI-Tools) ─────────
        register_rest_route( $ns, '/scores', array(
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => array( __CLASS__, 'save_scores' ),
            'permission_callback' => static function () {
                return current_user_can( 'edit_posts' );
            },
            'args'                => self::score_args(),
        ) );

        // ── Rückwärtskompatibilität: themisdb/v1/quality-feedback ─────────────
        if ( $ns !== 'themisdb/v1' ) {
            register_rest_route( 'themisdb/v1', '/quality-feedback', array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array( __CLASS__, 'get_feedback' ),
                    'permission_callback' => array( __CLASS__, 'feedback_permission' ),
                    'args'                => array(
                        'post_id' => array( 'required' => true, 'type' => 'integer', 'minimum' => 1 ),
                    ),
                ),
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array( __CLASS__, 'save_feedback' ),
                    'permission_callback' => array( __CLASS__, 'feedback_permission' ),
                    'args'                => self::feedback_args(),
                ),
            ) );
        }
    }

    // -------------------------------------------------------------------------
    // GET /feedback
    // -------------------------------------------------------------------------

    public static function get_feedback( WP_REST_Request $req ): WP_REST_Response {
        $post_id = (int) $req->get_param( 'post_id' );
        $record  = self::get_voter_record( $post_id );
        return new WP_REST_Response( array( 'feedback' => $record ?: null ), 200 );
    }

    // -------------------------------------------------------------------------
    // POST /feedback
    // -------------------------------------------------------------------------

    public static function save_feedback( WP_REST_Request $req ): WP_REST_Response {
        $post_id = (int) $req->get_param( 'post_id' );
        $previous = self::get_voter_record( $post_id );
        $already_counted = is_array( $previous );
        $stored = $previous ?: array();
        $new_values      = array();
        $before_scores   = AQM_Meta::get_combined_scores( $post_id );

        foreach ( array_keys( AQM_Config::criteria() ) as $criterion ) {
            $val = $req->get_param( $criterion );
            if ( null !== $val ) {
                $safe                   = max( 0, min( 100, (int) $val ) );
                $new_values[ $criterion ] = $safe;
                $stored[ $criterion ]     = $safe;
            }
        }
        if ( empty( $new_values ) || ! get_post_status( $post_id ) || 'publish' !== get_post_status( $post_id ) ) {
            return new WP_REST_Response( array( 'error' => 'invalid_feedback' ), 400 );
        }

        // Gleitenden Durchschnitt in Post-Meta persistieren.
        if ( ! self::store_voter_record( $post_id, $stored ) ) {
            return new WP_REST_Response( array( 'error' => 'feedback_storage_unavailable' ), 503 );
        }
        $old_count = (int) get_post_meta( $post_id, AQM_Config::uf_count_meta(), true );
        $new_count = $already_counted ? max( 1, $old_count ) : $old_count + 1;

        foreach ( $new_values as $criterion => $val ) {
                $meta_key = AQM_Config::uf_meta( $criterion );
                $old_avg  = (int) get_post_meta( $post_id, $meta_key, true );

                if ( $already_counted && $old_count >= 1 ) {
                    $old_session = isset( $previous[ $criterion ] ) ? (int) $previous[ $criterion ] : $val;
                    $new_avg = (int) round( ( $old_avg * $old_count - $old_session + $val ) / $old_count );
                } else {
                    $new_avg = $new_count > 1
                        ? (int) round( ( $old_avg * $old_count + $val ) / $new_count )
                        : $val;
                }
                update_post_meta( $post_id, $meta_key, max( 0, min( 100, $new_avg ) ) );
        }
        update_post_meta( $post_id, AQM_Config::uf_count_meta(), $new_count );

        $after_scores = AQM_Meta::get_combined_scores( $post_id );
        $deltas = array();
        foreach ( $after_scores as $criterion => $score ) {
            $before = (int) ( $before_scores[ $criterion ]['combined'] ?? $score['combined'] );
            $deltas[ $criterion ] = (int) $score['combined'] - $before;
        }

        return new WP_REST_Response(
            array(
                'saved'    => true,
                'feedback' => $stored,
                'scores'   => $after_scores,
                'deltas'   => $deltas,
            ),
            200
        );
    }

    // -------------------------------------------------------------------------
    // POST /scores  (Import-Pipeline / externe KI)
    // -------------------------------------------------------------------------

    /**
     * Schreibt KI-Scores für einen Post.
     * Payload: { post_id, scores: { quality: 85, impact: 72, … }, summary: "…", ai_model: "gemma4" }
     */
    public static function save_scores( WP_REST_Request $req ): WP_REST_Response {
        $post_id = (int) $req->get_param( 'post_id' );
        if ( ! get_post( $post_id ) ) {
            return new WP_REST_Response( array( 'error' => 'post_not_found' ), 404 );
        }

        $scores = $req->get_param( 'scores' );
        if ( is_array( $scores ) ) {
            foreach ( array_keys( AQM_Config::criteria() ) as $key ) {
                if ( isset( $scores[ $key ] ) && is_numeric( $scores[ $key ] ) ) {
                    $val = max( 0, min( 100, (int) $scores[ $key ] ) );
                    update_post_meta( $post_id, AQM_Config::ai_meta( $key ), (string) $val );
                }
            }
        }

        $summary = $req->get_param( 'summary' );
        if ( is_string( $summary ) ) {
            update_post_meta( $post_id, AQM_Config::summary_meta(), sanitize_text_field( $summary ) );
        }

        $model = $req->get_param( 'ai_model' );
        if ( is_string( $model ) ) {
            $model = trim( $model );
            update_post_meta( $post_id, AQM_Config::ai_coauthors_meta(), sanitize_text_field( $model ) );
            if ( function_exists( 'aqm_assign_ai_coauthors_to_post' ) ) {
                aqm_assign_ai_coauthors_to_post( $post_id, $model );
            }
        }

        return new WP_REST_Response( array( 'saved' => true, 'post_id' => $post_id ), 200 );
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    public static function feedback_permission( WP_REST_Request $req ): bool {
        $post_id = (int) $req->get_param( 'post_id' );
        $nonce = (string) ( $req->get_header( 'X-AQM-Nonce' ) ?: $req->get_param( 'aqm_nonce' ) );
        $candidate = (string) ( $req->get_header( 'X-AQM-Visitor' ) ?: $req->get_param( 'visitor_token' ) );
        $has_explicit_visitor = (bool) preg_match( '/^[A-Za-z0-9]{32,64}$/D', $candidate );
        if ( $has_explicit_visitor ) {
            self::$request_visitor_token = $candidate;
        }
        $visitor = $has_explicit_visitor ? $candidate : self::visitor_token();
        return $post_id > 0 &&
            '' !== $visitor &&
            ( $has_explicit_visitor || 1 === wp_verify_nonce( $nonce, 'aqm_feedback_' . $post_id ) );
    }

    public static function ensure_visitor_cookie(): void {
        if ( '' !== self::visitor_token() || headers_sent() ) {
            return;
        }
        $token = wp_generate_password( 48, false, false );
        setcookie(
            'aqm_feedback_visitor',
            $token,
            array(
                'expires'  => time() + YEAR_IN_SECONDS,
                'path'     => COOKIEPATH,
                'domain'   => COOKIE_DOMAIN,
                'secure'   => is_ssl(),
                'httponly' => true,
                'samesite' => 'Lax',
            )
        );
        $_COOKIE['aqm_feedback_visitor'] = $token;
    }

    private static function visitor_token(): string {
        if ( '' !== self::$request_visitor_token ) {
            return self::$request_visitor_token;
        }
        $token = isset( $_COOKIE['aqm_feedback_visitor'] ) && is_string( $_COOKIE['aqm_feedback_visitor'] )
            ? sanitize_text_field( wp_unslash( $_COOKIE['aqm_feedback_visitor'] ) )
            : '';
        return preg_match( '/^[A-Za-z0-9]{32,64}$/D', $token ) ? $token : '';
    }

    private static function voter_key( int $post_id ): string {
        return 'aqm_vote_' . hash( 'sha256', self::visitor_token() . '|' . $post_id );
    }

    private static function get_voter_record( int $post_id ) {
        $record = get_transient( self::voter_key( $post_id ) );
        return is_array( $record ) ? $record : false;
    }

    private static function store_voter_record( int $post_id, array $record ): bool {
        $current = self::get_voter_record( $post_id );
        if ( is_array( $current ) && $current === $record ) {
            return true;
        }
        return set_transient( self::voter_key( $post_id ), $record, YEAR_IN_SECONDS );
    }

    private static function feedback_args(): array {
        $args = array(
            'post_id' => array( 'required' => true, 'type' => 'integer', 'minimum' => 1 ),
            'aqm_nonce' => array(
                'required'          => false,
                'type'              => 'string',
                'sanitize_callback' => 'sanitize_text_field',
            ),
            'visitor_token' => array(
                'required'          => false,
                'type'              => 'string',
                'sanitize_callback' => 'sanitize_text_field',
            ),
        );
        foreach ( array_keys( AQM_Config::criteria() ) as $key ) {
            $args[ $key ] = array(
                'required' => false,
                'type'     => 'integer',
                'minimum'  => 0,
                'maximum'  => 100,
            );
        }
        return $args;
    }

    private static function score_args(): array {
        return array(
            'post_id'  => array( 'required' => true, 'type' => 'integer', 'minimum' => 1 ),
            'scores'   => array( 'required' => false, 'type' => 'object' ),
            'summary'  => array( 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ),
            'ai_model' => array( 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ),
        );
    }
}
