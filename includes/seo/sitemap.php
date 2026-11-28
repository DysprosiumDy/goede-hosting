<?php
/**
 * SEO module: tunes the XML sitemap WordPress itself makes (/wp-sitemap.xml),
 * instead of building a second one:
 *  - pages and terms marked noindex are left out, and so are post types and
 *    taxonomies switched off in Goede Hosting > SEO;
 *  - the static front page is not listed twice (it is already the home URL);
 *  - every entry gets its last modified date (lastmod);
 *  - author sitemaps only when author pages are indexed.
 *
 * WordPress already announces the sitemap in robots.txt.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whether the sitemap is ours to tune.
 *
 * @return bool
 */
function goede_hosting_seo_sitemap_active() {
	return '' === goede_hosting_seo_conflict();
}

/**
 * Post types in the sitemap.
 *
 * @param array $post_types name => WP_Post_Type.
 * @return array
 */
function goede_hosting_seo_sitemap_post_types( $post_types ) {
	if ( ! goede_hosting_seo_sitemap_active() ) {
		return $post_types;
	}
	$exclude = (array) goede_hosting_seo_settings()['exclude'];
	foreach ( array_keys( $post_types ) as $name ) {
		if ( in_array( 'post_type:' . $name, $exclude, true ) ) {
			unset( $post_types[ $name ] );
		}
	}
	return $post_types;
}
add_filter( 'wp_sitemaps_post_types', 'goede_hosting_seo_sitemap_post_types' );

/**
 * Taxonomies in the sitemap: not the ones that are noindex.
 *
 * @param array $taxonomies name => WP_Taxonomy.
 * @return array
 */
function goede_hosting_seo_sitemap_taxonomies( $taxonomies ) {
	if ( ! goede_hosting_seo_sitemap_active() ) {
		return $taxonomies;
	}
	$noindex = (array) goede_hosting_seo_settings()['noindex'];
	foreach ( array_keys( $taxonomies ) as $name ) {
		if ( ! empty( $noindex[ $name ] ) ) {
			unset( $taxonomies[ $name ] );
		}
	}
	return $taxonomies;
}
add_filter( 'wp_sitemaps_taxonomies', 'goede_hosting_seo_sitemap_taxonomies' );

/**
 * Leaves noindex posts and the static front page out.
 *
 * @param array  $args      WP_Query arguments.
 * @param string $post_type Post type.
 * @return array
 */
function goede_hosting_seo_sitemap_posts_query( $args, $post_type ) {
	if ( ! goede_hosting_seo_sitemap_active() ) {
		return $args;
	}
	$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- sitemap pages are cached by search engines, not built per visitor.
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
	);
	if ( 'page' === $post_type && 'page' === get_option( 'show_on_front' ) ) {
		$args['post__not_in'] = array_merge( (array) ( $args['post__not_in'] ?? array() ), array( (int) get_option( 'page_on_front' ) ) ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- one ID.
	}
	return $args;
}
add_filter( 'wp_sitemaps_posts_query_args', 'goede_hosting_seo_sitemap_posts_query', 10, 2 );

/**
 * Leaves noindex terms out.
 *
 * @param array $args Term query arguments.
 * @return array
 */
function goede_hosting_seo_sitemap_terms_query( $args ) {
	if ( ! goede_hosting_seo_sitemap_active() ) {
		return $args;
	}
	$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- idem.
		array(
			'key'     => '_gh_seo_noindex',
			'compare' => 'NOT EXISTS',
		),
	);
	return $args;
}
add_filter( 'wp_sitemaps_taxonomies_query_args', 'goede_hosting_seo_sitemap_terms_query' );

/**
 * Last modified date for posts.
 *
 * @param array   $entry Sitemap entry.
 * @param WP_Post $post  Post.
 * @return array
 */
function goede_hosting_seo_sitemap_post_entry( $entry, $post ) {
	$entry['lastmod'] = (string) get_post_modified_time( 'c', true, $post );
	return $entry;
}
add_filter( 'wp_sitemaps_posts_entry', 'goede_hosting_seo_sitemap_post_entry', 10, 2 );

/**
 * Author sitemaps only when author pages are indexed.
 *
 * @param WP_Sitemaps_Provider|null $provider Provider.
 * @param string                    $name     Provider name.
 * @return WP_Sitemaps_Provider|null|false
 */
function goede_hosting_seo_sitemap_providers( $provider, $name ) {
	if ( goede_hosting_seo_sitemap_active() && 'users' === $name && ! empty( goede_hosting_seo_settings()['noindex']['author'] ) ) {
		return false;
	}
	return $provider;
}
add_filter( 'wp_sitemaps_add_provider', 'goede_hosting_seo_sitemap_providers', 10, 2 );
