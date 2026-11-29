<?php
/**
 * Search Console: the connection with Google (service account) and the daily sync.
 *
 * A Google Cloud service account (free) that is added as a user to the site's
 * Search Console property gives read-only access. Its JSON key comes from:
 *  - define( 'GOEDE_HOSTING_GSC_KEY_FILE', '/path/outside/the/web/root/key.json' ); (best), or
 *  - pasting it on Goede Hosting > Search Console (stored in a non-autoloaded option,
 *    never shown again; only the account's e-mail address is shown).
 * Only the scope webmasters.readonly is asked for. Requests only go to fixed Google
 * addresses (the token_uri in the key file is ignored).
 *
 * Once a day (and on "Nu bijwerken") the last 28 days with data are fetched: per
 * page clicks, impressions, CTR and position, the top search queries per page and
 * for the whole site. They are kept in the option goede_hosting_gsc_data.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/** Options: the pasted key, the chosen property, the synced data, the last error. */
const GOEDE_HOSTING_GSC_KEY_OPTION      = 'goede_hosting_gsc_key';
const GOEDE_HOSTING_GSC_PROPERTY_OPTION = 'goede_hosting_gsc_property';
const GOEDE_HOSTING_GSC_DATA_OPTION     = 'goede_hosting_gsc_data';
const GOEDE_HOSTING_GSC_ERROR_OPTION    = 'goede_hosting_gsc_error';

/**
 * Parses and checks a service-account key (JSON).
 *
 * @param string $json Key file contents.
 * @return array{client_email: string, private_key: string}|WP_Error
 */
function goede_hosting_gsc_parse_key( $json ) {
	$key = json_decode( (string) $json, true );
	if ( ! is_array( $key ) || 'service_account' !== ( $key['type'] ?? '' ) || ! is_email( (string) ( $key['client_email'] ?? '' ) ) || ! is_string( $key['private_key'] ?? null ) ) {
		return new WP_Error( 'goede_hosting_gsc_key', __( 'Dit is geen JSON-sleutel van een Google-serviceaccount.', 'goede-hosting' ) );
	}
	if ( ! function_exists( 'openssl_pkey_get_private' ) || false === openssl_pkey_get_private( $key['private_key'] ) ) {
		return new WP_Error( 'goede_hosting_gsc_key', __( 'De privésleutel in het bestand is niet te lezen (of OpenSSL ontbreekt op de server).', 'goede-hosting' ) );
	}
	return array(
		'client_email' => (string) $key['client_email'],
		'private_key'  => (string) $key['private_key'],
	);
}

/**
 * Where the key comes from: 'file' (constant), 'option' (pasted) or ''.
 *
 * @return string
 */
function goede_hosting_gsc_key_source() {
	if ( defined( 'GOEDE_HOSTING_GSC_KEY_FILE' ) && '' !== (string) GOEDE_HOSTING_GSC_KEY_FILE ) {
		return 'file';
	}
	return '' !== (string) get_option( GOEDE_HOSTING_GSC_KEY_OPTION, '' ) ? 'option' : '';
}

/**
 * The service-account key in use.
 *
 * @return array{client_email: string, private_key: string}|WP_Error
 */
function goede_hosting_gsc_key() {
	static $key = null;
	if ( null !== $key ) {
		return $key;
	}
	$source = goede_hosting_gsc_key_source();
	if ( 'file' === $source ) {
		$file = (string) GOEDE_HOSTING_GSC_KEY_FILE;
		$json = is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file named in wp-config.php.
		$key  = '' !== $json ? goede_hosting_gsc_parse_key( $json ) : new WP_Error( 'goede_hosting_gsc_key', __( 'Het sleutelbestand uit GOEDE_HOSTING_GSC_KEY_FILE is niet te lezen.', 'goede-hosting' ) );
	} elseif ( 'option' === $source ) {
		$key = goede_hosting_gsc_parse_key( (string) get_option( GOEDE_HOSTING_GSC_KEY_OPTION, '' ) );
	} else {
		$key = new WP_Error( 'goede_hosting_gsc_key', __( 'Nog niet gekoppeld.', 'goede-hosting' ) );
	}
	return $key;
}

/**
 * Base64url without padding.
 *
 * @param string $data Bytes.
 * @return string
 */
function goede_hosting_gsc_b64url( $data ) {
	return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- JWT encoding.
}

/**
 * An access token for the Search Console API (cached 50 minutes).
 *
 * @return string|WP_Error
 */
function goede_hosting_gsc_token() {
	$cached = get_transient( 'goede_hosting_gsc_token' );
	if ( is_string( $cached ) && '' !== $cached ) {
		return $cached;
	}
	$key = goede_hosting_gsc_key();
	if ( is_wp_error( $key ) ) {
		return $key;
	}
	$now       = time();
	$header    = goede_hosting_gsc_b64url(
		(string) wp_json_encode(
			array(
				'alg' => 'RS256',
				'typ' => 'JWT',
			)
		)
	);
	$claims    = goede_hosting_gsc_b64url(
		(string) wp_json_encode(
			array(
				'iss'   => $key['client_email'],
				'scope' => 'https://www.googleapis.com/auth/webmasters.readonly',
				'aud'   => 'https://oauth2.googleapis.com/token',
				'iat'   => $now,
				'exp'   => $now + HOUR_IN_SECONDS,
			)
		)
	);
	$signature = '';
	if ( ! openssl_sign( $header . '.' . $claims, $signature, $key['private_key'], OPENSSL_ALGO_SHA256 ) ) {
		return new WP_Error( 'goede_hosting_gsc_token', __( 'Ondertekenen met de sleutel lukte niet.', 'goede-hosting' ) );
	}
	$response = wp_remote_post(
		'https://oauth2.googleapis.com/token',
		array(
			'timeout' => 15,
			'body'    => array(
				'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
				'assertion'  => $header . '.' . $claims . '.' . goede_hosting_gsc_b64url( $signature ),
			),
		)
	);
	$data     = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
	if ( ! is_array( $data ) || empty( $data['access_token'] ) || ! is_string( $data['access_token'] ) ) {
		$why = is_wp_error( $response ) ? $response->get_error_message() : (string) ( $data['error_description'] ?? $data['error'] ?? wp_remote_retrieve_response_code( $response ) );
		/* translators: %s: Google's answer. */
		return new WP_Error( 'goede_hosting_gsc_token', sprintf( __( 'Google gaf geen toegang: %s', 'goede-hosting' ), sanitize_text_field( $why ) ) );
	}
	set_transient( 'goede_hosting_gsc_token', $data['access_token'], 50 * MINUTE_IN_SECONDS );
	return $data['access_token'];
}

/**
 * Calls the Search Console API.
 *
 * @param string     $path Path after https://www.googleapis.com/webmasters/v3/.
 * @param array|null $body JSON body (POST), or null (GET).
 * @return array|WP_Error Decoded answer.
 */
function goede_hosting_gsc_request( $path, $body = null ) {
	$token = goede_hosting_gsc_token();
	if ( is_wp_error( $token ) ) {
		return $token;
	}
	$args     = array(
		'timeout' => 30,
		'headers' => array(
			'Authorization' => 'Bearer ' . $token,
			'Content-Type'  => 'application/json',
		),
	);
	$url      = 'https://www.googleapis.com/webmasters/v3/' . $path;
	$response = null === $body ? wp_remote_get( $url, $args ) : wp_remote_post( $url, $args + array( 'body' => (string) wp_json_encode( $body ) ) );
	if ( is_wp_error( $response ) ) {
		return $response;
	}
	$data = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( 200 !== wp_remote_retrieve_response_code( $response ) || ! is_array( $data ) ) {
		$why = is_array( $data ) && isset( $data['error']['message'] ) ? (string) $data['error']['message'] : (string) wp_remote_retrieve_response_code( $response );
		/* translators: %s: Google's answer. */
		return new WP_Error( 'goede_hosting_gsc_api', sprintf( __( 'Search Console antwoordde: %s', 'goede-hosting' ), sanitize_text_field( $why ) ) );
	}
	return $data;
}

/**
 * The properties this account can read, best match for this site first.
 *
 * @return string[]|WP_Error
 */
function goede_hosting_gsc_properties() {
	$cached = get_transient( 'goede_hosting_gsc_sites' );
	if ( is_array( $cached ) ) {
		return $cached;
	}
	$data = goede_hosting_gsc_request( 'sites' );
	if ( is_wp_error( $data ) ) {
		return $data;
	}
	$sites = array();
	foreach ( (array) ( $data['siteEntry'] ?? array() ) as $entry ) {
		if ( isset( $entry['siteUrl'] ) && is_string( $entry['siteUrl'] ) && 'siteUnverifiedUser' !== ( $entry['permissionLevel'] ?? '' ) ) {
			$sites[] = $entry['siteUrl'];
		}
	}
	$sites = goede_hosting_gsc_sort_properties( $sites, home_url( '/' ) );
	set_transient( 'goede_hosting_gsc_sites', $sites, HOUR_IN_SECONDS );
	return $sites;
}

/**
 * Sorts properties: the domain property of this site, then the URL prefix of the
 * home page, then the rest (only ones that belong to this site's host).
 *
 * @param string[] $sites Property URLs (https://… or sc-domain:…).
 * @param string   $home  Home URL.
 * @return string[]
 */
function goede_hosting_gsc_sort_properties( $sites, $home ) {
	$host  = strtolower( (string) wp_parse_url( $home, PHP_URL_HOST ) );
	$bare  = preg_replace( '/^www\./', '', $host );
	$score = array();
	foreach ( array_unique( $sites ) as $site ) {
		$s = strtolower( $site );
		if ( 'sc-domain:' . $bare === $s ) {
			$score[ $site ] = 3;
		} elseif ( trailingslashit( strtolower( $home ) ) === $s ) {
			$score[ $site ] = 2;
		} elseif ( in_array( strtolower( (string) wp_parse_url( $site, PHP_URL_HOST ) ), array( $host, $bare, 'www.' . $bare ), true ) ) {
			$score[ $site ] = 1;
		}
	}
	arsort( $score );
	return array_keys( $score );
}

/**
 * The property in use: chosen, else the best match (looked up once).
 *
 * @return string|WP_Error
 */
function goede_hosting_gsc_property() {
	$own = (string) get_option( GOEDE_HOSTING_GSC_PROPERTY_OPTION, '' );
	if ( '' !== $own ) {
		return $own;
	}
	$sites = goede_hosting_gsc_properties();
	if ( is_wp_error( $sites ) ) {
		return $sites;
	}
	if ( ! $sites ) {
		return new WP_Error( 'goede_hosting_gsc_property', __( 'Het serviceaccount heeft nog geen toegang tot deze site in Search Console. Voeg het e-mailadres toe als gebruiker (Instellingen > Gebruikers en rechten, rechten "Beperkt").', 'goede-hosting' ) );
	}
	update_option( GOEDE_HOSTING_GSC_PROPERTY_OPTION, $sites[0], false );
	return $sites[0];
}

/**
 * Path (and query) of a URL relative to the site, the key the data is kept under.
 *
 * @param string $url Full URL.
 * @return string Like "/contact/".
 */
function goede_hosting_gsc_path( $url ) {
	$path  = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
	$query = (string) wp_parse_url( (string) $url, PHP_URL_QUERY );
	$base  = untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
	if ( '' !== $base && str_starts_with( $path, $base ) ) {
		$path = substr( $path, strlen( $base ) );
	}
	return ( '' !== $path ? $path : '/' ) . ( '' !== $query ? '?' . $query : '' );
}

/**
 * One searchAnalytics query.
 *
 * @param string   $property   Property.
 * @param string[] $dimensions Dimensions.
 * @param array    $range      array( start, end ) as Y-m-d.
 * @param int      $limit      Rows.
 * @return array|WP_Error Rows.
 */
function goede_hosting_gsc_query( $property, $dimensions, $range, $limit ) {
	$data = goede_hosting_gsc_request(
		'sites/' . rawurlencode( $property ) . '/searchAnalytics/query',
		array(
			'startDate'  => $range[0],
			'endDate'    => $range[1],
			'dimensions' => $dimensions,
			'rowLimit'   => $limit,
			'dataState'  => 'final',
		)
	);
	return is_wp_error( $data ) ? $data : (array) ( $data['rows'] ?? array() );
}

/**
 * Rounds a row: clicks, impressions, CTR (%), position.
 *
 * @param array $row API row.
 * @return array{0: int, 1: int, 2: float, 3: float}
 */
function goede_hosting_gsc_numbers( $row ) {
	return array( (int) ( $row['clicks'] ?? 0 ), (int) ( $row['impressions'] ?? 0 ), round( (float) ( $row['ctr'] ?? 0 ) * 100, 1 ), round( (float) ( $row['position'] ?? 0 ), 1 ) );
}

/**
 * Fetches the last 28 days with data and stores them.
 *
 * @return true|WP_Error
 */
function goede_hosting_gsc_sync() {
	$property = goede_hosting_gsc_property();
	if ( is_wp_error( $property ) ) {
		update_option( GOEDE_HOSTING_GSC_ERROR_OPTION, $property->get_error_message(), false );
		return $property;
	}
	// Search Console data is final after about three days.
	$end   = gmdate( 'Y-m-d', time() - 3 * DAY_IN_SECONDS );
	$range = array( gmdate( 'Y-m-d', strtotime( $end . ' -27 days' ) ), $end );

	$totals  = goede_hosting_gsc_query( $property, array(), $range, 1 );
	$pages   = goede_hosting_gsc_query( $property, array( 'page' ), $range, 1000 );
	$queries = goede_hosting_gsc_query( $property, array( 'query' ), $range, 100 );
	$pairs   = goede_hosting_gsc_query( $property, array( 'page', 'query' ), $range, 5000 );
	foreach ( array( $totals, $pages, $queries, $pairs ) as $result ) {
		if ( is_wp_error( $result ) ) {
			update_option( GOEDE_HOSTING_GSC_ERROR_OPTION, $result->get_error_message(), false );
			return $result;
		}
	}

	$data = array(
		'synced'   => time(),
		'property' => $property,
		'range'    => $range,
		'totals'   => isset( $totals[0] ) ? goede_hosting_gsc_numbers( $totals[0] ) : array( 0, 0, 0.0, 0.0 ),
		'pages'    => array(),
		'queries'  => array(),
		'by_page'  => array(),
	);
	foreach ( $pages as $row ) {
		$data['pages'][ goede_hosting_gsc_path( (string) ( $row['keys'][0] ?? '' ) ) ] = goede_hosting_gsc_numbers( $row );
	}
	foreach ( $queries as $row ) {
		$data['queries'][] = array_merge( array( mb_substr( sanitize_text_field( (string) ( $row['keys'][0] ?? '' ) ), 0, 200 ) ), goede_hosting_gsc_numbers( $row ) );
	}
	// Top ten search queries per page (rows come sorted by clicks).
	foreach ( $pairs as $row ) {
		$path = goede_hosting_gsc_path( (string) ( $row['keys'][0] ?? '' ) );
		if ( count( $data['by_page'][ $path ] ?? array() ) < 10 ) {
			$data['by_page'][ $path ][] = array_merge( array( mb_substr( sanitize_text_field( (string) ( $row['keys'][1] ?? '' ) ), 0, 200 ) ), goede_hosting_gsc_numbers( $row ) );
		}
	}
	update_option( GOEDE_HOSTING_GSC_DATA_OPTION, $data, false );
	delete_option( GOEDE_HOSTING_GSC_ERROR_OPTION );
	return true;
}
add_action( 'goede_hosting_gsc_sync', 'goede_hosting_gsc_sync' );

/**
 * Daily sync while a key is set.
 */
function goede_hosting_gsc_schedule() {
	$connected = '' !== goede_hosting_gsc_key_source();
	$next      = wp_next_scheduled( 'goede_hosting_gsc_sync' );
	if ( $connected && ! $next ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'goede_hosting_gsc_sync' );
	} elseif ( ! $connected && $next ) {
		wp_clear_scheduled_hook( 'goede_hosting_gsc_sync' );
	}
}
add_action( 'admin_init', 'goede_hosting_gsc_schedule' );

/**
 * The synced data, or null.
 *
 * @return array|null
 */
function goede_hosting_gsc_data() {
	$data = get_option( GOEDE_HOSTING_GSC_DATA_OPTION );
	return is_array( $data ) && isset( $data['pages'] ) ? $data : null;
}

/**
 * Numbers and top search queries of one post.
 *
 * @param int|WP_Post $post Post.
 * @return array{stats: array|null, queries: array}|null Null without data.
 */
function goede_hosting_gsc_post_stats( $post ) {
	$data = goede_hosting_gsc_data();
	$url  = $data ? get_permalink( $post ) : false;
	if ( ! $url ) {
		return null;
	}
	$path = goede_hosting_gsc_path( $url );
	return array(
		'stats'   => $data['pages'][ $path ] ?? null,
		'queries' => $data['by_page'][ $path ] ?? array(),
	);
}
