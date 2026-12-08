<?php
/**
 * SEO module: small admin helpers shared by the SEO screens (admin only).
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Remembers a message for the next page view of this user (after a redirect).
 *
 * @param string $screen  Screen key (seo, overview, redirects).
 * @param string $message Text.
 * @param string $type    success|error|warning|info.
 */
function goede_hosting_seo_flash( $screen, $message, $type = 'success' ) {
	set_transient(
		'gh_seo_flash_' . sanitize_key( $screen ) . '_' . get_current_user_id(),
		array(
			'message' => (string) $message,
			'type'    => in_array( $type, array( 'success', 'error', 'warning', 'info' ), true ) ? $type : 'success',
		),
		MINUTE_IN_SECONDS
	);
}

/**
 * Shows (once) the message remembered for a screen.
 *
 * @param string $screen Screen key.
 */
function goede_hosting_seo_flash_render( $screen ) {
	$key    = 'gh_seo_flash_' . sanitize_key( $screen ) . '_' . get_current_user_id();
	$notice = get_transient( $key );
	if ( is_array( $notice ) && '' !== (string) ( $notice['message'] ?? '' ) ) {
		delete_transient( $key );
		echo '<div class="notice notice-' . esc_attr( (string) $notice['type'] ) . ' is-dismissible"><p>' . esc_html( (string) $notice['message'] ) . '</p></div>';
	}
}

/**
 * Stops an admin action unless the user has the capability and the nonce is right.
 *
 * @param string $action     Nonce action.
 * @param string $capability Capability needed (default: manage the site).
 */
function goede_hosting_seo_admin_guard( $action, $capability = 'manage_options' ) {
	if ( ! current_user_can( $capability ) ) {
		wp_die( esc_html__( 'Je mag dit niet doen.', 'goede-hosting' ), 403 );
	}
	check_admin_referer( $action );
}
