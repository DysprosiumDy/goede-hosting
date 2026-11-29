<?php
/**
 * SEO module: server side of the content analysis in the editor.
 *
 * The checks themselves run in the browser (assets/js/seo-analysis.js), on the
 * page as it will look: many blocks only make their HTML on the server, so the
 * editor sends the unsaved content here and gets back
 *  - the rendered HTML (as the_content makes it),
 *  - other pages that already use the same main keyphrase,
 *  - the automatic description of the unsaved content,
 *  - whether the theme's template already prints an H1 (the title),
 *  - how many published pages link to this one, and whether the menu or footer does,
 *  - pages worth linking to (not linked yet).
 * Only for users who may edit the post; nothing is saved.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers the REST route.
 */
function goede_hosting_seo_analysis_routes() {
	register_rest_route(
		'goede-hosting/v1',
		'/seo/analyse',
		array(
			'methods'             => 'POST',
			'callback'            => 'goede_hosting_seo_analysis_rest',
			'permission_callback' => function ( WP_REST_Request $request ) {
				$id = (int) $request->get_param( 'id' );
				return $id > 0 && current_user_can( 'edit_post', $id );
			},
			'args'                => array(
				'id'        => array(
					'type'     => 'integer',
					'required' => true,
				),
				'content'   => array(
					'type'    => 'string',
					'default' => '',
				),
				'keyphrase' => array(
					'type'    => 'string',
					'default' => '',
				),
				'excerpt'   => array(
					'type'    => 'string',
					'default' => '',
				),
			),
		)
	);
}
add_action( 'rest_api_init', 'goede_hosting_seo_analysis_routes' );

/**
 * The analysis data.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function goede_hosting_seo_analysis_rest( WP_REST_Request $request ) {
	$post = get_post( (int) $request->get_param( 'id' ) );
	if ( ! $post ) {
		return new WP_Error( 'not_found', __( 'Niet gevonden.', 'goede-hosting' ), array( 'status' => 404 ) );
	}
	$content = (string) $request->get_param( 'content' );
	if ( strlen( $content ) > 2 * MB_IN_BYTES ) {
		return new WP_Error( 'too_big', __( 'Te veel inhoud om te controleren.', 'goede-hosting' ), array( 'status' => 413 ) );
	}
	$keyphrase = trim( (string) strtok( sanitize_textarea_field( (string) $request->get_param( 'keyphrase' ) ), "\n" ) );

	// Render as on the site: the post is "current" for blocks that use it.
	$previous        = $GLOBALS['post'] ?? null;
	$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restored below.
	setup_postdata( $post );
	$html            = (string) apply_filters( 'the_content', $content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
	$GLOBALS['post'] = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restore.
	wp_reset_postdata();
	$html = (string) preg_replace( '#<(script|style|template|noscript)\b[^>]*>.*?</\1>#is', '', $html );

	return rest_ensure_response(
		array(
			'html'        => mb_substr( $html, 0, 600000 ),
			'auto'        => goede_hosting_seo_auto_from_html( $html, sanitize_textarea_field( (string) $request->get_param( 'excerpt' ) ) ),
			'templateH1'  => goede_hosting_seo_template_has_h1( $post ),
			'menu'        => goede_hosting_seo_in_menu( $post ),
			'used'        => '' !== $keyphrase ? goede_hosting_seo_keyphrase_used( $keyphrase, $post->ID ) : array(),
			'incoming'    => goede_hosting_seo_incoming_links( $post ),
			'suggestions' => goede_hosting_seo_link_suggestions( $post, '' !== $keyphrase ? $keyphrase : get_the_title( $post ), $html ),
		)
	);
}

/**
 * Other published pages with the same main keyphrase.
 *
 * @param string $keyphrase Keyphrase.
 * @param int    $exclude   Post ID to leave out.
 * @return array<int, array{title: string, url: string}>
 */
function goede_hosting_seo_keyphrase_used( $keyphrase, $exclude ) {
	$found = array();
	$posts = get_posts(
		array(
			'post_type'      => goede_hosting_seo_post_types(),
			'post_status'    => 'publish',
			'posts_per_page' => 20,
			'post__not_in'   => array( (int) $exclude ),
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- small, editor only.
				array(
					'key'     => '_gh_seo_keyphrase',
					'value'   => $keyphrase,
					'compare' => 'LIKE',
				),
			),
		)
	);
	foreach ( $posts as $other ) {
		$main = trim( (string) strtok( (string) get_post_meta( $other->ID, '_gh_seo_keyphrase', true ), "\n" ) );
		if ( 0 === strcasecmp( $main, $keyphrase ) ) {
			$found[] = array(
				'title' => wp_specialchars_decode( get_the_title( $other ), ENT_QUOTES ),
				'url'   => current_user_can( 'edit_post', $other->ID ) ? (string) get_edit_post_link( $other->ID, 'raw' ) : (string) get_permalink( $other ),
			);
		}
	}
	return array_slice( $found, 0, 5 );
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
 * The ways a link to a path can end in stored content: href="…/x/", "url":"/x".
 *
 * @param string $path Path without trailing slash.
 * @return string[]
 */
function goede_hosting_seo_link_endings( $path ) {
	return array( $path . '/"', $path . '"', $path . "/'", $path . "'", $path . '/#', $path . '#', $path . '/?', $path . '?' );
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
	$links = array();
	if ( preg_match_all( '#(?:href=["\']|"url":")([^"\']+)#i', $html, $m ) ) {
		foreach ( $m[1] as $url ) {
			$url  = str_replace( '\\/', '/', $url );
			$path = goede_hosting_redirect_normalize( strtok( $url, '#' ) );
			if ( '' !== $path && ! preg_match( '#^(https?:)?//#i', $path ) ) {
				$links[ strtok( $path, '?' ) ] = true;
			}
		}
	}
	set_transient( 'goede_hosting_seo_site_links', $links, 12 * HOUR_IN_SECONDS );
	return $links;
}

/**
 * Clears the cached menu links when a template part, navigation or menu changes.
 *
 * @param int $post_id Post ID.
 */
function goede_hosting_seo_site_links_flush( $post_id = 0 ) {
	if ( ! $post_id || in_array( get_post_type( $post_id ), array( 'wp_template_part', 'wp_navigation', 'wp_template', 'nav_menu_item' ), true ) ) {
		delete_transient( 'goede_hosting_seo_site_links' );
	}
}
add_action( 'save_post', 'goede_hosting_seo_site_links_flush' );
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
 * Whether the template of this post already prints an H1 (for instance the
 * title), so a H1 in the content would be a second one.
 *
 * @param WP_Post $post Post.
 * @return bool|null Null when unknown (classic theme).
 */
function goede_hosting_seo_template_has_h1( $post ) {
	if ( ! function_exists( 'wp_is_block_theme' ) || ! wp_is_block_theme() ) {
		return null;
	}
	$slugs = array_filter( array( get_page_template_slug( $post ), $post->post_type . '-' . $post->post_name, 'page' === $post->post_type ? 'page' : 'single', 'singular', 'index' ) );
	foreach ( $slugs as $slug ) {
		$template = get_block_template( get_stylesheet() . '//' . $slug, 'wp_template' );
		if ( $template && '' !== (string) $template->content ) {
			$content = (string) $template->content;
			return (bool) preg_match( '#<!-- wp:post-title\s+\{[^}]*"level":1\b|<h1\b#i', $content );
		}
	}
	return null;
}

/**
 * Published pages about the same subject that this content doesn't link to yet.
 *
 * @param WP_Post $post  Post.
 * @param string  $query Keyphrase or title.
 * @param string  $html  Rendered content (to leave out pages already linked).
 * @return array<int, array{title: string, url: string, path: string}>
 */
function goede_hosting_seo_link_suggestions( $post, $query, $html ) {
	$query = trim( wp_strip_all_tags( (string) $query ) );
	if ( '' === $query ) {
		return array();
	}
	$linked = array();
	if ( preg_match_all( '/href=["\']([^"\']+)["\']/i', $html, $m ) ) {
		foreach ( $m[1] as $href ) {
			$linked[] = untrailingslashit( (string) wp_make_link_relative( $href ) );
		}
	}
	$base  = array(
		'post_type'      => goede_hosting_seo_post_types(),
		'post_status'    => 'publish',
		'posts_per_page' => 10,
		'post__not_in'   => array( $post->ID ),
		'has_password'   => false,
	);
	$posts = get_posts( array_merge( $base, array( 's' => $query ) ) );
	if ( count( $posts ) < 3 ) {
		// Fewer hits: search for the longest words separately.
		$words = array_filter( preg_split( '/\s+/u', mb_strtolower( $query ) ), fn( $w ) => mb_strlen( $w ) > 4 );
		foreach ( array_slice( $words, 0, 3 ) as $word ) {
			$posts = array_merge( $posts, get_posts( array_merge( $base, array( 's' => $word ) ) ) );
		}
	}
	$out  = array();
	$seen = array();
	foreach ( $posts as $other ) {
		$path = untrailingslashit( (string) wp_make_link_relative( get_permalink( $other ) ) );
		if ( isset( $seen[ $other->ID ] ) || in_array( $path, $linked, true ) || ! empty( get_post_meta( $other->ID, '_gh_seo_noindex', true ) ) ) {
			continue;
		}
		$seen[ $other->ID ] = true;
		$out[]              = array(
			'title' => wp_specialchars_decode( get_the_title( $other ), ENT_QUOTES ),
			'url'   => (string) get_permalink( $other ),
			'path'  => '' !== $path ? $path . '/' : '/',
		);
		if ( count( $out ) >= 5 ) {
			break;
		}
	}
	return $out;
}
