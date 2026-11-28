<?php
/**
 * SEO module: robots.txt and llms.txt.
 *
 *  - robots.txt: WordPress makes it virtually (with the sitemap line); this adds
 *    the extra lines from Goede Hosting > SEO. A real robots.txt file on the server
 *    always wins (the admin says so).
 *  - /llms.txt: a short Markdown overview of the site for AI assistants
 *    (llmstxt.org): name, description and the indexable pages with their
 *    descriptions. Built from published content only, cached for a day and
 *    rebuilt when content changes.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Extra robots.txt lines.
 *
 * @param string $output Robots.txt so far.
 * @param bool   $is_public Whether the site is public.
 * @return string
 */
function goede_hosting_seo_robots_txt( $output, $is_public ) {
	if ( '' !== goede_hosting_seo_conflict() || ! $is_public ) {
		return $output;
	}
	$extra = trim( (string) goede_hosting_seo_settings()['robots_extra'] );
	if ( '' === $extra ) {
		return $output;
	}
	// One directive per line; nothing but printable text.
	$lines = array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', $extra ) ), 'strlen' );
	$lines = preg_replace( '/[^\x20-\x7E]/', '', $lines );
	return rtrim( $output ) . "\n\n" . implode( "\n", $lines ) . "\n";
}
add_filter( 'robots_txt', 'goede_hosting_seo_robots_txt', 20, 2 );

/**
 * Serves /llms.txt.
 *
 * @param WP $wp Current request.
 */
function goede_hosting_seo_llms_request( $wp ) {
	if ( 'llms.txt' !== $wp->request || '' !== goede_hosting_seo_conflict() || empty( goede_hosting_seo_settings()['llms'] ) || ! get_option( 'blog_public' ) ) {
		return;
	}
	$text = get_transient( 'goede_hosting_llms_txt' );
	if ( false === $text ) {
		$text = goede_hosting_seo_llms_text();
		set_transient( 'goede_hosting_llms_txt', $text, DAY_IN_SECONDS );
	}
	status_header( 200 );
	header( 'Content-Type: text/plain; charset=utf-8' );
	header( 'X-Content-Type-Options: nosniff' );
	header( 'X-Robots-Tag: noindex' );
	echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text, built from stripped titles and descriptions.
	exit;
}
add_action( 'parse_request', 'goede_hosting_seo_llms_request', 1 );

/**
 * Forget the cached llms.txt when content changes.
 */
function goede_hosting_seo_llms_flush() {
	delete_transient( 'goede_hosting_llms_txt' );
}
add_action( 'save_post', 'goede_hosting_seo_llms_flush' );
add_action( 'deleted_post', 'goede_hosting_seo_llms_flush' );
add_action( 'update_option_' . GOEDE_HOSTING_SEO_OPTION, 'goede_hosting_seo_llms_flush' );

/**
 * One line of llms.txt: no Markdown control characters, no line breaks.
 *
 * @param string $text Text.
 * @return string
 */
function goede_hosting_seo_llms_clean( $text ) {
	$text = wp_strip_all_tags( html_entity_decode( (string) $text, ENT_QUOTES, 'UTF-8' ) );
	return trim( (string) preg_replace( '/[\r\n\t]+|[\[\]]/', ' ', $text ) );
}

/**
 * Builds llms.txt.
 *
 * @return string
 */
function goede_hosting_seo_llms_text() {
	$s     = goede_hosting_seo_settings();
	$name  = goede_hosting_seo_llms_clean( get_bloginfo( 'name' ) );
	$about = goede_hosting_seo_llms_clean( '' !== trim( (string) $s['llms_intro'] ) ? $s['llms_intro'] : ( '' !== trim( (string) $s['home_desc'] ) ? goede_hosting_seo_fill( $s['home_desc'] ) : get_bloginfo( 'description' ) ) );
	$lines = array( '# ' . $name, '' );
	if ( '' !== $about ) {
		$lines[] = '> ' . $about;
		$lines[] = '';
	}
	foreach ( goede_hosting_seo_post_types() as $type ) {
		if ( in_array( 'post_type:' . $type, (array) $s['exclude'], true ) ) {
			continue;
		}
		$posts = get_posts(
			array(
				'post_type'      => $type,
				'post_status'    => 'publish',
				'has_password'   => false,
				'posts_per_page' => 100,
				'orderby'        => 'page' === $type ? 'menu_order title' : 'date',
				'order'          => 'page' === $type ? 'ASC' : 'DESC',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- cached for a day.
					'relation' => 'OR',
					array(
						'key'     => '_gh_seo_noindex',
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => '_gh_seo_noindex',
						'value'   => '1',
						'compare' => '!=',
					),
				),
			)
		);
		if ( ! $posts ) {
			continue;
		}
		$object  = get_post_type_object( $type );
		$lines[] = '## ' . goede_hosting_seo_llms_clean( $object ? $object->labels->name : $type );
		$lines[] = '';
		foreach ( $posts as $post ) {
			$desc    = (string) get_post_meta( $post->ID, '_gh_seo_desc', true );
			$desc    = '' !== $desc ? $desc : goede_hosting_seo_post_auto( $post );
			$lines[] = '- [' . goede_hosting_seo_llms_clean( get_the_title( $post ) ) . '](' . esc_url_raw( get_permalink( $post ) ) . ')' . ( '' !== $desc ? ': ' . goede_hosting_seo_llms_clean( $desc ) : '' );
		}
		$lines[] = '';
	}
	return implode( "\n", $lines );
}
