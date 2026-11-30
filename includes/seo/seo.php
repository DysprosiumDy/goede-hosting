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
 *  Core (module "seo"):
 *  - seo.php             settings, defaults, variables, loading
 *  - lib/store.php       storing settings (only what differs from the defaults)
 *  - lib/text.php        templates, lengths, word count, title width, limits
 *  - lib/paths.php       addresses and paths, the current request, test sites
 *  - lib/render.php      rendering a post, the automatic description, its blocks
 *  - links.php           links between pages, menu links, profiles, broken links
 *  - meta.php            SEO fields of pages and terms, page types, sources, editor
 *  - head.php            <title>, description, robots, canonical, Open Graph, X
 *  - sitemap.php         tunes the XML sitemap of WordPress itself
 *  - files.php           robots.txt additions and /llms.txt
 *  - settings.php, overview.php, import.php, alerts.php   admin screens
 *
 *  Sub-modules (each can be switched off in Goede Hosting > Modules):
 *  - seo-schema     schema/      JSON-LD graph and breadcrumbs
 *  - seo-redirects  redirects/   redirects, automatic redirects, 404 list
 *  - seo-analysis   analysis/    content analysis in the editor (REST)
 *  - seo-indexnow   indexnow.php IndexNow
 *  - seo-search-console search-console/  Google Search Console numbers and queries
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
const GOEDE_HOSTING_SEO_AUTO_VERSION = '3';

/**
 * Default settings: these alone already give a good result.
 *
 * @return array
 */
function goede_hosting_seo_defaults() {
	$defaults = array(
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
		'schema'       => array(
			'type'        => '',
			'name'        => '',
			'logo'        => 0,
			'same_as'     => '',
			'hours'       => '',
			'special'     => '',
			'map'         => '',
			'price_range' => '',
			'country'     => '',
			'crumb_home'  => 'Home',
		),
		'redirects'    => array(
			'auto'    => true,
			'log_404' => true,
		),
		'indexnow'     => array(
			'on'  => true,
			'key' => '',
		),
	);
	// A preset for new sites (theme, mu-plugin): these defaults count until the settings are saved.
	return (array) apply_filters( 'goede_hosting_seo_defaults', $defaults );
}

/**
 * The settings (merged with the defaults). Cached per request; refreshed when the
 * option changes (settings page, import, content package).
 *
 * @param bool $refresh Read the option again.
 * @return array
 */
function goede_hosting_seo_settings( $refresh = false ) {
	static $settings = null;
	if ( null === $settings || $refresh ) {
		$saved    = get_option( GOEDE_HOSTING_SEO_OPTION, array() );
		$saved    = is_array( $saved ) ? $saved : array();
		$defaults = goede_hosting_seo_defaults();
		$settings = array_replace( $defaults, $saved );
		foreach ( array( 'titles', 'noindex', 'verify', 'schema', 'redirects', 'indexnow' ) as $group ) {
			$settings[ $group ] = array_replace( $defaults[ $group ], is_array( $saved[ $group ] ?? null ) ? $saved[ $group ] : array() ); // array_replace: keeps the key "404" (array_merge would renumber it).
		}
		// Profielen and Openingstijden are shared with Bedrijfsgegevens (module "company"): empty here, then those.
		if ( function_exists( 'goede_hosting_company_shared' ) ) {
			$company = get_option( 'goedehosting_company', array() );
			foreach ( goede_hosting_company_shared() as $field => $seo_key ) {
				if ( '' === $settings['schema'][ $seo_key ] && isset( $company[ $field ] ) && is_scalar( $company[ $field ] ) ) {
					$settings['schema'][ $seo_key ] = (string) $company[ $field ];
				}
			}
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
 * Reads the settings again after they changed in this request.
 */
function goede_hosting_seo_settings_changed() {
	goede_hosting_seo_settings( true );
}
add_action( 'update_option_' . GOEDE_HOSTING_SEO_OPTION, 'goede_hosting_seo_settings_changed' );
add_action( 'add_option_' . GOEDE_HOSTING_SEO_OPTION, 'goede_hosting_seo_settings_changed' );

require_once __DIR__ . '/lib/store.php';
require_once __DIR__ . '/lib/text.php';
require_once __DIR__ . '/lib/paths.php';
require_once __DIR__ . '/lib/render.php';
require_once __DIR__ . '/links.php';
require_once __DIR__ . '/meta.php';
require_once __DIR__ . '/head.php';
require_once __DIR__ . '/sitemap.php';
require_once __DIR__ . '/files.php';
if ( is_admin() ) {
	require_once __DIR__ . '/lib/admin-ui.php';
	require_once __DIR__ . '/settings.php';
	require_once __DIR__ . '/alerts.php';
	require_once __DIR__ . '/overview.php';
	require_once __DIR__ . '/import.php';
}
