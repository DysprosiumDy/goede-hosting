<?php
/**
 * SEO module: links between pages: how many published pages (and the header, footer and menus) link to a page. Always loaded: the caches are cleared on every save, also from the block editor.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * The ways a link to a path can end in stored content: href="…/x/", "url":"/x".
 *
 * @param string $path Path without trailing slash.
 * @return string[]
 */
function goede_hosting_seo_link_endings( $path ) {
	return array( $path . '/"', $path . '"', $path . "/'", $path . "'", $path . '/#', $path . '#', $path . '/?', $path . '?' );
}

/**
 * Number of published pages whose content links to this post (by its path; also
 * finds links in block settings such as button URLs).
 *
 * @param WP_Post $post Post.
 * @return int|null Null when it can't be counted (front page, not published).
 */
function goede_hosting_seo_incoming_links( $post ) {
	if ( 'publish' !== $post->post_status || (int) get_option( 'page_on_front' ) === $post->ID ) {
		return null;
	}
	$path = untrailingslashit( (string) wp_make_link_relative( get_permalink( $post ) ) );
	if ( '' === $path || '/' === $path ) {
		return null;
	}
	global $wpdb;
	$types = goede_hosting_seo_post_types();
	$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
	$likes = array();
	// The address must end right there (a quote after it, with or without slash):
	// a link to /diensten/seo/ is not a link to /diensten/.
	foreach ( goede_hosting_seo_link_endings( $path ) as $needle ) {
		$likes[] = '%' . $wpdb->esc_like( $needle ) . '%';
	}
	$or = implode( ' OR ', array_fill( 0, count( $likes ), 'post_content LIKE %s' ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders built above; read only.
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND ID <> %d AND post_type IN ($in) AND ( $or )", array_merge( array( $post->ID ), $types, $likes ) ) );
}

/**
 * Paths linked from the header, footer and menus (cached; cleared when one changes).
 *
 * @return array<string, true> Normalised paths.
 */
function goede_hosting_seo_site_links() {
	$links = get_transient( 'goede_hosting_seo_site_links' );
	if ( is_array( $links ) ) {
		return $links;
	}
	$html  = goede_hosting_seo_site_chrome_html();
	$links = array();
	if ( preg_match_all( '#(?:href=["\']|"url":")([^"\']+)#i', $html, $m ) ) {
		foreach ( $m[1] as $url ) {
			$url = str_replace( '\\/', '/', $url );
			if ( '' === $url || '#' === $url[0] || preg_match( '/^(mailto|tel|javascript):/i', $url ) ) {
				continue; // An anchor on the same page, mail or phone: not a link to a page.
			}
			$path = goede_hosting_redirect_normalize( strtok( $url, '#' ) );
			if ( '' !== $path && ! goede_hosting_seo_is_external( $path ) ) {
				$links[ strtok( $path, '?' ) ] = true;
			}
		}
	}
	set_transient( 'goede_hosting_seo_site_links', $links, 12 * HOUR_IN_SECONDS );
	return $links;
}

/**
 * Social profile links in the header and footer (Facebook, Instagram, LinkedIn …),
 * the automatic value of the "Profielen" setting. Cached like the menu links.
 *
 * @return string[]
 */
function goede_hosting_seo_site_profiles() {
	$found = get_transient( 'goede_hosting_seo_site_profiles' );
	if ( is_array( $found ) ) {
		return $found;
	}
	$found = array();
	$html  = goede_hosting_seo_site_chrome_html();
	$hosts = '(?:facebook\.com|instagram\.com|linkedin\.com|x\.com|twitter\.com|youtube\.com|tiktok\.com|pinterest\.[a-z.]+|threads\.net|mastodon\.[a-z.]+|g\.page|maps\.app\.goo\.gl|share\.google|maps\.google\.[a-z.]+|google\.[a-z.]+/maps)';
	if ( preg_match_all( '#(?:href=["\']|"url":")(https://(?:[a-z0-9-]+\.)?' . $hosts . '/[^"\'\s<>]*)#i', $html, $m ) ) {
		foreach ( $m[1] as $url ) {
			$url = esc_url_raw( str_replace( '\\/', '/', $url ) );
			if ( '' !== $url && ! preg_match( '#/(sharer|share|intent)[/.?]#i', $url ) ) {
				$found[] = untrailingslashit( $url );
			}
		}
	}
	$found = array_values( array_unique( $found ) );
	set_transient( 'goede_hosting_seo_site_profiles', $found, 12 * HOUR_IN_SECONDS );
	return $found;
}

/**
 * The rendered header and footer (block themes) plus the menu item URLs.
 *
 * @return string
 */
function goede_hosting_seo_site_chrome_html() {
	$html = '';
	if ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) {
		foreach ( array( 'header', 'footer' ) as $part ) {
			$template = get_block_template( get_stylesheet() . '//' . $part, 'wp_template_part' );
			if ( $template && '' !== (string) $template->content ) {
				$html .= do_blocks( (string) $template->content ) . (string) $template->content;
			}
		}
	}
	foreach ( wp_get_nav_menus() as $menu ) {
		foreach ( (array) wp_get_nav_menu_items( $menu ) as $item ) {
			$html .= ' href="' . esc_url( (string) $item->url ) . '"';
		}
	}
	return $html;
}

/**
 * Clears the cached menu links when a template part, navigation or menu changes.
 *
 * @param int $post_id Post ID.
 */
function goede_hosting_seo_site_links_flush( $post_id = 0 ) {
	// Any saved, trashed or deleted post can change who links where (also saves
	// through the REST API, i.e. the block editor).
	delete_transient( 'goede_hosting_seo_incoming' );
	if ( ! $post_id || in_array( get_post_type( $post_id ), array( 'wp_template_part', 'wp_navigation', 'wp_template', 'nav_menu_item' ), true ) ) {
		delete_transient( 'goede_hosting_seo_site_links' );
		delete_transient( 'goede_hosting_seo_site_profiles' );
	}
}
add_action( 'save_post', 'goede_hosting_seo_site_links_flush' );
add_action( 'trashed_post', 'goede_hosting_seo_site_links_flush' );
add_action( 'deleted_post', 'goede_hosting_seo_site_links_flush' );
add_action( 'wp_update_nav_menu', 'goede_hosting_seo_site_links_flush', 10, 0 );
add_action( 'switch_theme', 'goede_hosting_seo_site_links_flush', 10, 0 );
add_action( 'customize_save_after', 'goede_hosting_seo_site_links_flush', 10, 0 );

/**
 * Whether the header, footer or a menu links to this post.
 *
 * @param WP_Post $post Post.
 * @return bool
 */
function goede_hosting_seo_in_menu( $post ) {
	if ( 'publish' !== $post->post_status ) {
		return false;
	}
	$path = goede_hosting_redirect_normalize( (string) get_permalink( $post ) );
	return isset( goede_hosting_seo_site_links()[ $path ] );
}

/**
 * Incoming links for all published pages, counted in one pass (cached an hour,
 * cleared when anything is saved).
 *
 * @return array<int, int> Post ID => number of other published pages that link to it.
 */
function goede_hosting_seo_incoming_map() {
	$map = get_transient( 'goede_hosting_seo_incoming' );
	if ( is_array( $map ) ) {
		return $map;
	}
	global $wpdb;
	$types = goede_hosting_seo_post_types();
	$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above; read only, admin.
	$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_content FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($in) LIMIT 2000", $types ) );
	$front = (int) get_option( 'page_on_front' );
	$map   = array();
	foreach ( $rows as $row ) {
		if ( (int) $row->ID === $front ) {
			continue;
		}
		$path = untrailingslashit( (string) wp_make_link_relative( get_permalink( (int) $row->ID ) ) );
		if ( '' === $path || '/' === $path ) {
			continue;
		}
		$count   = 0;
		$endings = goede_hosting_seo_link_endings( $path );
		foreach ( $rows as $other ) {
			if ( $other->ID === $row->ID ) {
				continue;
			}
			foreach ( $endings as $needle ) {
				if ( false !== strpos( $other->post_content, $needle ) ) {
					++$count;
					break;
				}
			}
		}
		$map[ (int) $row->ID ] = $count;
	}
	set_transient( 'goede_hosting_seo_incoming', $map, HOUR_IN_SECONDS );
	return $map;
}

/**
 * Internal links in HTML that lead nowhere useful: through a redirect, to a page
 * in the trash or not published, or to an address that gave "not found".
 *
 * @param string $html    Rendered HTML.
 * @param int    $exclude The post itself (links to itself are fine).
 * @return array<int, array{url: string, kind: string, target: string}>
 */
function goede_hosting_seo_broken_links( $html, $exclude = 0 ) {
	if ( ! preg_match_all( '/<a\b[^>]*\bhref=["\']([^"\']+)["\']/i', (string) $html, $m ) ) {
		return array();
	}
	$found = array();
	$seen  = array();
	foreach ( $m[1] as $href ) {
		$href = html_entity_decode( $href, ENT_QUOTES, 'UTF-8' );
		if ( '' === $href || '#' === $href[0] || preg_match( '/^(mailto|tel|javascript|data):/i', $href ) ) {
			continue;
		}
		if ( goede_hosting_seo_is_external( $href ) && 0 !== stripos( $href, home_url() ) ) {
			continue; // Another site.
		}
		$path = strtok( goede_hosting_redirect_normalize( $href ), '#' );
		if ( '' === $path || '/' === $path || isset( $seen[ $path ] ) || preg_match( '#^/(wp-admin|wp-content|wp-includes|wp-json)(/|$)|\.[a-z0-9]{2,5}$#i', strtok( $path, '?' ) ) ) {
			continue; // Home, files and WordPress itself.
		}
		$seen[ $path ] = true;
		$url           = home_url( $path );
		$rule          = function_exists( 'goede_hosting_redirect_match' ) ? goede_hosting_redirect_match( strtok( $path, '?' ), (string) wp_parse_url( $path, PHP_URL_QUERY ) ) : null;
		if ( $rule ) {
			$found[] = array(
				'url'    => $path,
				'kind'   => 410 === (int) $rule['code'] ? 'gone' : 'redirect',
				'target' => (string) $rule['url'],
			);
			continue;
		}
		$id = (int) url_to_postid( $url );
		if ( $id ) {
			$status = get_post_status( $id );
			if ( $id !== (int) $exclude && 'publish' !== $status ) {
				$found[] = array(
					'url'    => $path,
					'kind'   => 'trash' === $status ? 'trash' : 'unpublished',
					'target' => '',
				);
			}
			continue;
		}
		if ( function_exists( 'goede_hosting_redirect_tables' ) ) {
			global $wpdb;
			$t = goede_hosting_redirect_tables();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
			if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t['log']} WHERE url_hash = %s", md5( strtolower( $path ) ) ) ) ) {
				$found[] = array(
					'url'    => $path,
					'kind'   => 'missing',
					'target' => '',
				);
			}
		}
	}
	return array_slice( $found, 0, 50 );
}

/**
 * Remembers the broken links of a published post when it is saved (for the overview).
 *
 * @param int     $post_id Post ID.
 * @param WP_Post $post    Post.
 */
function goede_hosting_seo_check_links_on_save( $post_id, $post ) {
	if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || 'publish' !== $post->post_status || ! in_array( $post->post_type, goede_hosting_seo_post_types(), true ) ) {
		return;
	}
	$broken = goede_hosting_seo_broken_links( goede_hosting_seo_render( $post ), $post_id );
	if ( $broken ) {
		update_post_meta( $post_id, '_gh_seo_broken', $broken );
	} else {
		delete_post_meta( $post_id, '_gh_seo_broken' );
	}
}
add_action( 'save_post', 'goede_hosting_seo_check_links_on_save', 30, 2 );

/**
 * Profile links (one per line), only real https/http URLs.
 *
 * @param string $text    Lines.
 * @param array  $invalid Gets the lines that are not a URL.
 * @return string[]
 */
function goede_hosting_seo_same_as( $text, &$invalid = array() ) {
	$out     = array();
	$invalid = array();
	foreach ( preg_split( '/\R/', (string) $text ) as $line ) {
		$line = trim( $line );
		if ( '' === $line ) {
			continue;
		}
		$url = preg_match( '#^https?://\S+$#i', $line ) ? esc_url_raw( $line, array( 'https', 'http' ) ) : '';
		if ( '' === $url || ! wp_http_validate_url( $url ) ) {
			$invalid[] = $line;
			continue;
		}
		$out[] = $url;
	}
	return array_values( array_unique( $out ) );
}

/**
 * Profile links: typed in the settings, else the social links in the header and footer.
 *
 * @return string[]
 */
function goede_hosting_seo_profiles() {
	$own = goede_hosting_seo_same_as( goede_hosting_seo_settings()['schema']['same_as'] );
	return $own ? $own : goede_hosting_seo_site_profiles();
}

/**
 * Whether a URL is a Google Maps / Google Bedrijfsprofiel link.
 *
 * @param string $url URL.
 * @return bool
 */
function goede_hosting_seo_is_map_url( $url ) {
	return (bool) preg_match( '#^https://(?:g\.page/|maps\.app\.goo\.gl/|share\.google/|maps\.google\.[a-z.]+/|(?:www\.)?google\.[a-z.]+/maps[/?])#i', (string) $url );
}

/**
 * The map link of the business (schema hasMap): typed in the settings, else the
 * first Google Maps / Bedrijfsprofiel link among the profiles.
 *
 * @param bool $auto_only Only the automatic one (for the settings screen).
 * @return string
 */
function goede_hosting_seo_map_url( $auto_only = false ) {
	$own = (string) goede_hosting_seo_settings()['schema']['map'];
	if ( '' !== $own && ! $auto_only ) {
		return $own;
	}
	foreach ( goede_hosting_seo_profiles() as $url ) {
		if ( goede_hosting_seo_is_map_url( $url ) ) {
			return $url;
		}
	}
	return '';
}

/**
 * The X account: typed in the settings, else from an x.com / twitter.com profile link.
 *
 * @return string Handle without @, or ''.
 */
function goede_hosting_seo_twitter_handle() {
	$own = ltrim( trim( (string) goede_hosting_seo_settings()['twitter'] ), '@' );
	if ( '' !== $own ) {
		return $own;
	}
	foreach ( goede_hosting_seo_profiles() as $url ) {
		if ( preg_match( '#^https?://(?:www\.)?(?:x|twitter)\.com/([A-Za-z0-9_]{1,15})/?$#i', $url, $m ) && ! in_array( strtolower( $m[1] ), array( 'share', 'intent', 'home', 'i' ), true ) ) {
			return $m[1];
		}
	}
	return '';
}
