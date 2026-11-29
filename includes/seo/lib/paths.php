<?php
/**
 * SEO module: addresses and paths. One way to turn a URL into the stored path form ("/page?x=1"), used by redirects, the 404 list, link counting and the analysis. Pure: no hooks.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Normalises an address to the stored form: a path from the site root with a
 * leading slash, without the trailing slash, decoded ("/oude-pagina?x=1").
 * A full URL of this site becomes its path; another site's URL stays as it is.
 *
 * @param string $url Address or path.
 * @return string
 */
function goede_hosting_redirect_normalize( $url ) {
	$url = trim( (string) $url );
	if ( '' === $url ) {
		return '';
	}
	if ( goede_hosting_seo_is_external( $url ) ) {
		$parts = wp_parse_url( $url );
		$home  = wp_parse_url( home_url() );
		if ( empty( $parts['host'] ) || strtolower( $parts['host'] ) !== strtolower( (string) ( $home['host'] ?? '' ) ) ) {
			return $url;
		}
		$path = (string) ( $parts['path'] ?? '/' );
		$base = untrailingslashit( (string) ( $home['path'] ?? '' ) );
		// A site in a subfolder: addresses are stored relative to the site.
		if ( '' !== $base && ( $path === $base || 0 === strpos( $path, $base . '/' ) ) ) {
			$path = substr( $path, strlen( $base ) );
		}
		$url = ( '' !== $path ? $path : '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
	}
	$url   = rawurldecode( $url );
	$query = '';
	if ( false !== strpos( $url, '?' ) ) {
		list( $url, $query ) = explode( '?', $url, 2 );
	}
	$url = '/' . ltrim( (string) preg_replace( '#/+#', '/', $url ), '/' );
	$url = '/' === $url ? '/' : untrailingslashit( $url );
	$url = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $url );
	return mb_substr( $url . ( '' !== $query ? '?' . $query : '' ), 0, 1000 );
}

/**
 * Target path for an address of this site: normalised, but with the trailing
 * slash of the real address (so the visitor isn't redirected a second time).
 *
 * @param string $url Full URL.
 * @return string
 */
function goede_hosting_redirect_target_path( $url ) {
	$path = goede_hosting_redirect_normalize( $url );
	$real = (string) wp_parse_url( $url, PHP_URL_PATH );
	return $path . ( '/' !== $path && false === strpos( $path, '?' ) && '/' === substr( $real, -1 ) ? '/' : '' );
}

/**
 * Encodes a captured path part, keeping its slashes.
 *
 * @param string $part Part.
 * @return string
 */
function goede_hosting_redirect_encode_path( $part ) {
	return implode( '/', array_map( 'rawurlencode', explode( '/', (string) $part ) ) );
}

/**
 * URL of the current request: scheme and host of the site (never the Host header),
 * path and query as requested (works in a subfolder install too).
 *
 * @return string
 */
function goede_hosting_seo_current_url() {
	$home = wp_parse_url( home_url( '/' ) );
	$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- escaped with esc_url / esc_url_raw.
	$base = ( $home['scheme'] ?? 'https' ) . '://' . ( $home['host'] ?? '' ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
	return esc_url_raw( $base . '/' . ltrim( (string) $uri, '/' ) );
}

/**
 * Whether an address points to another site (http://, https:// or //).
 *
 * @param string $url Address.
 * @return bool
 */
function goede_hosting_seo_is_external( $url ) {
	return (bool) preg_match( '#^(https?:)?//#i', (string) $url );
}

/**
 * Path and query of the current request, relative to the site (a site in a
 * subfolder gets "/page", not "/subfolder/page"), normalised.
 *
 * @return array{path: string, query: string}
 */
function goede_hosting_seo_request_path() {
	$parts = wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only parsed and normalised; escaped on output.
	$home  = untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
	$path  = (string) ( $parts['path'] ?? '/' );
	if ( '' !== $home && ( $path === $home || 0 === strpos( $path, $home . '/' ) ) ) {
		$path = substr( $path, strlen( $home ) );
	}
	return array(
		'path'  => goede_hosting_redirect_normalize( '' !== $path ? $path : '/' ),
		'query' => (string) ( $parts['query'] ?? '' ),
	);
}

/**
 * Whether this looks like a test or local site (where blocking search engines is normal).
 *
 * @return bool
 */
function goede_hosting_seo_is_test_site() {
	$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	return '' === $host || 'localhost' === $host || filter_var( $host, FILTER_VALIDATE_IP ) || preg_match( '/\.(test|local|localhost|example|invalid)$/', $host )
		|| preg_match( '/^(staging|stage|test|dev|acc|acceptatie|demo)[.-]/', $host ) || in_array( wp_get_environment_type(), array( 'local', 'development', 'staging' ), true );
}
