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
				'title'     => array(
					'type'    => 'string',
					'default' => '',
				),
				'slug'      => array(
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
	$key   = 'gh_seo_analyse_' . get_current_user_id();
	$count = (int) get_transient( $key );
	if ( $count >= 60 ) {
		return new WP_Error( 'too_many', __( 'Even geduld: te veel controles achter elkaar.', 'goede-hosting' ), array( 'status' => 429 ) );
	}
	set_transient( $key, $count + 1, MINUTE_IN_SECONDS );
	$content = (string) $request->get_param( 'content' );
	if ( strlen( $content ) > 2 * MB_IN_BYTES ) {
		return new WP_Error( 'too_big', __( 'Te veel inhoud om te controleren.', 'goede-hosting' ), array( 'status' => 413 ) );
	}
	$keyphrase = trim( (string) strtok( sanitize_textarea_field( (string) $request->get_param( 'keyphrase' ) ), "\n" ) );
	if ( '' === $keyphrase ) {
		$keyphrase = goede_hosting_seo_auto_keyphrase( $post, '' !== (string) $request->get_param( 'title' ) ? (string) $request->get_param( 'title' ) : null );
	}

	// Render as on the site (unsaved content), the post being the current one.
	$html = goede_hosting_seo_render( $post, $content );

	return rest_ensure_response(
		array(
			'html'          => mb_substr( $html, 0, 600000 ),
			'auto'          => goede_hosting_seo_auto_from_html( $html, sanitize_textarea_field( (string) $request->get_param( 'excerpt' ) ) ),
			'templateH1'    => goede_hosting_seo_template_has_h1( $post ),
			// What "automatic" means right now (unsaved title, address and content).
			'autoKeyphrase' => goede_hosting_seo_auto_keyphrase( $post, '' !== (string) $request->get_param( 'title' ) ? (string) $request->get_param( 'title' ) : null ),
			'autoType'      => function_exists( 'goede_hosting_seo_page_type_auto' ) ? goede_hosting_seo_page_type_auto( $post, '' !== (string) $request->get_param( 'slug' ) ? sanitize_title( (string) $request->get_param( 'slug' ) ) : null, $content ) : '',
			'menu'          => goede_hosting_seo_in_menu( $post ),
			'used'          => '' !== $keyphrase ? goede_hosting_seo_keyphrase_used( $keyphrase, $post->ID ) : array(),
			'incoming'      => goede_hosting_seo_incoming_links( $post ),
			'broken'        => goede_hosting_seo_broken_links( $html, $post->ID ),
			'suggestions'   => goede_hosting_seo_link_suggestions( $post, '' !== $keyphrase ? $keyphrase : get_the_title( $post ), $html ),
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
