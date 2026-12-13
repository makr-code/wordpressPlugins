<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TDSS_Admin {
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_post_tdss_save_settings', array( $this, 'save_settings' ) );
		add_action( 'admin_post_tdss_test_github', array( $this, 'test_github' ) );
		add_action( 'admin_post_tdss_publish_delta', array( $this, 'publish_delta' ) );
		add_action( 'admin_post_tdss_sync_releases', array( $this, 'sync_releases' ) );
		add_action( 'admin_post_tdss_apply_release', array( $this, 'apply_release' ) );
		add_action( 'admin_post_tdss_publish_post', array( $this, 'publish_post' ) );
		add_action( 'add_meta_boxes', array( $this, 'post_metaboxes' ) );
		add_filter( 'post_row_actions', array( $this, 'post_row_actions' ), 20, 2 );
		add_action( 'admin_notices', array( $this, 'post_notice' ) );
	}

	public function menu() {
		add_menu_page(
			__( 'ThemisDB Site Sync', 'themisdb-site-sync' ),
			__( 'ThemisDB Site Sync', 'themisdb-site-sync' ),
			'manage_options',
			'themisdb-site-sync',
			array( $this, 'render' ),
			'dashicons-update',
			58
		);
	}

	public function save_settings() {
		$this->guard( 'tdss_save_settings' );
		$mode = sanitize_key( (string) wp_unslash( $_POST['mode'] ?? 'disabled' ) );
		if ( ! in_array( $mode, array( 'disabled', 'source', 'receiver' ), true ) ) {
			$mode = 'disabled';
		}
		update_option( 'tdss_mode', $mode, false );
		update_option( 'tdss_repository', sanitize_text_field( wp_unslash( $_POST['repository'] ?? '' ) ), false );
		update_option( 'tdss_auto_sync', ! empty( $_POST['auto_sync'] ) ? '1' : '0', false );
		$this->parse_list_option( 'tdss_allowed_post_types', 'allowed_post_types' );
		$this->parse_list_option( 'tdss_allowed_taxonomies', 'allowed_taxonomies' );
		$this->parse_list_option( 'tdss_allowed_options', 'allowed_options' );
		$this->parse_list_option( 'tdss_allowed_meta_keys', 'allowed_meta_keys' );

		$token = (string) wp_unslash( $_POST['github_token'] ?? '' );
		$secret = trim( (string) wp_unslash( $_POST['signature_secret'] ?? '' ) );
		if ( ! empty( $_POST['clear_github_token'] ) ) {
			delete_option( 'tdss_github_token' );
		} elseif ( '' !== trim( $token ) ) {
			update_option( 'tdss_github_token', trim( $token ), false );
		}
		if ( '' !== trim( $secret ) ) {
			if ( strlen( $secret ) < 32 ) {
				$this->redirect( 'error', 'Signatur-Secret muss mindestens 32 Zeichen lang sein.' );
			}
			update_option( 'tdss_signature_secret', $secret, false );
		}
		TDSS_State::init();
		$this->redirect( 'success', 'Site-Sync-Einstellungen gespeichert.' );
	}

	public function test_github() {
		$this->guard( 'tdss_test_github' );
		$result = 'source' === TDSS_State::mode() ? TDSS_Exporter::test_github() : ( new TDSS_GitHub(
			(string) get_option( 'tdss_repository', '' ),
			(string) get_option( 'tdss_github_token', '' )
		) )->test_connection();
		$this->redirect_result(
			$result,
			is_wp_error( $result )
				? 'GitHub-Verbindung fehlgeschlagen.'
				: 'GitHub-Verbindung OK: ' . (string) ( $result['full_name'] ?? '' )
		);
	}

	public function publish_delta() {
		$this->guard( 'tdss_publish_delta' );
		$result = TDSS_Exporter::publish_delta();
		$this->redirect_result(
			$result,
			is_wp_error( $result )
				? 'Delta-Release fehlgeschlagen.'
				: sprintf( 'Delta-Release v%d veroeffentlicht: %s', (int) $result['revision'], (string) $result['tag'] )
		);
	}

	public function sync_releases() {
		$this->guard( 'tdss_sync_releases' );
		$result = TDSS_Receiver::sync_releases();
		$this->redirect_result(
			$result,
			is_wp_error( $result )
				? 'GitHub-Releases konnten nicht synchronisiert werden.'
				: sprintf( '%d Release verifiziert.', (int) ( $result['verified'] ?? 0 ) )
		);
	}

	public function apply_release() {
		$this->guard( 'tdss_apply_release' );
		$revision = absint( wp_unslash( $_POST['revision'] ?? 0 ) );
		$result = TDSS_Receiver::approve_and_apply( $revision );
		$this->redirect_result(
			$result,
			is_wp_error( $result )
				? 'Delta-Apply fehlgeschlagen.'
				: sprintf( 'Delta-Release v%d wurde angewendet.', $revision )
		);
	}

	public function publish_post() {
		$post_id = absint( $_REQUEST['post_id'] ?? 0 );
		$action = 'tdss_publish_post_' . $post_id;
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'Nicht berechtigt.', 'themisdb-site-sync' ) );
		}
		check_admin_referer( $action );
		$result = TDSS_Exporter::publish_post_delta( $post_id );
		$message = is_wp_error( $result )
			? $result->get_error_message()
			: sprintf( 'Artikel-Release v%d veroeffentlicht: %s', (int) $result['revision'], (string) $result['tag'] );
		$type = is_wp_error( $result ) ? 'error' : 'success';
		$redirect = isset( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : get_edit_post_link( $post_id, 'raw' );
		wp_safe_redirect(
			add_query_arg(
				array(
					'tdss_notice_type' => $type,
					'tdss_notice_msg'  => rawurlencode( $message ),
				),
				$redirect
			)
		);
		exit;
	}

	public function post_metaboxes() {
		if ( 'source' !== TDSS_State::mode() ) {
			return;
		}
		foreach ( TDSS_State::allowed_post_types() as $post_type ) {
			add_meta_box(
				'themisdb-site-sync-release',
				__( 'ThemisDB GitHub-Release', 'themisdb-site-sync' ),
				array( $this, 'render_post_metabox' ),
				$post_type,
				'side',
				'high'
			);
		}
	}

	public function render_post_metabox( $post ) {
		$uuid = TDSS_State::post_uuid( $post->ID );
		echo '<p><strong>UUID</strong><br><code>' . esc_html( $uuid ) . '</code></p>';
		echo '<p>Erstellt einen eigenen Delta-Release fuer diesen Eintrag und seine referenzierten Medien. Andere offene Aenderungen bleiben fuer den naechsten Release erhalten.</p>';
		echo '<p><a class="button button-primary" href="' . esc_url(
			self::publish_post_url( $post->ID, get_edit_post_link( $post->ID, 'raw' ) )
		) . '">GitHub Delta-Release erstellen</a></p>';
		$base_revision = (int) get_option( 'tdss_source_revision', 0 );
		echo '<p class="description">Naechste Site-Revision: ' . (int) ( $base_revision + 1 ) . '</p>';
	}

	public function post_row_actions( $actions, $post ) {
		if (
			'source' !== TDSS_State::mode()
			|| ! current_user_can( 'edit_post', $post->ID )
			|| ! in_array( $post->post_type, TDSS_State::allowed_post_types(), true )
		) {
			return $actions;
		}
		$actions['tdss_release'] = '<a href="' . esc_url(
			self::publish_post_url(
				$post->ID,
				wp_get_referer() ?: admin_url( 'edit.php?post_type=' . $post->post_type )
			)
		) . '">GitHub Delta-Release</a>';
		return $actions;
	}

	private static function publish_post_url( $post_id, $redirect ) {
		return admin_url( 'admin-post.php' ) . '?' . http_build_query(
			array(
				'action'      => 'tdss_publish_post',
				'post_id'     => (int) $post_id,
				'redirect_to' => $redirect,
				'_wpnonce'    => wp_create_nonce( 'tdss_publish_post_' . (int) $post_id ),
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
	}

	public function render() {
		$mode = TDSS_State::mode();
		$source_revision = (int) get_option( 'tdss_source_revision', 0 );
		$receiver_revision = (int) get_option( 'tdss_receiver_revision', 0 );
		$rows = TDSS_State::release_rows();
		echo '<div class="wrap">';
		echo '<h1>ThemisDB Site Sync</h1>';
		echo '<p>Delta-first-Distribution fuer WordPress-Inhalte, Metadaten, Menues und Uploads. Vollpakete bleiben Bootstrap-/Recovery-Fallback; Plugin- und Theme-Code wird ueber deren eigene Releases verteilt.</p>';
		$this->notice();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tdss_save_settings' );
		echo '<input type="hidden" name="action" value="tdss_save_settings">';
		echo '<h2>Einstellungen</h2><table class="form-table" role="presentation">';
		echo '<tr><th>Modus</th><td><select name="mode">';
		foreach ( array( 'disabled' => 'Deaktiviert', 'source' => 'Source', 'receiver' => 'Receiver' ) as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( $mode, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></td></tr>';
		$this->text_row( 'GitHub-Repository', 'repository', (string) get_option( 'tdss_repository', '' ), 'owner/repository' );
		$this->password_row( 'GitHub-Token', 'github_token', 'Leer laesst den gespeicherten Wert unveraendert.' );
		echo '<tr><th>GitHub-Token loeschen</th><td><label><input type="checkbox" name="clear_github_token" value="1"> Gespeicherten Token jetzt entfernen</label><p class="description">Der Receiver kann danach weiterhin oeffentliche Releases nutzen; private Repositories benoetigen einen neuen, minimal berechtigten Read-Token.</p></td></tr>';
		$this->password_row( 'Signatur-Secret', 'signature_secret', 'Auf Source und Receiver identisch, mindestens 32 Zeichen.' );
		$this->text_row( 'Freigegebene Post-Typen', 'allowed_post_types', implode( ',', TDSS_State::allowed_post_types() ), 'Kommagetrennt' );
		$this->text_row( 'Freigegebene Taxonomien', 'allowed_taxonomies', implode( ',', TDSS_State::allowed_taxonomies() ), 'Kommagetrennt; unbekannte Plugin-Taxonomien bleiben lokal' );
		$this->text_row( 'Freigegebene Optionen', 'allowed_options', implode( ',', TDSS_State::allowed_options() ), 'Kommagetrennt, * als Praefix-Suffix erlaubt' );
		$this->text_row( 'Freigegebene Meta-Keys', 'allowed_meta_keys', implode( ',', TDSS_State::allowed_meta_patterns() ), 'Kommagetrennt, * als Praefix-Suffix erlaubt' );
		echo '<tr><th>Receiver-Cron</th><td><label><input type="checkbox" name="auto_sync" value="1" ' . checked( '1', (string) get_option( 'tdss_auto_sync', '0' ), false ) . '> Stuendlich nach neuen Releases pruefen</label></td></tr>';
		echo '</table>';
		submit_button( 'Einstellungen speichern', 'primary' );
		echo '</form>';

		echo '<hr><h2>Status</h2>';
		echo '<p>Source-UUID: <code>' . esc_html( TDSS_State::ensure_site_uuid() ) . '</code><br>';
		echo 'Source-Revision: <strong>' . (int) $source_revision . '</strong><br>';
		echo 'Receiver-Revision: <strong>' . (int) $receiver_revision . '</strong><br>';
		echo 'Storage: <code>' . esc_html( TDSS_State::storage_dir() ) . '</code></p>';

		$this->action_form( 'tdss_test_github', 'GitHub-Verbindung testen', 'secondary' );
		if ( 'source' === $mode ) {
			$this->action_form( 'tdss_publish_delta', 'Delta-Release erstellen und veroeffentlichen', 'primary' );
		} elseif ( 'receiver' === $mode ) {
			$this->action_form( 'tdss_sync_releases', 'GitHub-Releases pruefen', 'primary' );
		}

		echo '<h2>Releases</h2><table class="widefat striped"><thead><tr><th>Revision</th><th>Basis</th><th>Tag</th><th>Status</th><th>SHA-256</th><th>Aktion</th></tr></thead><tbody>';
		if ( empty( $rows ) ) {
			echo '<tr><td colspan="6">Noch keine Releases.</td></tr>';
		}
		foreach ( $rows as $row ) {
			echo '<tr>';
			echo '<td>' . (int) $row['revision'] . '</td>';
			echo '<td>' . (int) $row['base_revision'] . '</td>';
			echo '<td><code>' . esc_html( $row['release_tag'] ) . '</code></td>';
			echo '<td>' . esc_html( $row['status'] );
			if ( ! empty( $row['error'] ) ) {
				echo '<br><small>' . esc_html( $row['error'] ) . '</small>';
			}
			echo '</td><td><code>' . esc_html( substr( (string) $row['asset_sha256'], 0, 16 ) . '...' ) . '</code></td><td>';
			if ( 'receiver' === $mode && 'verified' === $row['status'] ) {
				$this->apply_form( (int) $row['revision'] );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	private function action_form( $action, $label, $class ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:8px">';
		wp_nonce_field( $action );
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		submit_button( $label, $class, 'submit', false );
		echo '</form>';
	}

	private function apply_form( $revision ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tdss_apply_release' );
		echo '<input type="hidden" name="action" value="tdss_apply_release">';
		echo '<input type="hidden" name="revision" value="' . (int) $revision . '">';
		submit_button( 'Freigeben und anwenden', 'primary', 'submit', false, array( 'onclick' => "return confirm('Delta-Release v" . (int) $revision . " jetzt anwenden?');" ) );
		echo '</form>';
	}

	private function text_row( $label, $name, $value, $description ) {
		echo '<tr><th>' . esc_html( $label ) . '</th><td><input class="regular-text" type="text" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"><p class="description">' . esc_html( $description ) . '</p></td></tr>';
	}

	private function password_row( $label, $name, $description ) {
		echo '<tr><th>' . esc_html( $label ) . '</th><td><input class="regular-text" type="password" name="' . esc_attr( $name ) . '" autocomplete="new-password"><p class="description">' . esc_html( $description ) . '</p></td></tr>';
	}

	private function parse_list_option( $option, $field ) {
		$values = array_filter( array_map( 'trim', explode( ',', (string) wp_unslash( $_POST[ $field ] ?? '' ) ) ) );
		update_option( $option, array_values( array_map( 'sanitize_text_field', $values ) ), false );
	}

	private function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Nicht berechtigt.', 'themisdb-site-sync' ) );
		}
		check_admin_referer( $action );
	}

	private function redirect_result( $result, $fallback ) {
		if ( is_wp_error( $result ) ) {
			$this->redirect( 'error', $result->get_error_message() );
		}
		$this->redirect( 'success', $fallback );
	}

	private function redirect( $type, $message ) {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'       => 'themisdb-site-sync',
					'notice_type' => $type,
					'notice_msg'  => rawurlencode( $message ),
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	private function notice() {
		$type = sanitize_key( (string) ( $_GET['notice_type'] ?? '' ) );
		$message = isset( $_GET['notice_msg'] ) ? rawurldecode( (string) wp_unslash( $_GET['notice_msg'] ) ) : '';
		if ( '' === $message ) {
			return;
		}
		$class = 'success' === $type ? 'notice-success' : 'notice-error';
		echo '<div class="notice ' . esc_attr( $class ) . '"><p>' . esc_html( $message ) . '</p></div>';
	}

	public function post_notice() {
		$type = sanitize_key( (string) ( $_GET['tdss_notice_type'] ?? '' ) );
		$message = isset( $_GET['tdss_notice_msg'] ) ? rawurldecode( (string) wp_unslash( $_GET['tdss_notice_msg'] ) ) : '';
		if ( '' === $message ) {
			return;
		}
		$class = 'success' === $type ? 'notice-success' : 'notice-error';
		echo '<div class="notice ' . esc_attr( $class ) . '"><p>' . esc_html( $message ) . '</p></div>';
	}
}
