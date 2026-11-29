<?php
/**
 * SEO module: redirects and the "not found" (404) log.
 *
 *  - Redirects 301, 302, 307 and 410 (gone), exact or as a regular expression
 *    (length-limited, run with a low backtrack limit so a bad pattern can't hang
 *    the site). Stored in their own table; one indexed query per request.
 *  - Automatic redirects: when the address of a published page or post changes
 *    (slug or parent), or of a category/tag, the old address keeps working.
 *    Children of a moved page move along. Chains are shortened.
 *  - 404 log: which addresses give "not found", how often, from which site
 *    (host only). No IP addresses or browsers are stored. At most 1000 rows,
 *    older than 90 days are removed daily.
 *
 * The admin screens are in redirects-admin.php.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/** Database version of the two tables. */
const GOEDE_HOSTING_REDIRECTS_DB = '1';

/** Most rows in the 404 log. */
const GOEDE_HOSTING_404_MAX = 1000;

/** Most regular expressions checked per request. */
const GOEDE_HOSTING_REDIRECTS_REGEX_MAX = 200;

/**
 * Table names.
 *
 * @return array{redirects: string, log: string}
 */
function goede_hosting_redirect_tables() {
	global $wpdb;
	return array(
		'redirects' => $wpdb->prefix . 'gh_redirects',
		'log'       => $wpdb->prefix . 'gh_404',
	);
}

/**
 * Status codes that can be chosen.
 *
 * @return array<int, string>
 */
function goede_hosting_redirect_codes() {
	return array(
		301 => __( '301 Permanent verplaatst', 'goede-hosting' ),
		302 => __( '302 Tijdelijk verplaatst', 'goede-hosting' ),
		307 => __( '307 Tijdelijk (zelfde methode)', 'goede-hosting' ),
		410 => __( '410 Verwijderd (geen doel)', 'goede-hosting' ),
	);
}

/**
 * Creates or updates the tables (once per database version).
 */
function goede_hosting_redirects_install() {
	if ( get_option( 'goede_hosting_redirects_db' ) === GOEDE_HOSTING_REDIRECTS_DB ) {
		return;
	}
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$t       = goede_hosting_redirect_tables();
	$charset = $wpdb->get_charset_collate();
	dbDelta(
		"CREATE TABLE {$t['redirects']} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		source varchar(1000) NOT NULL DEFAULT '',
		target varchar(2000) NOT NULL DEFAULT '',
		code smallint(3) unsigned NOT NULL DEFAULT 301,
		regex tinyint(1) unsigned NOT NULL DEFAULT 0,
		hits bigint(20) unsigned NOT NULL DEFAULT 0,
		last_hit datetime DEFAULT NULL,
		created datetime DEFAULT NULL,
		origin varchar(20) NOT NULL DEFAULT '',
		note varchar(255) NOT NULL DEFAULT '',
		PRIMARY KEY  (id),
		KEY source (source(191)),
		KEY regex (regex)
		) $charset;"
	);
	dbDelta(
		"CREATE TABLE {$t['log']} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		url varchar(1000) NOT NULL DEFAULT '',
		url_hash char(32) NOT NULL DEFAULT '',
		hits bigint(20) unsigned NOT NULL DEFAULT 0,
		referrer varchar(255) NOT NULL DEFAULT '',
		first_seen datetime DEFAULT NULL,
		last_seen datetime DEFAULT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY url_hash (url_hash),
		KEY last_seen (last_seen)
		) $charset;"
	);
	update_option( 'goede_hosting_redirects_db', GOEDE_HOSTING_REDIRECTS_DB );
	goede_hosting_redirects_flush();
}
add_action( 'init', 'goede_hosting_redirects_install', 5 );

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
	if ( preg_match( '#^(https?:)?//#i', $url ) ) {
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
 * Checks a regular expression: not too long, valid, no flags or delimiters needed.
 *
 * @param string $pattern Pattern without delimiters.
 * @return true|WP_Error
 */
function goede_hosting_redirect_check_regex( $pattern ) {
	if ( mb_strlen( $pattern ) > 250 ) {
		return new WP_Error( 'regex', __( 'Reguliere expressie is te lang (meer dan 250 tekens).', 'goede-hosting' ) );
	}
	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- an invalid pattern is reported below.
	if ( false === @preg_match( goede_hosting_redirect_delimit( $pattern ), '' ) ) {
		return new WP_Error( 'regex', __( 'Deze reguliere expressie klopt niet.', 'goede-hosting' ) );
	}
	return true;
}

/**
 * Wraps a pattern in delimiters (case-insensitive, UTF-8).
 *
 * @param string $pattern Pattern.
 * @return string
 */
function goede_hosting_redirect_delimit( $pattern ) {
	return '~' . str_replace( '~', '\~', $pattern ) . '~iu';
}

/**
 * Adds or changes a redirect.
 *
 * @param array $data source, target, code, regex, origin, note (unslashed).
 * @param int   $id   Existing redirect (0 = new).
 * @return int|WP_Error ID.
 */
function goede_hosting_redirect_save( $data, $id = 0 ) {
	global $wpdb;
	$t     = goede_hosting_redirect_tables();
	$code  = (int) ( $data['code'] ?? 301 );
	$code  = array_key_exists( $code, goede_hosting_redirect_codes() ) ? $code : 301;
	$regex = ! empty( $data['regex'] );
	$raw   = trim( (string) ( $data['source'] ?? '' ) );
	if ( $regex ) {
		$source = mb_substr( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $raw ), 0, 250 );
		$valid  = goede_hosting_redirect_check_regex( $source );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
	} else {
		$source = goede_hosting_redirect_normalize( $raw );
		if ( preg_match( '#^(https?:)?//#i', $source ) ) {
			return new WP_Error( 'source', __( 'Het oude adres moet op deze site staan.', 'goede-hosting' ) );
		}
	}
	if ( '' === $source || ( '/' === $source && ! $regex ) ) {
		return new WP_Error( 'source', __( 'Vul het oude adres in (niet alleen "/").', 'goede-hosting' ) );
	}
	$target = '';
	if ( 410 !== $code ) {
		$target = trim( (string) ( $data['target'] ?? '' ) );
		if ( '' === $target ) {
			return new WP_Error( 'target', __( 'Vul het nieuwe adres in.', 'goede-hosting' ) );
		}
		if ( preg_match( '#^(https?:)?//#i', $target ) ) {
			$target = esc_url_raw( $target, array( 'http', 'https' ) );
		} else {
			$target = '/' . ltrim( (string) preg_replace( '/[\x00-\x1F\x7F\s]/', '', $target ), '/' );
		}
		if ( '' === $target ) {
			return new WP_Error( 'target', __( 'Het nieuwe adres klopt niet.', 'goede-hosting' ) );
		}
		if ( ! $regex && goede_hosting_redirect_normalize( $target ) === $source ) {
			return new WP_Error( 'loop', __( 'Oud en nieuw adres zijn hetzelfde.', 'goede-hosting' ) );
		}
		// A -> B while B -> A already exists would send visitors back and forth.
		if ( ! $regex && ! preg_match( '#^(https?:)?//#i', goede_hosting_redirect_normalize( $target ) ) ) {
			$back = $wpdb->get_var( $wpdb->prepare( "SELECT target FROM {$t['redirects']} WHERE regex = 0 AND source = %s LIMIT 1", goede_hosting_redirect_normalize( $target ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
			if ( null !== $back && goede_hosting_redirect_normalize( (string) $back ) === $source ) {
				return new WP_Error( 'loop', __( 'Het nieuwe adres verwijst al terug naar het oude; dat zou een kringetje worden.', 'goede-hosting' ) );
			}
		}
	}
	$row = array(
		'source' => $source,
		'target' => mb_substr( $target, 0, 2000 ),
		'code'   => $code,
		'regex'  => $regex ? 1 : 0,
		'note'   => mb_substr( sanitize_text_field( (string) ( $data['note'] ?? '' ) ), 0, 255 ),
	);
	if ( $id ) {
		$ok = $wpdb->update( $t['redirects'], $row, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
	} else {
		// One redirect per old address: an existing one is replaced.
		$existing = goede_hosting_redirect_find_source( $source, $regex );
		if ( $existing ) {
			$ok = $wpdb->update( $t['redirects'], $row, array( 'id' => $existing ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
			$id = $existing;
		} else {
			$row['created'] = current_time( 'mysql', true );
			$row['origin']  = sanitize_key( (string) ( $data['origin'] ?? 'handmatig' ) );
			$ok             = $wpdb->insert( $t['redirects'], $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
			$id             = (int) $wpdb->insert_id;
		}
	}
	if ( false === $ok ) {
		return new WP_Error( 'db', __( 'Opslaan lukte niet.', 'goede-hosting' ) );
	}
	if ( ! $regex ) {
		// A redirect from an address that gave "not found" solves that entry.
		$wpdb->delete( $t['log'], array( 'url_hash' => md5( strtolower( $source ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
	}
	goede_hosting_redirects_flush();
	return (int) $id;
}

/**
 * ID of the redirect with this source.
 *
 * @param string $source Normalised source.
 * @param bool   $regex  Regular expression.
 * @return int
 */
function goede_hosting_redirect_find_source( $source, $regex = false ) {
	global $wpdb;
	$t = goede_hosting_redirect_tables();
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t['redirects']} WHERE source = %s AND regex = %d LIMIT 1", $source, $regex ? 1 : 0 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table, name from $wpdb->prefix.
}

/**
 * Deletes redirects.
 *
 * @param int[] $ids IDs.
 */
function goede_hosting_redirect_delete( $ids ) {
	global $wpdb;
	$t = goede_hosting_redirect_tables();
	foreach ( array_map( 'absint', (array) $ids ) as $id ) {
		$wpdb->delete( $t['redirects'], array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
	}
	goede_hosting_redirects_flush();
}

/**
 * Clears the cached list of regular expressions.
 */
function goede_hosting_redirects_flush() {
	delete_transient( 'goede_hosting_redirect_regex' );
}

/**
 * The regular expression redirects (cached; usually none).
 *
 * @return array
 */
function goede_hosting_redirect_regex_rules() {
	$rules = get_transient( 'goede_hosting_redirect_regex' );
	if ( false === $rules ) {
		global $wpdb;
		$t     = goede_hosting_redirect_tables();
		$rules = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, source, target, code FROM {$t['redirects']} WHERE regex = 1 ORDER BY id ASC LIMIT %d", GOEDE_HOSTING_REDIRECTS_REGEX_MAX ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		set_transient( 'goede_hosting_redirect_regex', $rules, DAY_IN_SECONDS );
	}
	return (array) $rules;
}

/**
 * The redirect for a request path, if any.
 *
 * @param string $path  Normalised path (without query).
 * @param string $query Query string ('' = none).
 * @return array|null Row with an extra "url" (final target) or null.
 */
function goede_hosting_redirect_match( $path, $query = '' ) {
	global $wpdb;
	$t          = goede_hosting_redirect_tables();
	$candidates = '' !== $query ? array( $path . '?' . $query, $path ) : array( $path );
	$row        = null;
	foreach ( $candidates as $candidate ) {
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, source, target, code FROM {$t['redirects']} WHERE regex = 0 AND source = %s LIMIT 1", $candidate ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		if ( $row ) {
			$row['url'] = $row['target'];
			// Exact path match without query in the rule: the visitor's query goes along.
			if ( '' !== $query && $candidate === $path && '' !== $row['url'] && false === strpos( $row['url'], '?' ) ) {
				$row['url'] .= '?' . $query;
			}
			return $row;
		}
	}
	$rules = goede_hosting_redirect_regex_rules();
	if ( ! $rules ) {
		return null;
	}
	$limit = ini_get( 'pcre.backtrack_limit' );
	ini_set( 'pcre.backtrack_limit', '100000' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- a low limit keeps a bad pattern from hanging the request; restored below.
	$found = null;
	foreach ( $rules as $rule ) {
		$m = array();
		// Only a pattern with "\?" in it looks at the query string; otherwise the query goes along.
		$with_query = false !== strpos( $rule['source'], '\?' );
		$subject    = $with_query && '' !== $query ? $path . '?' . $query : $path;
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a pattern that fails is skipped.
		if ( 1 === @preg_match( goede_hosting_redirect_delimit( $rule['source'] ), $subject, $m ) ) {
			$url = (string) preg_replace_callback(
				'/\$(\d)/',
				fn( $n ) => isset( $m[ (int) $n[1] ] ) ? goede_hosting_redirect_encode_path( $m[ (int) $n[1] ] ) : '',
				$rule['target']
			);
			// A target without its own host stays on this site, whatever was captured
			// ("/$1" with "/evil.example" must not become "//evil.example").
			if ( ! preg_match( '#^https?://#i', $rule['target'] ) ) {
				$url = wp_validate_redirect( home_url( '/' . ltrim( $url, '/' ) ), home_url( '/' ) );
			}
			// A result that matches the same pattern again would redirect forever
			// ("^/blog/(.*)" to "/blog/nieuw/$1"): skip the rule.
			$again = goede_hosting_redirect_normalize( (string) $url );
			if ( ! preg_match( '#^(https?:)?//#i', $again ) && 1 === @preg_match( goede_hosting_redirect_delimit( $rule['source'] ), $again ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the pattern already compiled above.
				continue;
			}
			if ( ! $with_query && '' !== $query && '' !== $url && false === strpos( $url, '?' ) ) {
				$url .= '?' . $query;
			}
			$rule['url'] = $url;
			$found       = $rule;
			break;
		}
	}
	ini_set( 'pcre.backtrack_limit', (string) $limit ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restores the value.
	return $found;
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
 * Addresses that are never redirected: the REST API (REST_REQUEST is not set yet
 * this early), the sitemap, robots.txt, llms.txt and the IndexNow key file.
 *
 * @param string $path  Normalised path.
 * @param string $query Query string.
 * @return bool
 */
function goede_hosting_redirect_reserved( $path, $query ) {
	$rest = '/' . trim( rest_get_url_prefix(), '/' );
	if ( $path === $rest || 0 === strpos( $path, $rest . '/' ) || preg_match( '/(^|&)rest_route=/', $query ) ) {
		return true;
	}
	if ( preg_match( '#^/(wp-sitemap[^/]*\.(xml|xsl)|robots\.txt|llms\.txt|[a-f0-9]{32}\.txt|favicon\.ico)$#i', $path ) ) {
		return true;
	}
	return (bool) preg_match( '/(^|&)(sitemap|sitemap-stylesheet)=/', $query );
}

/**
 * Removes exact redirects away from an address that is now in use again (a new
 * page got the slug an older page had), so the new page can be reached.
 *
 * @param string $url Full URL now in use.
 */
function goede_hosting_redirect_free_address( $url ) {
	$path = goede_hosting_redirect_normalize( (string) $url );
	if ( '' === $path || '/' === $path || preg_match( '#^(https?:)?//#i', $path ) ) {
		return;
	}
	global $wpdb;
	$t = goede_hosting_redirect_tables();
	$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		$t['redirects'],
		array(
			'source' => $path,
			'regex'  => 0,
		)
	);
}

/**
 * A page or post is published: its address must not redirect elsewhere.
 *
 * @param string  $new_status New status.
 * @param string  $old_status Old status.
 * @param WP_Post $post       Post.
 */
function goede_hosting_redirect_on_publish( $new_status, $old_status, $post ) {
	if ( 'publish' === $new_status && in_array( $post->post_type, goede_hosting_seo_post_types(), true ) ) {
		goede_hosting_redirect_free_address( get_permalink( $post ) );
	}
	unset( $old_status );
}
add_action( 'transition_post_status', 'goede_hosting_redirect_on_publish', 30, 3 );

/**
 * A new category or tag: its address must not redirect elsewhere.
 *
 * @param int    $term_id  Term ID.
 * @param int    $tt_id    Term taxonomy ID.
 * @param string $taxonomy Taxonomy.
 */
function goede_hosting_redirect_on_new_term( $term_id, $tt_id, $taxonomy ) {
	unset( $tt_id );
	if ( in_array( $taxonomy, goede_hosting_seo_taxonomies(), true ) ) {
		$link = get_term_link( (int) $term_id, $taxonomy );
		if ( ! is_wp_error( $link ) ) {
			goede_hosting_redirect_free_address( $link );
		}
	}
}
add_action( 'created_term', 'goede_hosting_redirect_on_new_term', 10, 3 );

/**
 * Runs the redirect of the current request (front end only).
 *
 * @param WP $wp WordPress environment.
 */
function goede_hosting_redirect_request( $wp ) {
	unset( $wp );
	if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! isset( $_SERVER['REQUEST_URI'] ) ) {
		return;
	}
	if ( ! in_array( strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ), array( 'GET', 'HEAD' ), true ) ) {
		return; // A form post is never redirected away.
	}
	$parts = wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only parsed and compared, never output.
	$home  = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
	$path  = (string) ( $parts['path'] ?? '/' );
	// A site in a subfolder: rules are relative to the site.
	if ( $home && '/' !== $home && 0 === strpos( $path, untrailingslashit( $home ) ) ) {
		$path = substr( $path, strlen( untrailingslashit( $home ) ) );
	}
	$path  = goede_hosting_redirect_normalize( '' !== $path ? $path : '/' );
	$query = (string) ( $parts['query'] ?? '' );
	if ( goede_hosting_redirect_reserved( $path, $query ) ) {
		return;
	}
	$rule = goede_hosting_redirect_match( $path, $query );
	if ( ! $rule ) {
		return;
	}
	global $wpdb;
	$t = goede_hosting_redirect_tables();
	$wpdb->query( $wpdb->prepare( "UPDATE {$t['redirects']} SET hits = hits + 1, last_hit = %s WHERE id = %d", current_time( 'mysql', true ), (int) $rule['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.

	$code = (int) $rule['code'];
	if ( 410 === $code ) {
		status_header( 410 );
		nocache_headers();
		// Show the theme's "not found" page with status 410.
		add_action(
			'wp',
			function () {
				global $wp_query;
				$wp_query->set_404();
				status_header( 410 );
			},
			99
		);
		add_filter( 'goede_hosting_seo_log_404', '__return_false' );
		return;
	}
	$url = (string) $rule['url'];
	if ( '' === $url ) {
		return;
	}
	if ( 0 === strpos( $url, '/' ) && 0 !== strpos( $url, '//' ) ) {
		$url = home_url( $url );
	}
	if ( untrailingslashit( $url ) === untrailingslashit( home_url( $path ) ) ) {
		return; // Never to itself.
	}
	header( 'X-Redirect-By: Goede Hosting' );
	wp_redirect( $url, $code, 'Goede Hosting' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- targets are set by administrators (external ones allowed); captured parts are validated above.
	exit;
}
add_action( 'parse_request', 'goede_hosting_redirect_request', 0 );

// -----------------------------------------------------------------------------
// Automatic redirects
// -----------------------------------------------------------------------------

/**
 * Adds an automatic redirect from an old to a new address, shortens chains to
 * the old address, and drops a redirect away from the new one (moved back).
 *
 * @param string $old_url Old URL.
 * @param string $new_url New URL.
 */
function goede_hosting_redirect_auto( $old_url, $new_url ) {
	if ( empty( goede_hosting_seo_settings()['redirects']['auto'] ) ) {
		return;
	}
	$from = goede_hosting_redirect_normalize( $old_url );
	$to   = goede_hosting_redirect_normalize( $new_url );
	if ( '' === $from || '/' === $from || $from === $to || preg_match( '#^(https?:)?//#i', $from ) ) {
		return;
	}
	global $wpdb;
	$t = goede_hosting_redirect_tables();
	// Moved back: the redirect away from the new address must go.
	$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		$t['redirects'],
		array(
			'source' => $to,
			'regex'  => 0,
		)
	);
	$target = goede_hosting_redirect_target_path( $new_url );
	// Chains: everything that pointed at the old address now points at the new one.
	$wpdb->query( $wpdb->prepare( "UPDATE {$t['redirects']} SET target = %s WHERE regex = 0 AND target IN (%s, %s)", $target, $from, $from . '/' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
	goede_hosting_redirect_save(
		array(
			'source' => $from,
			'target' => $target,
			'code'   => 301,
			'origin' => 'automatisch',
		)
	);
}

/**
 * Before a post is saved: remember the addresses of it and its children.
 *
 * @param int   $post_id Post ID.
 * @param array $data    New data (unused).
 */
function goede_hosting_redirect_before_update( $post_id, $data ) {
	unset( $data );
	$post = get_post( $post_id );
	if ( ! $post || 'publish' !== $post->post_status || ! in_array( $post->post_type, goede_hosting_seo_post_types(), true ) ) {
		return;
	}
	$links = array( $post_id => get_permalink( $post ) );
	if ( is_post_type_hierarchical( $post->post_type ) ) {
		foreach ( get_pages(
			array(
				'child_of'    => $post_id,
				'post_type'   => $post->post_type,
				'post_status' => 'publish',
			)
		) as $child ) {
			$links[ $child->ID ] = get_permalink( $child );
		}
	}
	$GLOBALS['goede_hosting_redirect_before'][ $post_id ] = $links;
}
add_action( 'pre_post_update', 'goede_hosting_redirect_before_update', 10, 2 );

/**
 * After a post is saved: redirect the old addresses that changed.
 *
 * @param int     $post_id Post ID.
 * @param WP_Post $after   Post after.
 */
function goede_hosting_redirect_after_update( $post_id, $after ) {
	$before = $GLOBALS['goede_hosting_redirect_before'][ $post_id ] ?? null;
	unset( $GLOBALS['goede_hosting_redirect_before'][ $post_id ] );
	if ( ! $before || 'publish' !== $after->post_status ) {
		return;
	}
	clean_post_cache( $post_id );
	foreach ( $before as $id => $old ) {
		$new = get_permalink( $id );
		if ( $old && $new && $old !== $new && false === strpos( (string) $new, '__trashed' ) ) {
			goede_hosting_redirect_auto( $old, $new );
		}
	}
}
add_action( 'post_updated', 'goede_hosting_redirect_after_update', 10, 2 );

/**
 * Before a term is saved: remember its address.
 *
 * @param int    $term_id  Term ID.
 * @param string $taxonomy Taxonomy.
 */
function goede_hosting_redirect_before_term( $term_id, $taxonomy ) {
	if ( in_array( $taxonomy, goede_hosting_seo_taxonomies(), true ) ) {
		$link = get_term_link( (int) $term_id, $taxonomy );
		if ( ! is_wp_error( $link ) ) {
			$GLOBALS['goede_hosting_redirect_term'][ $term_id ] = $link;
		}
	}
}
add_action( 'edit_terms', 'goede_hosting_redirect_before_term', 10, 2 );

/**
 * After a term is saved: redirect its old address when it changed.
 *
 * @param int    $term_id  Term ID.
 * @param int    $tt_id    Term taxonomy ID.
 * @param string $taxonomy Taxonomy.
 */
function goede_hosting_redirect_after_term( $term_id, $tt_id, $taxonomy ) {
	unset( $tt_id );
	$old = $GLOBALS['goede_hosting_redirect_term'][ $term_id ] ?? '';
	unset( $GLOBALS['goede_hosting_redirect_term'][ $term_id ] );
	if ( '' === $old ) {
		return;
	}
	clean_term_cache( (int) $term_id, $taxonomy );
	$new = get_term_link( (int) $term_id, $taxonomy );
	if ( ! is_wp_error( $new ) && $new !== $old ) {
		goede_hosting_redirect_auto( $old, $new );
	}
}
add_action( 'edited_term', 'goede_hosting_redirect_after_term', 10, 3 );

// -----------------------------------------------------------------------------
// Trash: the address of a published page that is thrown away keeps working
// -----------------------------------------------------------------------------

/**
 * Before a published page or post goes to the trash: redirect its address to the
 * parent page (posts: the first category or the posts page), or 410 when there is
 * none. The editor gets a notice with a link to change it.
 *
 * @param int $post_id Post ID.
 */
function goede_hosting_redirect_on_trash( $post_id ) {
	$post = get_post( $post_id );
	if ( ! $post || 'publish' !== $post->post_status || empty( goede_hosting_seo_settings()['redirects']['auto'] ) || ! in_array( $post->post_type, goede_hosting_seo_post_types(), true ) ) {
		return;
	}
	$target = '';
	if ( $post->post_parent && 'publish' === get_post_status( $post->post_parent ) ) {
		$target = (string) get_permalink( $post->post_parent );
	} elseif ( 'post' === $post->post_type ) {
		$categories = get_the_category( $post->ID );
		if ( $categories && 'uncategorized' !== $categories[0]->slug ) {
			$link   = get_term_link( $categories[0] );
			$target = is_wp_error( $link ) ? '' : (string) $link;
		} elseif ( (int) get_option( 'page_for_posts' ) ) {
			$target = (string) get_permalink( (int) get_option( 'page_for_posts' ) );
		}
	}
	$source = goede_hosting_redirect_normalize( (string) get_permalink( $post ) );
	$id     = goede_hosting_redirect_save(
		array(
			'source' => $source,
			'target' => '' !== $target ? goede_hosting_redirect_target_path( $target ) : '',
			'code'   => '' !== $target ? 301 : 410,
			'origin' => 'prullenbak',
			/* translators: %s: page title. */
			'note'   => sprintf( __( 'Weggegooid: %s', 'goede-hosting' ), wp_specialchars_decode( get_the_title( $post ), ENT_QUOTES ) ),
		)
	);
	if ( ! is_wp_error( $id ) ) {
		update_post_meta( $post->ID, '_gh_seo_trash_redirect', (int) $id );
	}
	if ( ! is_wp_error( $id ) && get_current_user_id() ) {
		set_transient(
			'gh_redirect_trash_' . get_current_user_id(),
			array(
				'id'     => (int) $id,
				'source' => $source,
				'target' => '' !== $target ? goede_hosting_redirect_target_path( $target ) : '',
			),
			10 * MINUTE_IN_SECONDS
		);
	}
}
add_action( 'wp_trash_post', 'goede_hosting_redirect_on_trash' );

/**
 * Back from the trash: the redirect away from its address goes.
 *
 * @param int $post_id Post ID.
 */
function goede_hosting_redirect_on_untrash( $post_id ) {
	$id = (int) get_post_meta( $post_id, '_gh_seo_trash_redirect', true );
	if ( $id ) {
		global $wpdb;
		$t = goede_hosting_redirect_tables();
		$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
			$t['redirects'],
			array(
				'id'     => $id,
				'origin' => 'prullenbak',
			)
		);
		delete_post_meta( $post_id, '_gh_seo_trash_redirect' );
		goede_hosting_redirects_flush();
	}
}
add_action( 'untrashed_post', 'goede_hosting_redirect_on_untrash' );

// -----------------------------------------------------------------------------
// 404 log
// -----------------------------------------------------------------------------

/**
 * Addresses that bots try on every WordPress site (.env, wp-config.php, old
 * admin tools …). Not worth a redirect, so not logged.
 *
 * @param string $url Normalised address.
 * @return bool
 */
function goede_hosting_redirect_is_probe( $url ) {
	$path = strtolower( (string) strtok( $url, '?' ) );
	$hit  = preg_match( '#(^|/)\.(env|git|svn|hg|aws|ssh|ds_store|htaccess|htpasswd|vscode|idea)(/|$)#', $path )
		|| preg_match( '#\.(php\d?|phtml|asp|aspx|jsp|cgi|sql|bak|old|orig|swp|log|ini|ya?ml|conf|tar|gz|tgz|zip|rar|7z)$#', $path )
		|| preg_match( '#^/(wp-admin|wp-includes|wp-content/(plugins|themes|uploads/[^/]+\.php)|cgi-bin|phpmyadmin|pma|myadmin|adminer|vendor|node_modules|xmlrpc|\.well-known/(?!security))#', $path );
	return (bool) apply_filters( 'goede_hosting_seo_404_is_probe', $hit, $url );
}

/**
 * Records a "not found" page (address, count, referring site; nothing personal).
 */
function goede_hosting_redirect_log_404() {
	if ( ! is_404() || empty( goede_hosting_seo_settings()['redirects']['log_404'] ) || ! apply_filters( 'goede_hosting_seo_log_404', true ) || ! isset( $_SERVER['REQUEST_URI'] ) ) {
		return;
	}
	$url = goede_hosting_redirect_normalize( wp_unslash( $_SERVER['REQUEST_URI'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- normalised; escaped on output.
	$url = mb_substr( sanitize_text_field( $url ), 0, 500 );
	if ( '' === $url || goede_hosting_redirect_is_probe( $url ) ) {
		return;
	}
	$referrer = '';
	if ( ! empty( $_SERVER['HTTP_REFERER'] ) ) {
		$host     = wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ), PHP_URL_HOST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised by esc_url_raw.
		$referrer = $host ? mb_substr( strtolower( (string) $host ), 0, 255 ) : '';
	}
	global $wpdb;
	$t    = goede_hosting_redirect_tables();
	$now  = current_time( 'mysql', true );
	$hash = md5( strtolower( $url ) );
	if ( '' !== $referrer ) {
		$done = $wpdb->query( $wpdb->prepare( "UPDATE {$t['log']} SET hits = hits + 1, last_seen = %s, referrer = %s WHERE url_hash = %s", $now, $referrer, $hash ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
	} else {
		$done = $wpdb->query( $wpdb->prepare( "UPDATE {$t['log']} SET hits = hits + 1, last_seen = %s WHERE url_hash = %s", $now, $hash ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
	}
	if ( ! $done ) {
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['log']}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		if ( $count >= GOEDE_HOSTING_404_MAX ) {
			// Full: the least seen, oldest entry makes room, so new addresses keep coming in.
			$oldest = (int) $wpdb->get_var( "SELECT id FROM {$t['log']} ORDER BY hits ASC, last_seen ASC LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
			$wpdb->delete( $t['log'], array( 'id' => $oldest ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		}
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
			$t['log'],
			array(
				'url'        => $url,
				'url_hash'   => $hash,
				'hits'       => 1,
				'referrer'   => $referrer,
				'first_seen' => $now,
				'last_seen'  => $now,
			)
		);
	}
}
add_action( 'template_redirect', 'goede_hosting_redirect_log_404', 99 );

/**
 * Daily: removes 404 entries older than 90 days, and the least seen ones above the limit.
 */
function goede_hosting_redirect_cleanup() {
	global $wpdb;
	$t = goede_hosting_redirect_tables();
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$t['log']} WHERE last_seen < %s", gmdate( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
	$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['log']}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
	$keep  = (int) floor( GOEDE_HOSTING_404_MAX * 0.8 );
	if ( $count > $keep ) {
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$t['log']} ORDER BY hits ASC, last_seen ASC LIMIT %d", $count - $keep ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		foreach ( array_chunk( array_map( 'absint', $ids ), 200 ) as $chunk ) {
			$wpdb->query( "DELETE FROM {$t['log']} WHERE id IN (" . implode( ',', $chunk ) . ')' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- own table, integers only.
		}
	}
}
add_action( 'goede_hosting_seo_daily', 'goede_hosting_redirect_cleanup' );

/**
 * Schedules the daily SEO tasks.
 */
function goede_hosting_seo_schedule() {
	if ( ! wp_next_scheduled( 'goede_hosting_seo_daily' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'goede_hosting_seo_daily' );
	}
}
add_action( 'init', 'goede_hosting_seo_schedule' );
add_action(
	'goede_hosting_deactivate',
	function () {
		wp_clear_scheduled_hook( 'goede_hosting_seo_daily' );
	}
);
