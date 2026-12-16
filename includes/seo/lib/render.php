<?php
/**
 * SEO module: rendering a post the way visitors see it, and the automatic description from it.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders a post as visitors see it (the_content, with the post as the current
 * one for blocks that use it). Scripts, styles and templates are left out.
 *
 * @param WP_Post     $post    Post.
 * @param string|null $content Content to render instead of the saved one (unsaved editor content).
 * @return string HTML.
 */
function goede_hosting_seo_render( $post, $content = null ) {
	$previous        = $GLOBALS['post'] ?? null;
	$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restored below.
	setup_postdata( $post );
	$html            = (string) apply_filters( 'the_content', null === $content ? (string) $post->post_content : (string) $content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
	$GLOBALS['post'] = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restore.
	if ( $previous instanceof WP_Post ) {
		setup_postdata( $previous );
	}
	return (string) preg_replace( '#<(script|style|template|noscript)\b[^>]*>.*?</\1>#is', '', $html );
}

/**
 * Automatic description from rendered HTML (or the excerpt when there is one).
 *
 * @param string $html    Rendered content.
 * @param string $excerpt Excerpt.
 * @return string
 */
function goede_hosting_seo_auto_from_html( $html, $excerpt = '' ) {
	if ( '' !== trim( (string) $excerpt ) ) {
		return goede_hosting_seo_trim( $excerpt );
	}
	$html = (string) preg_replace( '#<(nav|form|script|style|figure|header|h[1-6])\b[^>]*>.*?</\1>#is', ' ', $html );
	preg_match_all( '#<p\b([^>]*)>(.*?)</p>#is', $html, $m, PREG_SET_ORDER );
	$text = '';
	foreach ( $m as $match ) {
		if ( preg_match( '#(^|\s)hidden(\s|=|$)|aria-hidden\s*=\s*["\']?true#i', $match[1] ) ) {
			// Not shown to visitors (a search's "no results" text, a status message): not a description.
			continue;
		}
		$paragraph = trim( wp_strip_all_tags( strip_shortcodes( $match[2] ) ) );
		if ( mb_strlen( $paragraph ) < 30 ) {
			// Too short to describe a page (labels, notes, button texts).
			continue;
		}
		$text .= ' ' . $paragraph;
		if ( mb_strlen( $text ) > 160 ) {
			break;
		}
	}
	return goede_hosting_seo_trim( html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) );
}

/**
 * All blocks of a post, flattened (inner blocks and synced patterns included).
 *
 * @param WP_Post|int     $post  Post.
 * @param string|string[] $names Only these block names (empty: all).
 * @return array Parsed blocks.
 */
function goede_hosting_seo_blocks( $post, $names = array() ) {
	$post = get_post( $post );
	if ( ! $post || ! has_blocks( $post->post_content ) ) {
		return array();
	}
	$names = (array) $names;
	$found = array();
	$seen  = array();
	$walk  = function ( $blocks, $depth ) use ( &$walk, &$found, &$seen, $names ) {
		foreach ( $blocks as $block ) {
			if ( empty( $block['blockName'] ) ) {
				continue;
			}
			if ( ! $names || in_array( $block['blockName'], $names, true ) ) {
				$found[] = $block;
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$walk( $block['innerBlocks'], $depth + 1 );
			}
			// A synced pattern: its own blocks count as well (published ones, once each).
			$ref = (int) ( $block['attrs']['ref'] ?? 0 );
			if ( 'core/block' === $block['blockName'] && $ref && $depth < 5 && ! isset( $seen[ $ref ] ) ) {
				$seen[ $ref ] = true;
				$pattern      = get_post( $ref );
				if ( $pattern && 'wp_block' === $pattern->post_type && 'publish' === $pattern->post_status ) {
					$walk( parse_blocks( $pattern->post_content ), $depth + 1 );
				}
			}
		}
	};
	$walk( parse_blocks( $post->post_content ), 0 );
	return $found;
}
