<?php
/**
 * SEO module: import from Yoast SEO and Rank Math (tab in SEO-overzicht).
 *
 * Reads the data those plugins leave in the database (also after they are
 * removed): SEO title and description (variables converted), keyphrases,
 * noindex/nofollow, canonical, social title, description and image, page type,
 * the same for categories and tags, and redirects (Yoast Premium, Rank Math).
 * By default only empty fields are filled; nothing of the other plugin is changed.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Converts Yoast (%%title%%) and Rank Math (%title%) variables to ours.
 *
 * @param string $text   Text.
 * @param string $source 'yoast' or 'rankmath'.
 * @return string
 */
function goede_hosting_seo_import_vars( $text, $source ) {
	$map  = array(
		'title'        => '{titel}',
		'term_title'   => '{titel}',
		'term'         => '{titel}',
		'category'     => '{titel}',
		'name'         => '{titel}',
		'sitename'     => '{sitenaam}',
		'sitedesc'     => '{slogan}',
		'sep'          => '{scheiding}',
		'excerpt'      => '{samenvatting}',
		'excerpt_only' => '{samenvatting}',
		'page'         => '{pagina}',
		'pagenumber'   => '{pagina}',
		'currentyear'  => '{jaar}',
		'searchphrase' => '{zoekterm}',
		'search_query' => '{zoekterm}',
	);
	$re   = 'yoast' === $source ? '/%%([a-z_]+)%%/i' : '/%([a-z_]+)%/i';
	$text = (string) preg_replace_callback(
		$re,
		function ( $m ) use ( $map ) {
			return $map[ strtolower( $m[1] ) ] ?? '';
		},
		(string) $text
	);
	return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
}

/**
 * A stored array from another plugin, without ever creating objects: post meta
 * of other plugins can be written by Authors (custom fields), so a serialized
 * string is only read as plain data.
 *
 * @param mixed $value Meta value.
 * @return array
 */
function goede_hosting_seo_import_array( $value ) {
	if ( is_array( $value ) ) {
		return $value;
	}
	if ( is_string( $value ) && is_serialized( $value ) ) {
		$data = @unserialize( trim( $value ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- no classes allowed; invalid data gives false.
		return is_array( $data ) ? $data : array();
	}
	return array();
}

/**
 * Yoast and Rank Math store patterns without the leading slash ("^blog/(.*)");
 * ours are matched against "/blog/…".
 *
 * @param string $pattern Pattern.
 * @return string
 */
function goede_hosting_seo_import_regex( $pattern ) {
	$pattern = (string) $pattern;
	if ( 0 === strpos( $pattern, '^' ) ) {
		return (string) preg_replace( '#^\^(?!/)#', '^/', $pattern );
	}
	return 0 === strpos( $pattern, '/' ) ? $pattern : '/' . $pattern;
}

/**
 * What can be imported: number of posts, terms and redirects per source.
 *
 * @return array<string, array{name: string, posts: int, terms: int, redirects: int}>
 */
function goede_hosting_seo_import_sources() {
	global $wpdb;
	$count       = function ( $keys ) use ( $wpdb ) {
		$in = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key IN ($in) AND meta_value <> ''", $keys ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above; admin.
	};
	$yoast_terms = get_option( 'wpseo_taxonomy_meta' );
	$yoast_terms = is_array( $yoast_terms ) ? array_sum( array_map( 'count', array_filter( $yoast_terms, 'is_array' ) ) ) : 0;
	$yoast_redir = get_option( 'wpseo-premium-redirects-base' );
	$rm_table    = $wpdb->prefix . 'rank_math_redirections';
	$rm_redir    = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $rm_table ) ) === $rm_table ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$rm_table} WHERE status = 'active'" ) : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from prefix; admin.
	$rm_terms    = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT term_id) FROM {$wpdb->termmeta} WHERE meta_key IN ('rank_math_title','rank_math_description') AND meta_value <> ''" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- admin count.
	return array(
		'yoast'    => array(
			'name'      => 'Yoast SEO',
			'posts'     => $count( array( '_yoast_wpseo_title', '_yoast_wpseo_metadesc', '_yoast_wpseo_focuskw', '_yoast_wpseo_meta-robots-noindex' ) ),
			'terms'     => (int) $yoast_terms,
			'redirects' => is_array( $yoast_redir ) ? count( $yoast_redir ) : 0,
		),
		'rankmath' => array(
			'name'      => 'Rank Math',
			'posts'     => $count( array( 'rank_math_title', 'rank_math_description', 'rank_math_focus_keyword', 'rank_math_robots' ) ),
			'terms'     => $rm_terms,
			'redirects' => $rm_redir,
		),
	);
}

/**
 * Sets a field when it is empty (or always, when overwriting).
 *
 * @param string $kind      'post' or 'term'.
 * @param int    $id        Object ID.
 * @param string $key       Our meta key.
 * @param mixed  $value     Value.
 * @param bool   $overwrite Overwrite existing values.
 * @param string $source    Source marker (import:yoast …), shown with the value.
 * @return bool Whether something was written.
 */
function goede_hosting_seo_import_set( $kind, $id, $key, $value, $overwrite, $source = '' ) {
	if ( '' === $value || null === $value || false === $value || 0 === $value ) {
		return false;
	}
	// A title that is just this site's own template would freeze a copy of the
	// automatic title: leave it empty (automatic) instead.
	$templates = goede_hosting_seo_settings()['titles'];
	if ( in_array( $key, array( '_gh_seo_title', '_gh_seo_og_title' ), true ) && in_array( trim( (string) $value ), array( $templates['single'], $templates['term'], '{titel}' ), true ) ) {
		return false;
	}
	$current = 'post' === $kind ? get_post_meta( $id, $key, true ) : get_term_meta( $id, $key, true );
	if ( ! $overwrite && '' !== (string) $current && '0' !== (string) $current ) {
		return false;
	}
	$clean = call_user_func( goede_hosting_seo_sanitizer( $key ), $value );
	if ( '' === $clean || false === $clean ) {
		return false;
	}
	if ( 'post' === $kind ) {
		update_post_meta( $id, $key, $clean );
	} else {
		update_term_meta( $id, $key, $clean );
	}
	if ( '' !== $source ) {
		goede_hosting_seo_set_source( $id, $key, $source, $kind );
	}
	return true;
}

/**
 * Runs an import.
 *
 * @param string $source    'yoast' or 'rankmath'.
 * @param bool   $overwrite Overwrite existing values.
 * @param bool   $redirects Import the redirects too (administrators).
 * @return array{posts: int, terms: int, redirects: int}
 */
function goede_hosting_seo_import_run( $source, $overwrite, $redirects = true ) {
	global $wpdb;
	$done   = array(
		'posts'     => 0,
		'terms'     => 0,
		'redirects' => 0,
	);
	$prefix = 'yoast' === $source ? '_yoast_wpseo_' : 'rank_math_';
	$ids    = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key LIKE %s LIMIT 20000", $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- admin import.
	foreach ( array_map( 'absint', $ids ) as $id ) {
		if ( ! in_array( get_post_type( $id ), goede_hosting_seo_post_types(), true ) || ! current_user_can( 'edit_post', $id ) ) {
			continue;
		}
		$values = goede_hosting_seo_import_post_values( $source, $id );
		// noindex, nofollow, canonical and page type are admin-only here; the other
		// plugin may have let the post's author set them (or the author typed them
		// as custom fields), so they only come along when that author could set them now.
		if ( ! goede_hosting_seo_user_can_advanced( (int) get_post_field( 'post_author', $id ) ) ) {
			foreach ( goede_hosting_seo_advanced_fields() as $advanced ) {
				unset( $values[ $advanced ] );
			}
		}
		$any = false;
		foreach ( $values as $key => $value ) {
			$any = goede_hosting_seo_import_set( 'post', $id, $key, $value, $overwrite, 'import:' . $source ) || $any;
		}
		if ( $any ) {
			++$done['posts'];
		}
	}

	$done['terms'] = goede_hosting_seo_import_terms( $source, $overwrite );

	// Redirects (only when asked: Doorverwijzingen is for administrators).
	$list = $redirects && function_exists( 'goede_hosting_redirect_save' ) ? goede_hosting_seo_import_redirect_list( $source ) : array();
	foreach ( $list as $r ) {
		if ( ! $overwrite && goede_hosting_redirect_find_source( $r['regex'] ? $r['source'] : goede_hosting_redirect_normalize( $r['source'] ), $r['regex'] ) ) {
			continue;
		}
		$r['code']   = 451 === $r['code'] || 410 === $r['code'] ? 410 : $r['code'];
		$r['origin'] = 'yoast' === $source ? 'yoast' : 'rankmath';
		if ( ! is_wp_error( goede_hosting_redirect_save( $r ) ) ) {
			++$done['redirects'];
		}
	}
	return $done;
}

/**
 * Handles the import form.
 */
function goede_hosting_seo_import_handle() {
	goede_hosting_seo_admin_guard( 'gh_seo_import', goede_hosting_seo_capability() );
	// phpcs:disable WordPress.Security.NonceVerification -- checked in goede_hosting_seo_admin_guard().
	$source = sanitize_key( wp_unslash( $_POST['source'] ?? '' ) );
	if ( in_array( $source, array( 'yoast', 'rankmath' ), true ) ) {
		$done = goede_hosting_seo_import_run( $source, ! empty( $_POST['overwrite'] ), current_user_can( 'manage_options' ) );
		goede_hosting_seo_flash(
			'overview',
			sprintf(
				/* translators: %s: list like "3 pagina's, 1 categorie/tag, 2 doorverwijzingen". */
				__( 'Geïmporteerd: %s.', 'goede-hosting' ),
				implode(
					', ',
					array(
						/* translators: %d: number of pages. */
						sprintf( _n( '%d pagina', '%d pagina\'s', $done['posts'], 'goede-hosting' ), $done['posts'] ),
						/* translators: %d: number of categories or tags. */
						sprintf( _n( '%d categorie/tag', '%d categorieën/tags', $done['terms'], 'goede-hosting' ), $done['terms'] ),
						/* translators: %d: number of redirects. */
						sprintf( _n( '%d doorverwijzing', '%d doorverwijzingen', $done['redirects'], 'goede-hosting' ), $done['redirects'] ),
					)
				)
			)
		);
	}
	wp_safe_redirect( admin_url( 'admin.php?page=goede-hosting-seo-overview&tab=import' ) );
	exit;
	// phpcs:enable
}
add_action( 'admin_post_gh_seo_import', 'goede_hosting_seo_import_handle' );

/**
 * The import tab.
 */
function goede_hosting_seo_import_tab() {
	$sources = goede_hosting_seo_import_sources();
	echo '<p>' . esc_html__( 'Kwam deze site van Yoast SEO of Rank Math? Dan staan hun titels, beschrijvingen en instellingen nog in de database, ook als die plugin al weg is. Haal ze hier over. Standaard worden alleen lege velden gevuld; de gegevens van de andere plugin blijven staan.', 'goede-hosting' ) . '</p>';
	echo '<table class="widefat striped" style="max-width:760px"><thead><tr><th>' . esc_html__( 'Bron', 'goede-hosting' ) . '</th><th>' . esc_html__( 'Pagina\'s', 'goede-hosting' ) . '</th><th>' . esc_html__( 'Categorieën/tags', 'goede-hosting' ) . '</th><th>' . esc_html__( 'Doorverwijzingen', 'goede-hosting' ) . '</th><th></th></tr></thead><tbody>';
	foreach ( $sources as $key => $source ) {
		$has = $source['posts'] + $source['terms'] + $source['redirects'] > 0;
		echo '<tr><td><strong>' . esc_html( $source['name'] ) . '</strong></td><td>' . (int) $source['posts'] . '</td><td>' . (int) $source['terms'] . '</td><td>' . (int) $source['redirects'] . '</td><td>';
		if ( $has ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="gh_seo_import"><input type="hidden" name="source" value="' . esc_attr( $key ) . '">';
			wp_nonce_field( 'gh_seo_import' );
			echo '<label style="margin-right:8px"><input type="checkbox" name="overwrite" value="1"> ' . esc_html__( 'Bestaande overschrijven', 'goede-hosting' ) . '</label>';
			submit_button( __( 'Importeren', 'goede-hosting' ), 'secondary', 'submit', false );
			echo '</form>';
		} else {
			echo '<span class="description">' . esc_html__( 'Niets gevonden', 'goede-hosting' ) . '</span>';
		}
		echo '</td></tr>';
	}
	echo '</tbody></table>';
	if ( ! current_user_can( 'manage_options' ) ) {
		echo '<p class="description">' . esc_html__( 'Doorverwijzingen, en noindex van categorieën en tags, neemt alleen een beheerder over.', 'goede-hosting' ) . '</p>';
	}
	echo '<p class="description">' . esc_html__( 'Variabelen worden omgezet (%%title%% en %title% worden {titel}, enzovoort). Algemene instellingen zoals het scheidingsteken stel je zelf in bij Goede Hosting > SEO.', 'goede-hosting' ) . '</p>';
}

/**
 * The values of one post in the other plugin, as our fields.
 *
 * @param string $source 'yoast' or 'rankmath'.
 * @param int    $id     Post ID.
 * @return array<string, mixed>
 */
function goede_hosting_seo_import_post_values( $source, $id ) {
	$get = function ( $key ) use ( $id ) {
		return (string) get_post_meta( $id, $key, true );
	};
	if ( 'yoast' === $source ) {
		$keyphrases = array( $get( '_yoast_wpseo_focuskw' ) );
		$more       = json_decode( $get( '_yoast_wpseo_focuskeywords' ), true );
		foreach ( is_array( $more ) ? $more : array() as $extra ) {
			$keyphrases[] = (string) ( $extra['keyword'] ?? '' );
		}
		$values = array(
			'_gh_seo_title'     => goede_hosting_seo_import_vars( $get( '_yoast_wpseo_title' ), 'yoast' ),
			'_gh_seo_desc'      => goede_hosting_seo_import_vars( $get( '_yoast_wpseo_metadesc' ), 'yoast' ),
			'_gh_seo_keyphrase' => implode( "\n", array_filter( array_map( 'trim', $keyphrases ) ) ),
			'_gh_seo_noindex'   => '1' === $get( '_yoast_wpseo_meta-robots-noindex' ),
			'_gh_seo_nofollow'  => '1' === $get( '_yoast_wpseo_meta-robots-nofollow' ),
			'_gh_seo_canonical' => $get( '_yoast_wpseo_canonical' ),
			'_gh_seo_og_title'  => goede_hosting_seo_import_vars( $get( '_yoast_wpseo_opengraph-title' ), 'yoast' ),
			'_gh_seo_og_desc'   => goede_hosting_seo_import_vars( $get( '_yoast_wpseo_opengraph-description' ), 'yoast' ),
			'_gh_seo_og_image'  => (int) $get( '_yoast_wpseo_opengraph-image-id' ),
			'_gh_seo_schema'    => $get( '_yoast_wpseo_schema_page_type' ),
		);
	} else {
		$robots = goede_hosting_seo_import_array( get_post_meta( $id, 'rank_math_robots', true ) );
		$values = array(
			'_gh_seo_title'     => goede_hosting_seo_import_vars( $get( 'rank_math_title' ), 'rankmath' ),
			'_gh_seo_desc'      => goede_hosting_seo_import_vars( $get( 'rank_math_description' ), 'rankmath' ),
			'_gh_seo_keyphrase' => implode( "\n", array_filter( array_map( 'trim', explode( ',', $get( 'rank_math_focus_keyword' ) ) ) ) ),
			'_gh_seo_noindex'   => in_array( 'noindex', $robots, true ),
			'_gh_seo_nofollow'  => in_array( 'nofollow', $robots, true ),
			'_gh_seo_canonical' => $get( 'rank_math_canonical_url' ),
			'_gh_seo_og_title'  => goede_hosting_seo_import_vars( $get( 'rank_math_facebook_title' ), 'rankmath' ),
			'_gh_seo_og_desc'   => goede_hosting_seo_import_vars( $get( 'rank_math_facebook_description' ), 'rankmath' ),
			'_gh_seo_og_image'  => (int) $get( 'rank_math_facebook_image_id' ),
		);
	}
	return $values;
}

/**
 * Imports the SEO fields of categories and tags.
 *
 * @param string $source    'yoast' or 'rankmath'.
 * @param bool   $overwrite Overwrite existing values.
 * @return int Number of terms changed.
 */
function goede_hosting_seo_import_terms( $source, $overwrite ) {
	global $wpdb;
	$done = array( 'terms' => 0 );
	// noindex is an advanced field (as on the term screen): only who may set it there.
	$advanced = goede_hosting_seo_can_advanced();
	if ( 'yoast' === $source ) {
		$meta = get_option( 'wpseo_taxonomy_meta' );
		foreach ( is_array( $meta ) ? $meta : array() as $taxonomy => $terms ) {
			if ( ! is_array( $terms ) || ! in_array( $taxonomy, goede_hosting_seo_taxonomies(), true ) ) {
				continue;
			}
			foreach ( $terms as $term_id => $data ) {
				if ( ! is_array( $data ) || ! get_term( (int) $term_id, $taxonomy ) || ! current_user_can( 'edit_term', (int) $term_id ) ) {
					continue;
				}
				$any = goede_hosting_seo_import_set( 'term', (int) $term_id, '_gh_seo_title', goede_hosting_seo_import_vars( (string) ( $data['wpseo_title'] ?? '' ), 'yoast' ), $overwrite, 'import:' . $source );
				$any = goede_hosting_seo_import_set( 'term', (int) $term_id, '_gh_seo_desc', goede_hosting_seo_import_vars( (string) ( $data['wpseo_desc'] ?? '' ), 'yoast' ), $overwrite, 'import:' . $source ) || $any;
				if ( $advanced && 'noindex' === ( $data['wpseo_noindex'] ?? '' ) ) {
					$any = goede_hosting_seo_import_set( 'term', (int) $term_id, '_gh_seo_noindex', '1', $overwrite, 'import:' . $source ) || $any;
				}
				if ( $any ) {
					++$done['terms'];
				}
			}
		}
	} else {
		$term_ids = $wpdb->get_col( "SELECT DISTINCT term_id FROM {$wpdb->termmeta} WHERE meta_key LIKE 'rank\\_math\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- admin import.
		foreach ( array_map( 'absint', $term_ids ) as $term_id ) {
			$term = get_term( $term_id );
			if ( ! $term instanceof WP_Term || ! in_array( $term->taxonomy, goede_hosting_seo_taxonomies(), true ) || ! current_user_can( 'edit_term', $term_id ) ) {
				continue;
			}
			$robots = goede_hosting_seo_import_array( get_term_meta( $term_id, 'rank_math_robots', true ) );
			$any    = goede_hosting_seo_import_set( 'term', $term_id, '_gh_seo_title', goede_hosting_seo_import_vars( (string) get_term_meta( $term_id, 'rank_math_title', true ), 'rankmath' ), $overwrite, 'import:' . $source );
			$any    = goede_hosting_seo_import_set( 'term', $term_id, '_gh_seo_desc', goede_hosting_seo_import_vars( (string) get_term_meta( $term_id, 'rank_math_description', true ), 'rankmath' ), $overwrite, 'import:' . $source ) || $any;
			if ( $advanced && is_array( $robots ) && in_array( 'noindex', $robots, true ) ) {
				$any = goede_hosting_seo_import_set( 'term', $term_id, '_gh_seo_noindex', '1', $overwrite, 'import:' . $source ) || $any;
			}
			if ( $any ) {
				++$done['terms'];
			}
		}
	}
	return $done['terms'];
}

/**
 * The redirects of the other plugin, in our shape.
 *
 * @param string $source 'yoast' or 'rankmath'.
 * @return array<int, array{source: string, target: string, code: int, regex: bool}>
 */
function goede_hosting_seo_import_redirect_list( $source ) {
	global $wpdb;
	$redirects = array();
	if ( 'yoast' === $source ) {
		$stored = get_option( 'wpseo-premium-redirects-base' );
		foreach ( is_array( $stored ) ? $stored : array() as $r ) {
			$regex       = 'regex' === ( $r['format'] ?? '' );
			$origin      = (string) ( $r['origin'] ?? '' );
			$redirects[] = array(
				'source' => $regex ? goede_hosting_seo_import_regex( $origin ) : '/' . ltrim( $origin, '/' ),
				'target' => (string) ( $r['url'] ?? '' ),
				'code'   => (int) ( $r['type'] ?? 301 ),
				'regex'  => $regex,
			);
		}
	} else {
		$table = $wpdb->prefix . 'rank_math_redirections';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- admin import.
			$rows = (array) $wpdb->get_results( "SELECT sources, url_to, header_code FROM {$table} WHERE status = 'active' LIMIT 5000", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from prefix.
			foreach ( $rows as $row ) {
				$sources = goede_hosting_seo_import_array( $row['sources'] );
				foreach ( is_array( $sources ) ? $sources : array() as $s ) {
					$pattern     = (string) ( $s['pattern'] ?? '' );
					$compare     = (string) ( $s['comparison'] ?? 'exact' );
					$regex       = 'exact' !== $compare;
					$quoted      = preg_quote( ltrim( $pattern, '/' ), '~' );
					$source      = array(
						'exact'    => '/' . ltrim( $pattern, '/' ),
						'regex'    => goede_hosting_seo_import_regex( $pattern ),
						'start'    => '^/' . $quoted,
						'end'      => $quoted . '$',
						'contains' => $quoted,
					)[ $compare ] ?? '/' . ltrim( $pattern, '/' );
					$redirects[] = array(
						'source' => $source,
						'target' => (string) $row['url_to'],
						'code'   => (int) $row['header_code'],
						'regex'  => $regex,
					);
				}
			}
		}
	}
	return $redirects;
}
