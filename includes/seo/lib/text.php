<?php
/**
 * SEO module: text helpers (templates, lengths, words, title width, limits). Pure: no hooks.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Fills in the variables and tidies the result: no doubled or dangling
 * separators when a variable is empty (a site without slogan, for instance).
 *
 * @param string $template Text with {variables}.
 * @param array  $values   Variable values without braces (titel, samenvatting, zoekterm …).
 * @return string Plain text (not escaped).
 */
function goede_hosting_seo_fill( $template, $values = array() ) {
	$settings = goede_hosting_seo_settings();
	$sep      = (string) $settings['sep'];
	$paged    = max( (int) get_query_var( 'paged' ), (int) get_query_var( 'page' ) );
	$values   = array_merge(
		array(
			'titel'        => '',
			'sitenaam'     => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'slogan'       => wp_specialchars_decode( get_bloginfo( 'description' ), ENT_QUOTES ),
			'scheiding'    => $sep,
			'samenvatting' => '',
			'zoekterm'     => '',
			/* translators: %d: page number. */
			'pagina'       => $paged > 1 ? sprintf( __( 'Pagina %d', 'goede-hosting' ), $paged ) : '',
			'jaar'         => wp_date( 'Y' ),
		),
		$values
	);
	$text     = (string) $template;
	foreach ( $values as $name => $value ) {
		$text = str_replace( '{' . $name . '}', (string) $value, $text );
	}
	$text = (string) preg_replace( '/\{[a-z_]+\}/', '', $text );
	$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	if ( '' !== $sep ) {
		$q    = preg_quote( $sep, '/' );
		$text = (string) preg_replace( '/(' . $q . '\s*){2,}/u', $sep . ' ', $text );
		$text = trim( (string) preg_replace( '/^\s*' . $q . '\s*|\s*' . $q . '\s*$/u', '', $text ) );
	}
	return $text;
}

/**
 * Shortens text to a length at a word boundary, with an ellipsis.
 *
 * @param string $text   Text.
 * @param int    $length Maximum length in characters.
 * @return string
 */
function goede_hosting_seo_trim( $text, $length = 155 ) {
	$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $text ) ) );
	if ( mb_strlen( $text ) <= $length ) {
		return $text;
	}
	$cut = mb_substr( $text, 0, $length );
	// End at a full sentence when one ends in the second half: reads better than a cut-off word.
	if ( preg_match( '/^(.{' . (int) floor( $length * 0.5 ) . ',}[.!?])(?:\s|$)/us', $cut, $m ) ) {
		return $m[1];
	}
	$cut   = mb_substr( $cut, 0, $length - 1 );
	$space = mb_strrpos( $cut, ' ' );
	if ( false !== $space && $space > $length * 0.6 ) {
		$cut = mb_substr( $cut, 0, $space );
	}
	return rtrim( $cut, ' ,.;:-–—' ) . '…';
}

/**
 * Width of a title in Google's results (Arial 20px), approximately, in pixels.
 * Google cuts titles at about 580 pixels; the editor measures the same way.
 *
 * @param string $text Title.
 * @return float
 */
function goede_hosting_seo_title_width( $text ) {
	$table  = goede_hosting_seo_width_table();
	$widths = $table['groups'];
	$width  = 0;
	foreach ( preg_split( '//u', (string) $text, -1, PREG_SPLIT_NO_EMPTY ) as $char ) {
		$found = null;
		foreach ( $widths as $pair ) {
			if ( false !== mb_strpos( $pair[1], $char ) ) {
				$found = $pair[0];
				break;
			}
		}
		if ( null === $found ) {
			$found = preg_match( '/\p{Lu}/u', $char ) ? $table['upper'] : $table['other'];
		}
		$width += $found;
	}
	return $width;
}

/**
 * Number of words in content (HTML, block comments and shortcodes left out; works for é, ë …).
 *
 * @param string $content Content.
 * @return int
 */
function goede_hosting_seo_word_count( $content ) {
	return (int) preg_match_all( "/[\p{L}\p{N}][\p{L}\p{N}'’-]*/u", wp_strip_all_tags( strip_shortcodes( (string) $content ) ) );
}

/**
 * The limits every check uses (editor, overview, analysis): one source of truth,
 * also passed to the editor scripts.
 *
 * @return array{titlePx: int, descMin: int, descMax: int, wordsPage: int, wordsPost: int}
 */
function goede_hosting_seo_limits() {
	return (array) apply_filters(
		'goede_hosting_seo_limits',
		array(
			'titlePx'   => 580, // Google cuts titles at about 580 pixels (Arial 20px).
			'descMin'   => 110,
			'descMax'   => 158,
			'wordsPage' => 250,
			'wordsPost' => 300,
		)
	);
}

/**
 * The character width table of goede_hosting_seo_title_width(), for the editor
 * (so PHP and JS measure titles the same way).
 *
 * @return array
 */
function goede_hosting_seo_width_table() {
	return array(
		'groups' => array(
			array( 4.4, "il.,;:!|'" ),
			array( 5.6, ' fjtrI·/()[]-' ),
			array( 10.0, 'cksvxyzJ' ),
			array( 14.4, 'wCDGHNOQU' ),
			array( 16.7, 'mM' ),
			array( 18.9, 'W—' ),
		),
		'upper'  => 13.3,
		'other'  => 11.1,
	);
}
