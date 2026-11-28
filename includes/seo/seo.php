<?php
/**
 * Module "seo": search engine basics without configuration.
 *
 * Works the moment it is on: every page gets a sensible title, a description
 * (written by hand, or taken automatically from the content), robots rules, a
 * canonical URL, Open Graph / X cards and a place in the XML sitemap. Everything
 * can be adjusted in Goede Hosting > SEO and per page in the editor (panel "SEO",
 * with a Google and social preview).
 *
 *  - seo.php       settings, variables, helpers
 *  - meta.php      SEO fields of pages and terms, automatic description
 *  - head.php      <title>, description, robots, canonical, Open Graph, X, verification
 *  - sitemap.php   tunes the XML sitemap of WordPress itself (/wp-sitemap.xml)
 *  - files.php     robots.txt additions and /llms.txt
 *  - settings.php  the settings page
 *
 * When another SEO plugin is active (Yoast, Rank Math, AIOSEO, SEOPress, The SEO
 * Framework, Slim SEO) this module outputs nothing on the front end, so nothing is
 * doubled; the settings page says so.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/** Option with all SEO settings. */
const GOEDE_HOSTING_SEO_OPTION = 'goede_hosting_seo';

/** Version of the automatic description; raise it to recompute every stored one. */
const GOEDE_HOSTING_SEO_AUTO_VERSION = '2';

/**
 * Default settings: these alone already give a good result.
 *
 * @return array
 */
function goede_hosting_seo_defaults() {
	return array(
		'sep'          => '·',
		'titles'       => array(
			'home'    => '{sitenaam} {scheiding} {slogan}',
			'single'  => '{titel} {scheiding} {sitenaam}',
			'term'    => '{titel} {scheiding} {sitenaam}',
			'author'  => '{titel} {scheiding} {sitenaam}',
			'date'    => '{titel} {scheiding} {sitenaam}',
			'search'  => 'Zoeken naar “{zoekterm}” {scheiding} {sitenaam}',
			'404'     => 'Pagina niet gevonden {scheiding} {sitenaam}',
			'archive' => '{titel} {scheiding} {sitenaam}',
		),
		'home_desc'    => '',
		'noindex'      => array(
			'author'   => true,
			'date'     => true,
			'post_tag' => false,
			'paged'    => false,
		),
		'exclude'      => array(),
		'image'        => 0,
		'twitter'      => '',
		'verify'       => array(
			'google' => '',
			'bing'   => '',
		),
		'robots_extra' => '',
		'llms'         => true,
		'llms_intro'   => '',
	);
}

/**
 * The settings (merged with the defaults).
 *
 * @return array
 */
function goede_hosting_seo_settings() {
	static $settings = null;
	if ( null === $settings ) {
		$saved    = get_option( GOEDE_HOSTING_SEO_OPTION, array() );
		$saved    = is_array( $saved ) ? $saved : array();
		$defaults = goede_hosting_seo_defaults();
		$settings = array_replace( $defaults, $saved );
		foreach ( array( 'titles', 'noindex', 'verify' ) as $group ) {
			$settings[ $group ] = array_replace( $defaults[ $group ], is_array( $saved[ $group ] ?? null ) ? $saved[ $group ] : array() ); // array_replace: keeps the key "404" (array_merge would renumber it).
		}
	}
	return $settings;
}

/**
 * Another SEO plugin that already writes the <head> (then this module stays quiet).
 *
 * @return string Its name, or ''.
 */
function goede_hosting_seo_conflict() {
	$plugins = array(
		'WPSEO_VERSION'             => 'Yoast SEO',
		'RANK_MATH_VERSION'         => 'Rank Math',
		'AIOSEO_VERSION'            => 'All in One SEO',
		'SEOPRESS_VERSION'          => 'SEOPress',
		'THE_SEO_FRAMEWORK_VERSION' => 'The SEO Framework',
		'SLIM_SEO_VER'              => 'Slim SEO',
	);
	foreach ( $plugins as $constant => $name ) {
		if ( defined( $constant ) ) {
			return $name;
		}
	}
	return '';
}

/**
 * Public post types that get SEO fields and can be in the sitemap.
 *
 * @return string[]
 */
function goede_hosting_seo_post_types() {
	$types = get_post_types(
		array(
			'public'       => true,
			'show_in_rest' => true,
		)
	);
	unset( $types['attachment'] );
	return array_values( (array) apply_filters( 'goede_hosting_seo_post_types', $types ) );
}

/**
 * Public taxonomies that get SEO fields.
 *
 * @return string[]
 */
function goede_hosting_seo_taxonomies() {
	$taxonomies = get_taxonomies(
		array(
			'public'  => true,
			'show_ui' => true,
		)
	);
	unset( $taxonomies['post_format'] );
	return array_values( (array) apply_filters( 'goede_hosting_seo_taxonomies', $taxonomies ) );
}

/**
 * Variables for titles and descriptions: name => explanation (shown in the admin).
 *
 * @return array<string, string>
 */
function goede_hosting_seo_variables() {
	return array(
		'{titel}'        => __( 'titel van de pagina, categorie of auteur', 'goede-hosting' ),
		'{sitenaam}'     => __( 'naam van de site', 'goede-hosting' ),
		'{slogan}'       => __( 'slogan van de site (Instellingen > Algemeen)', 'goede-hosting' ),
		'{scheiding}'    => __( 'het scheidingsteken', 'goede-hosting' ),
		'{samenvatting}' => __( 'samenvatting of eerste alinea', 'goede-hosting' ),
		'{zoekterm}'     => __( 'zoekterm (zoekpagina)', 'goede-hosting' ),
		'{pagina}'       => __( '"Pagina 2" op vervolgpagina\'s', 'goede-hosting' ),
		'{jaar}'         => __( 'het huidige jaar', 'goede-hosting' ),
	);
}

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

require_once __DIR__ . '/meta.php';
require_once __DIR__ . '/head.php';
require_once __DIR__ . '/sitemap.php';
require_once __DIR__ . '/files.php';
if ( is_admin() ) {
	require_once __DIR__ . '/settings.php';
}
