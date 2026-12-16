<?php
/**
 * Minimal WordPress stand-ins for testing the pure SEO functions without
 * WordPress (no database, no hooks). Only what those functions call.
 *
 * @package GoedeHosting
 */

// phpcs:disable -- test scaffolding, not plugin code.

define( 'ABSPATH', __DIR__ . '/' );
define( 'GOEDE_HOSTING_DIR', dirname( __DIR__, 2 ) . '/' );
define( 'GOEDE_HOSTING_URL', 'https://example.org/wp-content/plugins/goede-hosting/' );
define( 'GOEDE_HOSTING_VERSION', 'test' );
define( 'GOEDE_HOSTING_SEO_OPTION', 'goede_hosting_seo' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'WEEK_IN_SECONDS', 604800 );
define( 'MB_IN_BYTES', 1048576 );

$GLOBALS['gh_test_options'] = array(
	'home'     => 'https://example.org',
	'blogname' => 'Goede Hosting',
	'tagline'  => '',
);

function add_action() {}
function add_filter() {}
function add_shortcode() {}
function register_activation_hook() {}
// Filters: tests put a callback in $GLOBALS['gh_test_filters'][ hook ] (add_filter stays a no-op,
// so the plugin's own hooks never run here).
$GLOBALS['gh_test_filters'] = array();
function apply_filters( $hook, $value ) {
	return isset( $GLOBALS['gh_test_filters'][ $hook ] ) ? call_user_func( $GLOBALS['gh_test_filters'][ $hook ], $value ) : $value;
}
// Capabilities of the current test user.
$GLOBALS['gh_test_caps'] = array();
function current_user_can( $capability ) {
	return in_array( $capability, $GLOBALS['gh_test_caps'], true );
}
function do_action() {}
function __( $text ) {
	return $text;
}
function _n( $single, $plural, $number ) {
	return 1 === (int) $number ? $single : $plural;
}
function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function esc_attr( $text ) {
	return esc_html( $text );
}
function esc_html__( $text ) {
	return esc_html( $text );
}
function esc_url_raw( $url ) {
	return filter_var( (string) $url, FILTER_SANITIZE_URL );
}
function wp_http_validate_url( $url ) {
	return filter_var( $url, FILTER_VALIDATE_URL ) ? $url : false;
}
function wp_strip_all_tags( $text ) {
	return trim( strip_tags( preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text ) ) );
}
function strip_shortcodes( $text ) {
	return $text;
}
function sanitize_text_field( $text ) {
	return trim( preg_replace( '/[\r\n\t ]+/', ' ', wp_strip_all_tags( (string) $text ) ) );
}
function sanitize_textarea_field( $text ) {
	return trim( wp_strip_all_tags( (string) $text ) );
}
// Options in memory (no hooks), in the same array as the other test values.
function get_option( $name, $fallback = false ) {
	return array_key_exists( $name, $GLOBALS['gh_test_options'] ) ? $GLOBALS['gh_test_options'][ $name ] : $fallback;
}
function update_option( $name, $value ) {
	$GLOBALS['gh_test_options'][ $name ] = $value;
	return true;
}
function sanitize_email( $email ) {
	return filter_var( trim( (string) $email ), FILTER_VALIDATE_EMAIL ) ? trim( (string) $email ) : '';
}
function add_options_page() {}
function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( (string) $url, $component );
}
function home_url( $path = '' ) {
	return $GLOBALS['gh_test_options']['home'] . '/' . ltrim( (string) $path, '/' );
}
function wp_unslash( $value ) {
	return is_string( $value ) ? stripslashes( $value ) : $value;
}
function untrailingslashit( $text ) {
	return rtrim( (string) $text, '/\\' );
}
function trailingslashit( $text ) {
	return untrailingslashit( $text ) . '/';
}
function wp_specialchars_decode( $text ) {
	return htmlspecialchars_decode( (string) $text, ENT_QUOTES );
}
function get_query_var() {
	return 0;
}
function get_bloginfo( $what ) {
	return 'name' === $what ? $GLOBALS['gh_test_options']['blogname'] : $GLOBALS['gh_test_options']['tagline'];
}
function wp_date( $format ) {
	return gmdate( $format );
}
function wp_is_numeric_array( $data ) {
	return is_array( $data ) && array_keys( $data ) === range( 0, count( $data ) - 1 );
}
function is_serialized( $data ) {
	$data = trim( (string) $data );
	return (bool) preg_match( '/^([adObis]):/', $data ) || 'N;' === $data;
}
function wp_json_encode( $data ) {
	return json_encode( $data );
}

// The settings, as the module would have them without anything saved.
function goede_hosting_seo_settings() {
	return array(
		'sep'    => '·',
		'titles' => array(
			'single' => '{titel} {scheiding} {sitenaam}',
			'term'   => '{titel} {scheiding} {sitenaam}',
		),
	);
}

// Errors as WordPress returns them.
class WP_Error {
	private $code;
	private $message;
	public function __construct( $code = '', $message = '' ) {
		$this->code    = $code;
		$this->message = $message;
	}
	public function get_error_code() {
		return $this->code;
	}
	public function get_error_message() {
		return $this->message;
	}
}
function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}
