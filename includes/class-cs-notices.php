<?php

defined( 'ABSPATH' ) || exit;

/** Carry a one-time message across a safe redirect. */
final class CS_Notices {
	private static $notice_key;

	/** Read a single unslashed form value for subsequent validation. */
	public static function post_field( string $name ): string {
		$value = $_POST[ $name ] ?? '';

		return is_string( $value ) ? wp_unslash( $value ) : '';
	}

	/** Check login, request method, and the action-specific nonce. */
	public static function verify_post( string $action ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'cs_login_required', __( 'Please log in to continue.', 'credit-shop' ) );
		}

		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! wp_verify_nonce( self::post_field( 'cs_nonce' ), $action ) ) {
			return new WP_Error( 'cs_invalid_nonce', __( 'The form security check failed. Reload the page and try again.', 'credit-shop' ) );
		}

		return true;
	}

	/** Store the notice for the current user and login session. */
	public static function add( string $message, string $type ): void {
		self::$notice_key = wp_generate_uuid4();

		set_transient(
			self::transient_key( self::$notice_key ),
			array( 'message' => $message, 'type' => 'success' === $type ? 'success' : 'error' ),
			5 * MINUTE_IN_SECONDS
		);
	}

	public static function redirect( $result, string $fallback = '' ): void {
		$error = is_wp_error( $result );
		self::add( $error ? $result->get_error_message() : $result, $error ? 'error' : 'success' );

		$url = wp_get_referer() ?: ( $fallback ?: home_url( '/' ) );
		wp_safe_redirect( add_query_arg( 'cs_notice', self::$notice_key, remove_query_arg( 'cs_notice', $url ) ), 303 );
		exit;
	}

	/** Render and consume the notice for this page. */
	public static function render(): string {
		$id = isset( $_GET['cs_notice'] ) && is_string( $_GET['cs_notice'] ) ? wp_unslash( $_GET['cs_notice'] ) : '';

		if ( 36 !== strlen( $id ) || ! wp_is_uuid( $id, 4 ) ) {
			return '';
		}

		$key    = self::transient_key( $id );
		$notice = get_transient( $key );

		if ( ! is_array( $notice ) ) {
			return '';
		}

		delete_transient( $key );

		return sprintf(
			'<div class="cs-notice notice notice-%s" role="status"><p>%s</p></div>',
			esc_attr( $notice['type'] ),
			esc_html( $notice['message'] )
		);
	}

	private static function transient_key( string $token ): string {
		return 'cs_notice_' . hash( 'sha256', $token . ':' . get_current_user_id() . ':' . wp_get_session_token() );
	}
}
