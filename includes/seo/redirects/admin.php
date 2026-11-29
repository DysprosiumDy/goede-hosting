<?php
/**
 * SEO module: Goede Hosting > Doorverwijzingen (administrators).
 *
 * Tabs: redirects (add, edit, delete, search), "niet gevonden" (the 404 log with
 * a one-click redirect and a suggested target), and import / export (CSV, Apache
 * .htaccess, nginx). Every action goes through admin-post.php with a nonce and
 * the manage_options capability.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Menu item.
 */
function goede_hosting_redirects_menu() {
	add_submenu_page( 'goede-hosting', __( 'Doorverwijzingen', 'goede-hosting' ), __( 'Doorverwijzingen', 'goede-hosting' ), 'manage_options', 'goede-hosting-redirects', 'goede_hosting_redirects_page' );
}
add_action( 'admin_menu', 'goede_hosting_redirects_menu', 21 );

/**
 * After a page went to the trash: says where its address now goes, with a link to change it.
 */
function goede_hosting_redirects_trash_notice() {
	if ( ! current_user_can( 'edit_posts' ) ) {
		return;
	}
	$info = get_transient( 'gh_redirect_trash_' . get_current_user_id() );
	if ( ! is_array( $info ) ) {
		return;
	}
	delete_transient( 'gh_redirect_trash_' . get_current_user_id() );
	$text = '' !== $info['target']
		/* translators: 1: old address, 2: new address. */
		? sprintf( __( 'Het adres %1$s verwijst nu door naar %2$s, zodat bezoekers en Google niet op "niet gevonden" uitkomen.', 'goede-hosting' ), $info['source'], $info['target'] )
		/* translators: %s: old address. */
		: sprintf( __( 'Het adres %s meldt nu "verwijderd" (410), zodat Google het snel uit de zoekresultaten haalt.', 'goede-hosting' ), $info['source'] );
	echo '<div class="notice notice-info is-dismissible"><p>' . esc_html( $text );
	if ( current_user_can( 'manage_options' ) ) {
		echo ' <a href="' . esc_url( goede_hosting_redirects_url( 'redirects', array( 'edit' => (int) $info['id'] ) ) ) . '">' . esc_html__( 'Ergens anders heen sturen', 'goede-hosting' ) . '</a>';
	}
	echo '</p></div>';
}
add_action( 'admin_notices', 'goede_hosting_redirects_trash_notice' );

/**
 * URL of a tab.
 *
 * @param string $tab  Tab.
 * @param array  $args Extra query args.
 * @return string
 */
function goede_hosting_redirects_url( $tab = 'redirects', $args = array() ) {
	return add_query_arg( array_merge( array( 'page' => 'goede-hosting-redirects', 'tab' => $tab ), $args ), admin_url( 'admin.php' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
}

/**
 * Checks capability and nonce of an admin-post action.
 *
 * @param string $action Nonce action.
 */
function goede_hosting_redirects_guard( $action ) {
	goede_hosting_seo_admin_guard( $action );
}

/**
 * Remembers a message for the next page view of this user.
 *
 * @param string $message Text.
 * @param string $type    success|error|warning.
 */
function goede_hosting_redirects_notice( $message, $type = 'success' ) {
	goede_hosting_seo_flash( 'redirects', $message, $type );
}

/**
 * Saves a redirect (new or edited).
 */
function goede_hosting_redirects_handle_save() {
	goede_hosting_redirects_guard( 'gh_redirect_save' );
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in the guard.
	$id     = absint( $_POST['id'] ?? 0 );
	$result = goede_hosting_redirect_save(
		array(
			'source' => (string) wp_unslash( $_POST['source'] ?? '' ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- normalised/validated in goede_hosting_redirect_save().
			'target' => (string) wp_unslash( $_POST['target'] ?? '' ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated in goede_hosting_redirect_save().
			'code'   => absint( $_POST['code'] ?? 301 ),
			'regex'  => ! empty( $_POST['regex'] ),
			'note'   => (string) wp_unslash( $_POST['note'] ?? '' ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised in goede_hosting_redirect_save().
		),
		$id
	);
	// phpcs:enable
	if ( is_wp_error( $result ) ) {
		goede_hosting_redirects_notice( $result->get_error_message(), 'error' );
		wp_safe_redirect(
			goede_hosting_redirects_url(
				'redirects',
				array(
					'edit'   => $id,
					'source' => rawurlencode( wp_unslash( (string) ( $_POST['source'] ?? '' ) ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- echoed back escaped into the form.
					'target' => rawurlencode( wp_unslash( (string) ( $_POST['target'] ?? '' ) ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- echoed back escaped into the form.
				)
			)
		);
		exit;
	}
	goede_hosting_redirects_notice( $id ? __( 'Doorverwijzing bijgewerkt.', 'goede-hosting' ) : __( 'Doorverwijzing toegevoegd.', 'goede-hosting' ) );
	wp_safe_redirect( goede_hosting_redirects_url() );
	exit;
}
add_action( 'admin_post_gh_redirect_save', 'goede_hosting_redirects_handle_save' );

/**
 * Deletes redirects (one or a selection).
 */
function goede_hosting_redirects_handle_delete() {
	goede_hosting_redirects_guard( 'gh_redirect_delete' );
	$ids = array_map( 'absint', (array) wp_unslash( $_REQUEST['ids'] ?? array() ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Recommended -- absint; nonce checked in the guard.
	goede_hosting_redirect_delete( $ids );
	/* translators: %d: number of redirects. */
	goede_hosting_redirects_notice( sprintf( _n( '%d doorverwijzing verwijderd.', '%d doorverwijzingen verwijderd.', count( $ids ), 'goede-hosting' ), count( $ids ) ) );
	wp_safe_redirect( goede_hosting_redirects_url() );
	exit;
}
add_action( 'admin_post_gh_redirect_delete', 'goede_hosting_redirects_handle_delete' );

/**
 * Deletes 404 entries (a selection, or all).
 */
function goede_hosting_redirects_handle_404_delete() {
	goede_hosting_redirects_guard( 'gh_404_delete' );
	global $wpdb;
	$t = goede_hosting_redirect_tables();
	if ( ! empty( $_REQUEST['all'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked in the guard.
		$wpdb->query( "DELETE FROM {$t['log']}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		goede_hosting_redirects_notice( __( 'Lijst leeggemaakt.', 'goede-hosting' ) );
	} else {
		$ids = array_map( 'absint', (array) wp_unslash( $_REQUEST['ids'] ?? array() ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Recommended -- absint; nonce checked in the guard.
		foreach ( $ids as $id ) {
			$wpdb->delete( $t['log'], array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		}
		goede_hosting_redirects_notice( __( 'Verwijderd uit de lijst.', 'goede-hosting' ) );
	}
	wp_safe_redirect( goede_hosting_redirects_url( '404' ) );
	exit;
}
add_action( 'admin_post_gh_404_delete', 'goede_hosting_redirects_handle_404_delete' );

/**
 * Imports redirects from pasted text or an uploaded file.
 */
function goede_hosting_redirects_handle_import() {
	goede_hosting_redirects_guard( 'gh_redirect_import' );
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in the guard.
	$text = (string) wp_unslash( $_POST['text'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parsed line by line; every value is validated on save.
	if ( ! empty( $_FILES['file']['tmp_name'] ) && is_uploaded_file( $_FILES['file']['tmp_name'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- a temp path from PHP.
		if ( (int) ( $_FILES['file']['size'] ?? 0 ) > MB_IN_BYTES ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cast to int.
			goede_hosting_redirects_notice( __( 'Bestand is groter dan 1 MB.', 'goede-hosting' ), 'error' );
			wp_safe_redirect( goede_hosting_redirects_url( 'import' ) );
			exit;
		}
		$text .= "\n" . (string) file_get_contents( $_FILES['file']['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- local uploaded temp file.
	}
	// phpcs:enable
	$rows   = goede_hosting_redirect_parse_import( $text );
	$done   = 0;
	$errors = array();
	foreach ( array_slice( $rows, 0, 5000 ) as $row ) {
		$row['origin'] = 'import';
		$result        = goede_hosting_redirect_save( $row );
		if ( is_wp_error( $result ) ) {
			$errors[] = $row['source'] . ': ' . $result->get_error_message();
		} else {
			++$done;
		}
	}
	/* translators: %d: number of redirects. */
	$message = sprintf( _n( '%d doorverwijzing geïmporteerd.', '%d doorverwijzingen geïmporteerd.', $done, 'goede-hosting' ), $done );
	if ( $errors ) {
		/* translators: %s: list of problems. */
		$message .= ' ' . sprintf( __( 'Overgeslagen: %s', 'goede-hosting' ), implode( '; ', array_slice( $errors, 0, 10 ) ) . ( count( $errors ) > 10 ? ' …' : '' ) );
	}
	goede_hosting_redirects_notice( $message, $errors ? 'warning' : 'success' );
	wp_safe_redirect( goede_hosting_redirects_url( $done ? 'redirects' : 'import' ) );
	exit;
}
add_action( 'admin_post_gh_redirect_import', 'goede_hosting_redirects_handle_import' );

/**
 * Reads redirects from CSV, Apache (.htaccess) or nginx lines.
 *
 * @param string $text Text.
 * @return array<int, array{source: string, target: string, code: int, regex: bool}>
 */
function goede_hosting_redirect_parse_import( $text ) {
	$rows = array();
	$add  = function ( $source, $target, $code, $regex ) use ( &$rows ) {
		$code = 'gone' === $code ? 410 : ( in_array( $code, array( 'permanent', 'permanentredirect' ), true ) ? 301 : ( in_array( $code, array( 'temp', 'redirect', 'tempredirect' ), true ) ? 302 : (int) $code ) );
		if ( $regex ) {
			// "^/oud/?$" without special characters is just an address.
			$plain = preg_replace( '#^\^|/?\??\$$#', '', $source );
			if ( ! preg_match( '/[\\\\()\[\]{}*+?|.^$]/', (string) $plain ) ) {
				$source = $plain;
				$regex  = false;
			}
		}
		$rows[] = array(
			'source' => (string) $source,
			'target' => (string) $target,
			'code'   => $code ? $code : 301,
			'regex'  => (bool) $regex,
		);
	};
	foreach ( preg_split( '/\R/', (string) $text ) as $line ) {
		$line = trim( $line );
		if ( '' === $line || '#' === $line[0] ) {
			continue;
		}
		// Apache: Redirect [code] /old [/new], RedirectPermanent /old /new, RedirectMatch [code] regex target.
		if ( preg_match( '/^Redirect(Permanent|Temp|Match)?\s+(?:(\d{3}|permanent|temp|gone|seeother)\s+)?("[^"]+"|\S+)(?:\s+("[^"]+"|\S+))?/i', $line, $m ) ) {
			$kind = strtolower( $m[1] );
			$code = 'permanent' === $kind ? '301' : ( 'temp' === $kind ? '302' : strtolower( $m[2] ? $m[2] : '302' ) );
			$add( trim( $m[3], '"' ), trim( $m[4] ?? '', '"' ), $code, 'match' === $kind );
			continue;
		}
		// Apache: RewriteRule ^old$ /new [R=301,L] (patterns in .htaccess have no leading slash).
		if ( preg_match( '/^RewriteRule\s+(\S+)\s+(\S+)\s+\[([^\]]*)\]/i', $line, $m ) ) {
			if ( ! preg_match( '/\bR(?:=(\d{3}))?\b/i', $m[3], $r ) && ! preg_match( '/\bG\b/i', $m[3] ) ) {
				continue; // An internal rewrite, not a redirect.
			}
			$pattern = preg_replace( '#^\^(?!/)#', '^/', $m[1] );
			$add( $pattern, '-' === $m[2] ? '' : $m[2], preg_match( '/\bG\b/i', $m[3] ) ? 'gone' : ( $r[1] ?? '302' ), true );
			continue;
		}
		// nginx: "rewrite ^/old$ /new permanent".
		if ( preg_match( '/^rewrite\s+(\S+)\s+(\S+?)\s*(permanent|redirect)?\s*;/i', $line, $m ) ) {
			$add( $m[1], $m[2], isset( $m[3] ) && 0 === strcasecmp( $m[3], 'permanent' ) ? '301' : '302', true );
			continue;
		}
		// nginx: "location = /old { return 301 /new }" or "location ~ regex { … }".
		if ( preg_match( '/^location\s+(=|~\*?)\s*(\S+)\s*\{\s*return\s+(\d{3})(?:\s+(\S+?))?\s*;\s*\}/i', $line, $m ) ) {
			$add( $m[2], $m[4] ?? '', $m[3], '=' !== $m[1] );
			continue;
		}
		// CSV lines: old address, new address, code and regex (both optional); also with ; or tab between.
		$sep  = substr_count( $line, ';' ) > substr_count( $line, ',' ) ? ';' : ( false !== strpos( $line, "\t" ) ? "\t" : ',' );
		$cols = array_map( 'trim', str_getcsv( $line, $sep, '"', '' ) );
		if ( count( $cols ) >= 2 && preg_match( '#^(/|https?://|\^)#i', $cols[0] ) ) {
			$code  = isset( $cols[2] ) && preg_match( '/^\d{3}$/', $cols[2] ) ? $cols[2] : '301';
			$regex = isset( $cols[3] ) && in_array( strtolower( $cols[3] ), array( '1', 'ja', 'yes', 'regex', 'true' ), true );
			$add( $cols[0], $cols[1], $code, $regex );
		}
	}
	return $rows;
}

/**
 * Downloads all redirects as CSV, Apache or nginx.
 */
function goede_hosting_redirects_handle_export() {
	goede_hosting_redirects_guard( 'gh_redirect_export' );
	$format = sanitize_key( wp_unslash( $_GET['format'] ?? 'csv' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked in the guard.
	global $wpdb;
	$t    = goede_hosting_redirect_tables();
	$rows = (array) $wpdb->get_results( "SELECT source, target, code, regex FROM {$t['redirects']} ORDER BY regex ASC, source ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
	$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
	$out  = array();
	if ( 'apache' === $format || 'nginx' === $format ) {
		$out[] = '# ' . sprintf( 'Goede Hosting redirects, %s, %s', $host, gmdate( 'Y-m-d' ) );
		foreach ( $rows as $r ) {
			$code   = (int) $r['code'];
			$target = (string) $r['target'];
			if ( ! $r['regex'] && false !== strpos( $r['source'], '?' ) ) {
				$out[] = '# ' . __( 'Overgeslagen (met ?): ', 'goede-hosting' ) . $r['source'];
				continue;
			}
			// A target with spaces, quotes, ; { } or a line break could change the server configuration.
			if ( 410 !== $code && ! preg_match( '#^[^\s"\'`;{}\\\\]+$#', $target ) ) {
				$out[] = '# ' . __( 'Overgeslagen (doel met spaties of leestekens): ', 'goede-hosting' ) . preg_replace( '/[\r\n]/', '', $r['source'] );
				continue;
			}
			$source = $r['regex'] ? $r['source'] : goede_hosting_redirect_encode_path( $r['source'] );
			if ( 'apache' === $format ) {
				if ( $r['regex'] ) {
					$out[] = 'RedirectMatch ' . ( 410 === $code ? 'gone' : $code ) . ' "' . str_replace( '"', '\"', $source ) . '"' . ( 410 === $code ? '' : ' "' . str_replace( '"', '\"', $target ) . '"' );
				} else {
					$out[] = 'Redirect ' . ( 410 === $code ? 'gone' : $code ) . ' ' . $source . ( 410 === $code ? '' : ' ' . $target );
				}
			} else {
				$return = 410 === $code ? 'return 410;' : 'return ' . $code . ' ' . $target . ';';
				// Exact addresses also match with a trailing slash, as they do in WordPress.
				$pattern = $r['regex'] ? $source : '^' . preg_quote( $source, '~' ) . '/?$';
				$out[]   = 'location ~* "' . str_replace( '"', '\"', $pattern ) . '" { ' . $return . ' }';
			}
		}
		$name = 'apache' === $format ? 'doorverwijzingen.htaccess.txt' : 'doorverwijzingen.nginx.conf.txt';
		$type = 'text/plain';
	} else {
		$out[] = 'oud,nieuw,code,regex';
		foreach ( $rows as $r ) {
			$out[] = implode(
				',',
				array_map(
					function ( $v ) {
						$v = (string) $v;
						// Formula injection in Excel: a leading = + - @ is made harmless.
						if ( preg_match( '/^[=+\-@\t\r]/', $v ) ) {
							$v = "'" . $v;
						}
						return '"' . str_replace( '"', '""', $v ) . '"';
					},
					array( $r['source'], $r['target'], $r['code'], $r['regex'] ? 'regex' : '' )
				)
			);
		}
		$name = 'doorverwijzingen.csv';
		$type = 'text/csv';
	}
	nocache_headers();
	header( 'Content-Type: ' . $type . '; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="' . $name . '"' );
	header( 'X-Content-Type-Options: nosniff' );
	echo implode( "\n", $out ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a text file download, not HTML.
	exit;
}
add_action( 'admin_post_gh_redirect_export', 'goede_hosting_redirects_handle_export' );

/**
 * A likely new address for an address that gives "not found": a published page
 * or post with the same last part of the address, else the best search hit.
 *
 * @param string $url Address (path).
 * @return string Path or ''.
 */
function goede_hosting_redirect_suggest( $url ) {
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	$slug = sanitize_title( basename( untrailingslashit( $path ) ) );
	if ( '' === $slug ) {
		return '';
	}
	$base  = array(
		'post_type'      => goede_hosting_seo_post_types(),
		'post_status'    => 'publish',
		'posts_per_page' => 1,
		'post__not_in'   => array( (int) get_option( 'page_on_front' ) ), // The home page is never a useful guess.
	);
	$posts = get_posts( array_merge( $base, array( 'name' => $slug ) ) );
	if ( ! $posts ) {
		$posts = get_posts( array_merge( $base, array( 's' => str_replace( '-', ' ', $slug ) ) ) );
	}
	return $posts ? goede_hosting_redirect_target_path( get_permalink( $posts[0] ) ) : '';
}

/**
 * The page.
 */
function goede_hosting_redirects_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view parameters.
	$tab = sanitize_key( wp_unslash( $_GET['tab'] ?? 'redirects' ) );
	echo '<div class="wrap"><h1>' . esc_html__( 'Doorverwijzingen', 'goede-hosting' ) . '</h1>';
	goede_hosting_seo_flash_render( 'redirects' );
	if ( '' !== goede_hosting_seo_conflict() ) {
		/* translators: %s: plugin name. */
		echo '<div class="notice notice-info"><p>' . esc_html( sprintf( __( '%s is actief; de doorverwijzingen hier werken wel gewoon.', 'goede-hosting' ), goede_hosting_seo_conflict() ) ) . '</p></div>';
	}
	global $wpdb;
	$t      = goede_hosting_redirect_tables();
	$counts = array(
		'redirects' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['redirects']}" ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		'404'       => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['log']}" ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
	);
	$tabs   = array(
		/* translators: %d: count. */
		'redirects' => sprintf( __( 'Doorverwijzingen (%d)', 'goede-hosting' ), $counts['redirects'] ),
		/* translators: %d: count. */
		'404'       => sprintf( __( 'Niet gevonden (%d)', 'goede-hosting' ), $counts['404'] ),
		'import'    => __( 'Importeren en exporteren', 'goede-hosting' ),
	);
	echo '<nav class="nav-tab-wrapper">';
	foreach ( $tabs as $key => $label ) {
		echo '<a class="nav-tab' . ( $key === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( goede_hosting_redirects_url( $key ) ) . '">' . esc_html( $label ) . '</a>';
	}
	echo '</nav>';

	$paged    = max( 1, absint( $_GET['paged'] ?? 1 ) );
	$per_page = 50;
	$search   = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
	$like     = '%' . $wpdb->esc_like( $search ) . '%';

	$ctx = array(
		't'        => $t,
		'counts'   => $counts,
		'paged'    => $paged,
		'per_page' => $per_page,
		'search'   => $search,
		'like'     => $like,
	);
	if ( '404' === $tab ) {
		goede_hosting_redirects_tab_404( $ctx );
	} elseif ( 'import' === $tab ) {
		goede_hosting_redirects_tab_import( $ctx );
	} else {
		goede_hosting_redirects_tab_list( $ctx );
	}
	// phpcs:enable
	echo '</div>';
}

/**
 * "3 dagen geleden" for a GMT datetime, or "nooit".
 *
 * @param string|null $gmt Datetime in GMT.
 * @return string
 */
function goede_hosting_redirects_when( $gmt ) {
	if ( empty( $gmt ) ) {
		return __( 'nooit', 'goede-hosting' );
	}
	$time = strtotime( $gmt . ' UTC' );
	/* translators: %s: time span, e.g. "3 dagen". */
	return $time ? sprintf( __( '%s geleden', 'goede-hosting' ), human_time_diff( $time ) ) : '';
}

/**
 * Search box.
 *
 * @param string $tab    Tab.
 * @param string $search Current search.
 */
function goede_hosting_redirects_search_box( $tab, $search ) {
	echo '<form method="get" style="margin:12px 0;text-align:right"><input type="hidden" name="page" value="goede-hosting-redirects"><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '"><input type="search" name="s" value="' . esc_attr( $search ) . '" aria-label="' . esc_attr__( 'Zoeken', 'goede-hosting' ) . '"> <button class="button">' . esc_html__( 'Zoeken', 'goede-hosting' ) . '</button></form>';
}

/**
 * Pagination links.
 *
 * @param string $tab      Tab.
 * @param int    $total    Rows.
 * @param int    $per_page Rows per page.
 * @param int    $paged    Current page.
 * @param string $search   Search.
 */
function goede_hosting_redirects_pagination( $tab, $total, $per_page, $paged, $search ) {
	$pages = (int) ceil( $total / $per_page );
	if ( $pages < 2 ) {
		return;
	}
	echo '<div class="tablenav"><div class="tablenav-pages">';
	echo paginate_links( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core function, escaped.
		array(
			'base'    => esc_url_raw( add_query_arg( 'paged', '%#%', goede_hosting_redirects_url( $tab, '' !== $search ? array( 's' => $search ) : array() ) ) ),
			'format'  => '',
			'current' => $paged,
			'total'   => $pages,
		)
	);
	echo '</div></div>';
}

/**
 * Redirects page, tab "Niet gevonden".
 *
 * @param array $ctx Table names, counts, paging and search.
 */
function goede_hosting_redirects_tab_404( $ctx ) {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view parameters.
	global $wpdb;
	$t        = $ctx['t'];
	$counts   = $ctx['counts'];
	$paged    = $ctx['paged'];
	$per_page = $ctx['per_page'];
	$search   = $ctx['search'];
	$like     = $ctx['like'];
	if ( empty( goede_hosting_seo_settings()['redirects']['log_404'] ) ) {
		echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Bijhouden staat uit (Goede Hosting > SEO).', 'goede-hosting' ) . '</p></div>';
	}
	$where = '' !== $search ? $wpdb->prepare( 'WHERE url LIKE %s', $like ) : '';
	$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['log']} {$where}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table, $where prepared.
	$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t['log']} {$where} ORDER BY (referrer <> '') DESC, hits DESC, last_seen DESC LIMIT %d OFFSET %d", $per_page, ( $paged - 1 ) * $per_page ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table, $where prepared.
	echo '<p>' . esc_html__( 'Adressen waar bezoekers of zoekmachines "niet gevonden" kregen, het vaakst bovenaan. Stuur ze met één klik door naar de juiste pagina. Er worden geen IP-adressen bewaard; na 90 dagen zonder bezoek verdwijnt een adres vanzelf.', 'goede-hosting' ) . '</p>';
	goede_hosting_redirects_search_box( '404', $search );
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="gh_404_delete">';
	wp_nonce_field( 'gh_404_delete' );
	echo '<table class="widefat striped"><thead><tr><td class="check-column"><input type="checkbox" onclick="this.closest(\'table\').querySelectorAll(\'tbody input\').forEach(c=>c.checked=this.checked)"></td><th>' . esc_html__( 'Adres', 'goede-hosting' ) . '</th><th>' . esc_html__( 'Aantal', 'goede-hosting' ) . '</th><th>' . esc_html__( 'Via', 'goede-hosting' ) . '</th><th>' . esc_html__( 'Laatst', 'goede-hosting' ) . '</th><th></th></tr></thead><tbody>';
	if ( ! $rows ) {
		echo '<tr><td colspan="6">' . esc_html__( 'Niets gevonden. Mooi zo.', 'goede-hosting' ) . '</td></tr>';
	}
	foreach ( $rows as $row ) {
		$fix = goede_hosting_redirects_url(
			'redirects',
			array(
				'source' => rawurlencode( $row->url ),
				'target' => rawurlencode( goede_hosting_redirect_suggest( $row->url ) ),
			)
		);
		printf(
			'<tr><th class="check-column"><input type="checkbox" name="ids[]" value="%1$d"></th><td><code>%2$s</code> <a href="%3$s" target="_blank" rel="noopener noreferrer" aria-label="%4$s"><span class="dashicons dashicons-external" aria-hidden="true"></span></a></td><td>%5$d</td><td>%6$s</td><td>%7$s</td><td><a class="button button-small" href="%8$s">%9$s</a></td></tr>',
			(int) $row->id,
			esc_html( $row->url ),
			esc_url( home_url( $row->url ) ),
			esc_attr__( 'Openen', 'goede-hosting' ),
			(int) $row->hits,
			esc_html( '' !== $row->referrer ? $row->referrer : '—' ),
			esc_html( goede_hosting_redirects_when( $row->last_seen ) ),
			esc_url( $fix ),
			esc_html__( 'Doorverwijzen', 'goede-hosting' )
		);
	}
	echo '</tbody></table><p>';
	submit_button( __( 'Selectie verwijderen', 'goede-hosting' ), 'secondary', 'submit', false );
	echo ' ';
	if ( $counts['404'] ) {
		echo '<a class="button-link-delete" style="margin-left:12px" href="' . esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'gh_404_delete', 'all' => 1 ), admin_url( 'admin-post.php' ) ), 'gh_404_delete' ) ) . '" onclick="return confirm(\'' . esc_js( __( 'Hele lijst leegmaken?', 'goede-hosting' ) ) . '\')">' . esc_html__( 'Lijst leegmaken', 'goede-hosting' ) . '</a>'; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
	}
	echo '</p></form>';
	goede_hosting_redirects_pagination( '404', $total, $per_page, $paged, $search );
	// phpcs:enable
}

/**
 * Redirects page, tab "Importeren en exporteren".
 *
 * @param array $ctx Table names, counts, paging and search.
 */
function goede_hosting_redirects_tab_import( $ctx ) {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view parameters.
	global $wpdb;
	$t        = $ctx['t'];
	$counts   = $ctx['counts'];
	$paged    = $ctx['paged'];
	$per_page = $ctx['per_page'];
	$search   = $ctx['search'];
	$like     = $ctx['like'];
	echo '<h2>' . esc_html__( 'Importeren', 'goede-hosting' ) . '</h2><p>' . esc_html__( 'Plak regels of kies een bestand. Herkend worden:', 'goede-hosting' ) . '</p><ul style="list-style:disc;margin-left:20px">';
	echo '<li>' . esc_html__( 'CSV: oud,nieuw[,code[,regex]] (ook met ; of tab)', 'goede-hosting' ) . '</li>';
	echo '<li>' . esc_html__( 'Apache (.htaccess): Redirect, RedirectPermanent, RedirectMatch, RewriteRule … [R=301]', 'goede-hosting' ) . '</li>';
	echo '<li>' . esc_html__( 'nginx: rewrite … permanent; en location = /oud { return 301 /nieuw; }', 'goede-hosting' ) . '</li></ul>';
	echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="gh_redirect_import">';
	wp_nonce_field( 'gh_redirect_import' );
	echo '<p><textarea name="text" rows="8" class="large-text code" placeholder="/oude-pagina,/nieuwe-pagina,301&#10;Redirect 301 /blog/oud /blog/nieuw"></textarea></p><p><input type="file" name="file" accept=".csv,.txt,.conf,.htaccess,text/csv,text/plain"></p>';
	submit_button( __( 'Importeren', 'goede-hosting' ) );
	echo '</form><p class="description">' . esc_html__( 'Een adres dat al een doorverwijzing heeft, krijgt de nieuwe. Uit Yoast of Rank Math importeren kan bij Goede Hosting > SEO-overzicht.', 'goede-hosting' ) . '</p>';
	echo '<h2>' . esc_html__( 'Exporteren', 'goede-hosting' ) . '</h2><p>';
	foreach ( array(
		'csv'    => __( 'CSV (Excel)', 'goede-hosting' ),
		'apache' => __( 'Apache (.htaccess)', 'goede-hosting' ),
		'nginx'  => __( 'nginx', 'goede-hosting' ),
	) as $format => $label ) {
		echo '<a class="button" href="' . esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'gh_redirect_export', 'format' => $format ), admin_url( 'admin-post.php' ) ), 'gh_redirect_export' ) ) . '">' . esc_html( $label ) . '</a> '; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
	}
	echo '</p><p class="description">' . esc_html__( 'In de server zetten is sneller dan via WordPress, maar dan tellen de bezoeken hier niet mee.', 'goede-hosting' ) . '</p>';
	// phpcs:enable
}

/**
 * Redirects page, tab "Doorverwijzingen".
 *
 * @param array $ctx Table names, counts, paging and search.
 */
function goede_hosting_redirects_tab_list( $ctx ) {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view parameters.
	global $wpdb;
	$t        = $ctx['t'];
	$counts   = $ctx['counts'];
	$paged    = $ctx['paged'];
	$per_page = $ctx['per_page'];
	$search   = $ctx['search'];
	$like     = $ctx['like'];
	$edit_id  = absint( $_GET['edit'] ?? 0 );
	$current  = $edit_id ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['redirects']} WHERE id = %d", $edit_id ) ) : null; // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
	$source   = isset( $_GET['source'] ) ? sanitize_text_field( wp_unslash( $_GET['source'] ) ) : ( $current ? $current->source : '' );
	$target   = isset( $_GET['target'] ) ? sanitize_text_field( wp_unslash( $_GET['target'] ) ) : ( $current ? $current->target : '' );
	$code     = $current ? (int) $current->code : 301;
	echo '<h2>' . esc_html( $current ? __( 'Doorverwijzing bewerken', 'goede-hosting' ) : __( 'Doorverwijzing toevoegen', 'goede-hosting' ) ) . '</h2>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="gh_redirect_save"><input type="hidden" name="id" value="' . esc_attr( (string) ( $current ? (int) $current->id : 0 ) ) . '">';
	wp_nonce_field( 'gh_redirect_save' );
	echo '<table class="form-table" role="presentation"><tbody>';
	printf( '<tr><th scope="row"><label for="gh-r-source">%1$s</label></th><td><input type="text" class="large-text code" id="gh-r-source" name="source" value="%2$s" placeholder="/oude-pagina/" required><p class="description">%3$s</p></td></tr>', esc_html__( 'Oud adres', 'goede-hosting' ), esc_attr( $source ), esc_html__( 'Het pad op deze site, of het hele adres. Hoofdletters en een / aan het eind maken niet uit.', 'goede-hosting' ) );
	printf( '<tr><th scope="row"><label for="gh-r-target">%1$s</label></th><td><input type="text" class="large-text code" id="gh-r-target" name="target" value="%2$s" placeholder="/nieuwe-pagina/"><p class="description">%3$s</p></td></tr>', esc_html__( 'Nieuw adres', 'goede-hosting' ), esc_attr( $target ), esc_html__( 'Een pad op deze site of een adres op een andere site. Leeg bij 410.', 'goede-hosting' ) );
	echo '<tr><th scope="row"><label for="gh-r-code">' . esc_html__( 'Soort', 'goede-hosting' ) . '</label></th><td><select id="gh-r-code" name="code">';
	foreach ( goede_hosting_redirect_codes() as $value => $label ) {
		echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( $code, $value, false ) . '>' . esc_html( $label ) . '</option>';
	}
	echo '</select></td></tr>';
	printf(
		'<tr><th scope="row">%1$s</th><td><label><input type="checkbox" name="regex" value="1"%2$s> %3$s</label><p class="description">%4$s</p></td></tr>',
		esc_html__( 'Patroon', 'goede-hosting' ),
		checked( $current && $current->regex, true, false ),
		esc_html__( 'Oud adres is een reguliere expressie', 'goede-hosting' ),
		esc_html__( 'Voor gevorderden. Voorbeeld: ^/blog/(.*)$ naar /nieuws/$1. Hoogstens 250 tekens.', 'goede-hosting' )
	);
	printf( '<tr><th scope="row"><label for="gh-r-note">%1$s</label></th><td><input type="text" class="regular-text" id="gh-r-note" name="note" value="%2$s"></td></tr>', esc_html__( 'Notitie', 'goede-hosting' ), esc_attr( $current ? $current->note : '' ) );
	echo '</tbody></table>';
	submit_button( $current ? __( 'Bijwerken', 'goede-hosting' ) : __( 'Toevoegen', 'goede-hosting' ), 'primary', 'submit', false );
	if ( $current || '' !== $source ) {
		echo ' <a class="button" href="' . esc_url( goede_hosting_redirects_url() ) . '">' . esc_html__( 'Annuleren', 'goede-hosting' ) . '</a>';
	}
	echo '</form><hr>';

	$where = '' !== $search ? $wpdb->prepare( 'WHERE source LIKE %s OR target LIKE %s OR note LIKE %s', $like, $like, $like ) : '';
	$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['redirects']} {$where}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table, $where prepared.
	$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t['redirects']} {$where} ORDER BY id DESC LIMIT %d OFFSET %d", $per_page, ( $paged - 1 ) * $per_page ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table, $where prepared.
	goede_hosting_redirects_search_box( 'redirects', $search );
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="gh_redirect_delete">';
	wp_nonce_field( 'gh_redirect_delete' );
	echo '<table class="widefat striped"><thead><tr><td class="check-column"><input type="checkbox" onclick="this.closest(\'table\').querySelectorAll(\'tbody input\').forEach(c=>c.checked=this.checked)"></td><th>' . esc_html__( 'Oud adres', 'goede-hosting' ) . '</th><th>' . esc_html__( 'Nieuw adres', 'goede-hosting' ) . '</th><th>' . esc_html__( 'Soort', 'goede-hosting' ) . '</th><th>' . esc_html__( 'Herkomst', 'goede-hosting' ) . '</th><th>' . esc_html__( 'Gebruikt', 'goede-hosting' ) . '</th><th></th></tr></thead><tbody>';
	if ( ! $rows ) {
		echo '<tr><td colspan="7">' . esc_html__( 'Nog geen doorverwijzingen. Verandert het adres van een pagina, dan komt er vanzelf een bij.', 'goede-hosting' ) . '</td></tr>';
	}
	foreach ( $rows as $row ) {
		printf(
			'<tr><th class="check-column"><input type="checkbox" name="ids[]" value="%1$d"></th><td><code>%2$s</code>%3$s%4$s</td><td>%5$s</td><td>%6$d</td><td>%7$s</td><td>%8$s</td><td><a href="%9$s">%10$s</a> | <a class="submitdelete" href="%11$s">%12$s</a></td></tr>',
			(int) $row->id,
			esc_html( $row->source ),
			$row->regex ? ' <span class="description">(' . esc_html__( 'patroon', 'goede-hosting' ) . ')</span>' : '',
			'' !== $row->note ? '<br><span class="description">' . esc_html( $row->note ) . '</span>' : '',
			'' !== $row->target ? '<code>' . esc_html( $row->target ) . '</code>' : '—',
			(int) $row->code,
			esc_html( $row->origin ),
			esc_html( (int) $row->hits . '× · ' . goede_hosting_redirects_when( $row->last_hit ) ),
			esc_url( goede_hosting_redirects_url( 'redirects', array( 'edit' => (int) $row->id ) ) ),
			esc_html__( 'Bewerken', 'goede-hosting' ),
			esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'gh_redirect_delete', 'ids[]' => (int) $row->id ), admin_url( 'admin-post.php' ) ), 'gh_redirect_delete' ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
			esc_html__( 'Verwijderen', 'goede-hosting' )
		);
	}
	echo '</tbody></table><p>';
	submit_button( __( 'Selectie verwijderen', 'goede-hosting' ), 'secondary', 'submit', false );
	echo '</p></form>';
	goede_hosting_redirects_pagination( 'redirects', $total, $per_page, $paged, $search );
	// phpcs:enable
}
