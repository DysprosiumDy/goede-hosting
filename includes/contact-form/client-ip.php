<?php
/**
 * The visitor's real IP address, also behind Cloudflare or another proxy.
 *
 * Only used for the rate limits of the forms (hashed, never stored with a
 * submission). A forwarding header is only believed when the request really comes
 * from a proxy we trust, so nobody can pick their own address by sending one:
 *  - Cloudflare, recognised automatically: REMOTE_ADDR is in Cloudflare's ranges
 *    (built in, refreshed weekly from api.cloudflare.com) and CF-Connecting-IP is set.
 *  - Another proxy or load balancer: define( 'GOEDE_HOSTING_PROXY_IP_HEADER', 'HTTP_X_FORWARDED_FOR' );
 *    The header counts when REMOTE_ADDR is a private or loopback address (a proxy
 *    in the same network) or in define( 'GOEDE_HOSTING_TRUSTED_PROXIES', '203.0.113.0/24, …' );
 *    For lists (X-Forwarded-For) the last address that isn't a trusted proxy is the
 *    visitor (the first ones can be typed by anyone).
 * When the web server already restores the real address (nginx real_ip, Apache
 * mod_remoteip), REMOTE_ADDR is the visitor and nothing needs setting.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/** Cloudflare's ranges (www.cloudflare.com/ips), used until the first refresh. */
const GOEDE_HOSTING_CLOUDFLARE_RANGES = array(
	'173.245.48.0/20',
	'103.21.244.0/22',
	'103.22.200.0/22',
	'103.31.4.0/22',
	'141.101.64.0/18',
	'108.162.192.0/18',
	'190.93.240.0/20',
	'188.114.96.0/20',
	'197.234.240.0/22',
	'198.41.128.0/17',
	'162.158.0.0/15',
	'104.16.0.0/13',
	'104.24.0.0/14',
	'172.64.0.0/13',
	'131.0.72.0/22',
	'2400:cb00::/32',
	'2606:4700::/32',
	'2803:f800::/32',
	'2405:b500::/32',
	'2405:8100::/32',
	'2a06:98c0::/29',
	'2c0f:f248::/32',
);

/**
 * Whether an IP address is inside a CIDR range (IPv4 or IPv6).
 *
 * @param string $ip   Address.
 * @param string $cidr Range like 192.0.2.0/24 or 2001:db8::/32 (a bare address = /32 or /128).
 * @return bool
 */
function goede_hosting_ip_in_range( $ip, $cidr ) {
	$parts = explode( '/', trim( (string) $cidr ), 2 );
	$ip    = @inet_pton( (string) $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid input gives false.
	$net   = @inet_pton( $parts[0] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid input gives false.
	if ( false === $ip || false === $net || strlen( $ip ) !== strlen( $net ) ) {
		return false;
	}
	$max  = strlen( $ip ) * 8;
	$bits = isset( $parts[1] ) && ctype_digit( $parts[1] ) ? (int) $parts[1] : $max;
	if ( $bits > $max ) {
		return false;
	}
	$bytes = intdiv( $bits, 8 );
	if ( 0 !== strncmp( $ip, $net, $bytes ) ) {
		return false;
	}
	$rest = $bits % 8;
	if ( 0 === $rest ) {
		return true;
	}
	$mask = 0xFF << ( 8 - $rest ) & 0xFF;
	return ( ord( $ip[ $bytes ] ) & $mask ) === ( ord( $net[ $bytes ] ) & $mask );
}

/**
 * Whether an address is in one of the ranges.
 *
 * @param string   $ip     Address.
 * @param string[] $ranges CIDR ranges.
 * @return bool
 */
function goede_hosting_ip_in_ranges( $ip, $ranges ) {
	foreach ( $ranges as $range ) {
		if ( goede_hosting_ip_in_range( $ip, $range ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Cloudflare's current ranges: the refreshed list, else the built-in one.
 *
 * @return string[]
 */
function goede_hosting_cloudflare_ranges() {
	$stored = get_option( 'goede_hosting_cloudflare_ranges' );
	return is_array( $stored ) && count( $stored ) >= 10 ? $stored : GOEDE_HOSTING_CLOUDFLARE_RANGES;
}

/**
 * Proxies whose forwarding header (GOEDE_HOSTING_PROXY_IP_HEADER) is believed.
 *
 * @return string[]
 */
function goede_hosting_trusted_proxies() {
	$own = defined( 'GOEDE_HOSTING_TRUSTED_PROXIES' ) ? (string) GOEDE_HOSTING_TRUSTED_PROXIES : '';
	$own = array_filter( array_map( 'trim', explode( ',', $own ) ) );
	return (array) apply_filters( 'goede_hosting_trusted_proxies', array_merge( $own, goede_hosting_cloudflare_ranges() ) );
}

/**
 * Whether an address is private or loopback (a proxy in the same network).
 *
 * @param string $ip Address.
 * @return bool
 */
function goede_hosting_ip_is_internal( $ip ) {
	return false !== filter_var( $ip, FILTER_VALIDATE_IP ) && false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
}

/**
 * Picks the visitor from a request's addresses (pure, for the tests).
 *
 * @param string   $remote    REMOTE_ADDR.
 * @param string   $cf        CF-Connecting-IP ('' when absent).
 * @param string   $forwarded Value of the configured proxy header ('' when none).
 * @param string[] $cf_ranges Cloudflare ranges.
 * @param string[] $trusted   Trusted proxies (own + Cloudflare).
 * @return string
 */
function goede_hosting_pick_client_ip( $remote, $cf, $forwarded, $cf_ranges, $trusted ) {
	$is_proxy = function ( $ip ) use ( $trusted ) {
		return goede_hosting_ip_is_internal( $ip ) || goede_hosting_ip_in_ranges( $ip, $trusted );
	};
	if ( '' !== $cf && false !== filter_var( $cf, FILTER_VALIDATE_IP ) && goede_hosting_ip_in_ranges( $remote, $cf_ranges ) ) {
		return $cf;
	}
	if ( '' !== $forwarded && $is_proxy( $remote ) ) {
		// From the right: the first address that isn't one of our proxies.
		foreach ( array_reverse( array_map( 'trim', explode( ',', $forwarded ) ) ) as $candidate ) {
			if ( false === filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
				break;
			}
			if ( ! $is_proxy( $candidate ) ) {
				return $candidate;
			}
		}
	}
	return $remote;
}

/**
 * The visitor's IP address (see the top of this file).
 *
 * @return string
 */
function goede_hosting_contact_client_ip() {
	$server = function ( $key ) {
		return isset( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) : '';
	};
	$header = (string) apply_filters( 'goede_hosting_contact_proxy_ip_header', defined( 'GOEDE_HOSTING_PROXY_IP_HEADER' ) ? (string) GOEDE_HOSTING_PROXY_IP_HEADER : '' );
	$header = strtoupper( (string) preg_replace( '/[^A-Za-z0-9_]/', '', $header ) );
	return goede_hosting_pick_client_ip(
		$server( 'REMOTE_ADDR' ),
		$server( 'HTTP_CF_CONNECTING_IP' ),
		'' !== $header && 'REMOTE_ADDR' !== $header ? $server( $header ) : '',
		goede_hosting_cloudflare_ranges(),
		goede_hosting_trusted_proxies()
	);
}

/**
 * Refreshes Cloudflare's ranges (weekly). Keeps the old list when the answer looks wrong.
 */
function goede_hosting_refresh_cloudflare_ranges() {
	$response = wp_safe_remote_get( 'https://api.cloudflare.com/client/v4/ips', array( 'timeout' => 10 ) );
	if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
		return;
	}
	$data   = json_decode( wp_remote_retrieve_body( $response ), true );
	$ranges = array();
	foreach ( array( 'ipv4_cidrs', 'ipv6_cidrs' ) as $key ) {
		foreach ( (array) ( $data['result'][ $key ] ?? array() ) as $cidr ) {
			$parts = explode( '/', (string) $cidr );
			// A broad range would make anyone a "proxy": nothing wider than /12 (IPv4) or /28 (IPv6).
			$min = str_contains( $parts[0], ':' ) ? 28 : 12;
			if ( 2 === count( $parts ) && false !== filter_var( $parts[0], FILTER_VALIDATE_IP ) && ctype_digit( $parts[1] ) && (int) $parts[1] >= $min && (int) $parts[1] <= ( $min > 12 ? 128 : 32 ) ) {
				$ranges[] = $parts[0] . '/' . (int) $parts[1];
			}
		}
	}
	if ( ! empty( $data['success'] ) && count( $ranges ) >= 10 && count( $ranges ) <= 100 ) {
		update_option( 'goede_hosting_cloudflare_ranges', array_values( array_unique( $ranges ) ), false );
	}
}
add_action( 'goede_hosting_cloudflare_ranges', 'goede_hosting_refresh_cloudflare_ranges' );

/**
 * Schedules the weekly refresh.
 */
function goede_hosting_schedule_cloudflare_ranges() {
	if ( ! wp_next_scheduled( 'goede_hosting_cloudflare_ranges' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'weekly', 'goede_hosting_cloudflare_ranges' );
	}
}
add_action( 'admin_init', 'goede_hosting_schedule_cloudflare_ranges' );
