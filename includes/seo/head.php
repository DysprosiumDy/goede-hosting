<?php
/**
 * SEO module: what ends up in <head>.
 *
 *  - <title> through WordPress' own title tag (filter pre_get_document_title)
 *  - <meta name="description">
 *  - robots through WordPress' wp_robots API (noindex/nofollow per page, term, archive type)
 *  - canonical: WordPress' own for single pages (with an override per page), ours for
 *    the home page, archives and terms
 *  - Open Graph and X (Twitter) cards
 *  - verification meta tags (Google Search Console, Bing)
 *
 * Every value is escaped where it is printed; nothing of a draft or private page is
 * ever output (only the page that is being shown, which WordPress already allowed).
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * The SEO data of the current request, worked out once.
 *
 * @return array{title: string, description: string, noindex: bool, nofollow: bool, canonical: string, og_title: string, og_desc: string, image: array, type: string, post: WP_Post|null}
 */
function goede_hosting_seo_context() {
	static $context = null;
	if ( null !== $context ) {
		return $context;
	}
	$s       = goede_hosting_seo_settings();
	$context = array(
		'title'       => '',
		'description' => '',
		'noindex'     => false,
		'nofollow'    => false,
		'canonical'   => '',
		'og_title'    => '',
		'og_desc'     => '',
		'image'       => array(),
		'type'        => 'website',
		'post'        => null,
	);

	$paged = max( (int) get_query_var( 'paged' ), (int) get_query_var( 'page' ) );
	if ( is_front_page() || is_home() ) {
		$post = is_front_page() && 'page' === get_option( 'show_on_front' ) ? get_post( (int) get_option( 'page_on_front' ) ) : null;
		if ( ! $post && is_home() && 'page' === get_option( 'show_on_front' ) ) {
			$post = get_post( (int) get_option( 'page_for_posts' ) );
		}
		$context = goede_hosting_seo_post_context( $context, $post, is_front_page() ? 'home' : 'single' );
		if ( is_front_page() ) {
			if ( ! $post || '' === (string) get_post_meta( $post->ID, '_gh_seo_title', true ) ) {
				$context['title'] = goede_hosting_seo_fill( $s['titles']['home'] );
			}
			if ( '' !== trim( (string) $s['home_desc'] ) && ( ! $post || '' === (string) get_post_meta( $post->ID, '_gh_seo_desc', true ) ) ) {
				$context['description'] = goede_hosting_seo_fill( $s['home_desc'] );
			}
			$context['canonical'] = home_url( '/' );
		} else {
			$context['canonical'] = (string) get_permalink( (int) get_option( 'page_for_posts' ) );
		}
	} elseif ( is_singular() ) {
		$context = goede_hosting_seo_post_context( $context, get_queried_object(), 'single' );
	} elseif ( is_category() || is_tag() || is_tax() ) {
		$term = get_queried_object();
		if ( $term instanceof WP_Term ) {
			$own                    = (string) get_term_meta( $term->term_id, '_gh_seo_title', true );
			$context['title']       = '' !== $own ? goede_hosting_seo_fill( $own, array( 'titel' => $term->name ) ) : goede_hosting_seo_fill( $s['titles']['term'], array( 'titel' => $term->name ) );
			$desc                   = (string) get_term_meta( $term->term_id, '_gh_seo_desc', true );
			$context['description'] = goede_hosting_seo_trim( '' !== $desc ? $desc : (string) $term->description );
			$context['noindex']     = '1' === get_term_meta( $term->term_id, '_gh_seo_noindex', true ) || ! empty( $s['noindex'][ $term->taxonomy ] );
			$link                   = get_term_link( $term );
			$context['canonical']   = is_wp_error( $link ) ? '' : (string) $link;
		}
	} elseif ( is_author() ) {
		$author             = get_queried_object();
		$context['title']   = goede_hosting_seo_fill( $s['titles']['author'], array( 'titel' => $author instanceof WP_User ? $author->display_name : '' ) );
		$context['noindex'] = ! empty( $s['noindex']['author'] );
		if ( $author instanceof WP_User ) {
			$context['canonical']   = get_author_posts_url( $author->ID );
			$context['description'] = goede_hosting_seo_trim( (string) get_the_author_meta( 'description', $author->ID ) );
		}
	} elseif ( is_date() ) {
		$context['title']   = goede_hosting_seo_fill( $s['titles']['date'], array( 'titel' => wp_strip_all_tags( get_the_archive_title() ) ) );
		$context['noindex'] = ! empty( $s['noindex']['date'] );
	} elseif ( is_search() ) {
		$context['title']   = goede_hosting_seo_fill( $s['titles']['search'], array( 'zoekterm' => get_search_query( false ) ) );
		$context['noindex'] = true;
	} elseif ( is_404() ) {
		$context['title']   = goede_hosting_seo_fill( $s['titles']['404'] );
		$context['noindex'] = true;
	} elseif ( is_post_type_archive() ) {
		$context['title']     = goede_hosting_seo_fill( $s['titles']['archive'], array( 'titel' => post_type_archive_title( '', false ) ) );
		$type                 = get_query_var( 'post_type' );
		$link                 = get_post_type_archive_link( is_array( $type ) ? (string) reset( $type ) : (string) $type );
		$context['canonical'] = $link ? (string) $link : '';
	}

	// Page 2, 3 … of an archive: a page number in the title (no duplicate titles),
	// its own URL as canonical, optionally noindex.
	/* translators: %d: page number. */
	$page_label = sprintf( __( 'Pagina %d', 'goede-hosting' ), $paged );
	if ( $paged > 1 && ! is_singular() && '' !== $context['title'] && false === strpos( $context['title'], $page_label ) ) {
		$parts            = explode( ' ' . $s['sep'] . ' ', $context['title'], 2 );
		$context['title'] = $parts[0] . ' ' . $s['sep'] . ' ' . $page_label . ( isset( $parts[1] ) ? ' ' . $s['sep'] . ' ' . $parts[1] : '' );
	}
	if ( $paged > 1 && '' !== $context['canonical'] && ! is_singular() ) {
		$context['canonical'] = trailingslashit( $context['canonical'] ) . user_trailingslashit( 'page/' . $paged, 'paged' );
		if ( ! empty( $s['noindex']['paged'] ) ) {
			$context['noindex'] = true;
		}
	}
	if ( ! get_option( 'blog_public' ) ) {
		$context['noindex'] = true;
	}
	if ( '' === $context['og_title'] ) {
		$context['og_title'] = $context['title'];
	}
	if ( '' === $context['og_desc'] ) {
		$context['og_desc'] = $context['description'];
	}
	if ( ! $context['image'] ) {
		$context['image'] = goede_hosting_seo_image( (int) $s['image'] );
	}
	$context = (array) apply_filters( 'goede_hosting_seo_context', $context );
	return $context;
}

/**
 * What a post shows in search results: title, description, noindex … the same
 * as the head of that page (also for the front page). For the overview.
 *
 * @param WP_Post $post Post.
 * @return array
 */
function goede_hosting_seo_post_values( $post ) {
	$s     = goede_hosting_seo_settings();
	$front = 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $post->ID;
	$c     = goede_hosting_seo_post_context(
		array(
			'title'       => '',
			'description' => '',
			'noindex'     => false,
			'nofollow'    => false,
			'canonical'   => '',
			'og_title'    => '',
			'og_desc'     => '',
			'image'       => array(),
			'type'        => 'website',
			'post'        => null,
		),
		$post,
		$front ? 'home' : 'single'
	);
	if ( $front && '' === (string) get_post_meta( $post->ID, '_gh_seo_title', true ) ) {
		$c['title'] = goede_hosting_seo_fill( $s['titles']['home'] );
	}
	if ( $front && '' !== trim( (string) $s['home_desc'] ) && '' === (string) get_post_meta( $post->ID, '_gh_seo_desc', true ) ) {
		$c['description'] = goede_hosting_seo_fill( $s['home_desc'] );
	}
	$c['auto_title'] = goede_hosting_seo_fill( $front ? $s['titles']['home'] : $s['titles']['single'], array( 'titel' => wp_specialchars_decode( get_the_title( $post ), ENT_QUOTES ) ) );
	return $c;
}

/**
 * Fills the context for a single post or page.
 *
 * @param array        $context Context so far.
 * @param WP_Post|null $post    Post.
 * @param string       $kind    'single' or 'home'.
 * @return array
 */
function goede_hosting_seo_post_context( $context, $post, $kind ) {
	if ( ! $post instanceof WP_Post ) {
		return $context;
	}
	$s     = goede_hosting_seo_settings();
	$title = wp_specialchars_decode( get_the_title( $post ), ENT_QUOTES );
	$own   = (string) get_post_meta( $post->ID, '_gh_seo_title', true );
	$desc  = (string) get_post_meta( $post->ID, '_gh_seo_desc', true );
	$og    = (string) get_post_meta( $post->ID, '_gh_seo_og_title', true );
	// The automatic description only when something uses it (no own description, or {samenvatting}).
	$uses = '' === $desc || str_contains( $own . $desc . $og . ( '' === $own ? $s['titles']['single'] : '' ), '{samenvatting}' );
	// A password-protected page shows nothing of its content before the password.
	$auto    = ! $uses || post_password_required( $post ) ? '' : goede_hosting_seo_post_auto( $post );
	$values  = array(
		'titel'        => $title,
		'samenvatting' => $auto,
	);
	$context = array_merge(
		$context,
		array(
			'post'        => $post,
			'title'       => '' !== $own ? goede_hosting_seo_fill( $own, $values ) : goede_hosting_seo_fill( $s['titles']['single'], $values ),
			'description' => goede_hosting_seo_trim( '' !== $desc ? goede_hosting_seo_fill( $desc, $values ) : $auto, 300 ),
			'noindex'     => (bool) get_post_meta( $post->ID, '_gh_seo_noindex', true ) || in_array( 'post_type:' . $post->post_type, (array) $s['exclude'], true ),
			'nofollow'    => (bool) get_post_meta( $post->ID, '_gh_seo_nofollow', true ),
			'canonical'   => (string) get_permalink( $post ),
			'og_title'    => goede_hosting_seo_fill( $og, $values ),
			'og_desc'     => (string) get_post_meta( $post->ID, '_gh_seo_og_desc', true ),
			'type'        => 'home' === $kind || 'page' === $post->post_type ? 'website' : 'article',
		)
	);
	$custom  = (string) get_post_meta( $post->ID, '_gh_seo_canonical', true );
	if ( '' !== $custom ) {
		$context['canonical'] = $custom;
	}
	$context['image'] = goede_hosting_seo_post_image( $post );
	return $context;
}

/**
 * Social image of a post: its own, the featured image, the default image from
 * the settings (a deliberate choice), the first image in its blocks, else none
 * (then the logo or site icon).
 *
 * @param WP_Post $post Post.
 * @return array
 */
function goede_hosting_seo_post_image( $post ) {
	$ids = array( (int) get_post_meta( $post->ID, '_gh_seo_og_image', true ), (int) get_post_thumbnail_id( $post ), (int) goede_hosting_seo_settings()['image'] );
	// The first image in the content, unless the content is behind a password.
	if ( ! post_password_required( $post ) && preg_match( '/"(?:imageId|id|mediaId)":\s*(\d+)/', (string) $post->post_content, $m ) ) {
		$ids[] = (int) $m[1];
	}
	foreach ( $ids as $id ) {
		$image = $id ? goede_hosting_seo_image( $id ) : array();
		if ( $image ) {
			return $image;
		}
	}
	return array();
}

/**
 * Image data for Open Graph: the attachment, else the site icon / custom logo.
 *
 * @param int $attachment_id Attachment ID (0 = site icon or logo).
 * @return array{url?: string, width?: int, height?: int, alt?: string}
 */
function goede_hosting_seo_image( $attachment_id ) {
	$candidates = array( (int) $attachment_id );
	if ( ! $attachment_id ) {
		// No default image chosen: the front page's featured image, then logo or site icon.
		$front = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
		if ( $front ) {
			$candidates[] = (int) get_post_thumbnail_id( $front );
		}
		$candidates[] = (int) get_theme_mod( 'custom_logo' );
		$candidates[] = (int) get_option( 'site_icon' );
	}
	foreach ( array_filter( $candidates ) as $id ) {
		if ( ! wp_attachment_is_image( $id ) ) {
			continue;
		}
		$src = wp_get_attachment_image_src( $id, 'large' );
		if ( $src ) {
			return array(
				'url'    => (string) $src[0],
				'width'  => (int) $src[1],
				'height' => (int) $src[2],
				'alt'    => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
			);
		}
	}
	return array();
}

/**
 * Whether this module writes the head (not in feeds, not with another SEO plugin).
 *
 * @return bool
 */
function goede_hosting_seo_active() {
	return '' === goede_hosting_seo_conflict() && ! is_admin() && ! is_feed();
}

/**
 * The document title.
 *
 * @param string $title Title from earlier filters.
 * @return string
 */
function goede_hosting_seo_document_title( $title ) {
	if ( ! goede_hosting_seo_active() ) {
		return $title;
	}
	$ours = goede_hosting_seo_context()['title'];
	return '' !== $ours ? esc_html( $ours ) : $title;
}
add_filter( 'pre_get_document_title', 'goede_hosting_seo_document_title', 20 );

/**
 * Robots directives through WordPress' API.
 *
 * @param array $robots Directives.
 * @return array
 */
function goede_hosting_seo_robots( $robots ) {
	if ( ! goede_hosting_seo_active() ) {
		return $robots;
	}
	$context = goede_hosting_seo_context();
	if ( $context['noindex'] ) {
		$robots['noindex'] = true;
		unset( $robots['max-image-preview'] );
		$robots['follow'] = ! $context['nofollow'];
	}
	if ( $context['nofollow'] ) {
		$robots['nofollow'] = true;
		unset( $robots['follow'] );
	}
	return $robots;
}
add_filter( 'wp_robots', 'goede_hosting_seo_robots', 20 );

/**
 * Canonical override for single pages (WordPress prints it).
 *
 * @param string  $url  Canonical URL.
 * @param WP_Post $post Post.
 * @return string
 */
function goede_hosting_seo_canonical_url( $url, $post ) {
	if ( '' !== goede_hosting_seo_conflict() ) {
		return $url;
	}
	$custom = (string) get_post_meta( $post->ID, '_gh_seo_canonical', true );
	return '' !== $custom ? $custom : $url;
}
add_filter( 'get_canonical_url', 'goede_hosting_seo_canonical_url', 10, 2 );

/**
 * Description, canonical (non-single pages), Open Graph, X and verification.
 */
function goede_hosting_seo_head() {
	if ( ! goede_hosting_seo_active() ) {
		return;
	}
	$c   = goede_hosting_seo_context();
	$s   = goede_hosting_seo_settings();
	$out = array();

	if ( '' !== $c['description'] ) {
		$out[] = '<meta name="description" content="' . esc_attr( $c['description'] ) . '">';
	}
	// WordPress prints the canonical of single pages itself (rel_canonical).
	if ( ! is_singular() && '' !== $c['canonical'] && ! is_search() && ! is_404() ) {
		$out[] = '<link rel="canonical" href="' . esc_url( $c['canonical'] ) . '">';
	}
	foreach ( array(
		'google' => 'google-site-verification',
		'bing'   => 'msvalidate.01',
	) as $key => $name ) {
		if ( '' !== (string) $s['verify'][ $key ] && ( is_front_page() || is_home() ) ) {
			$out[] = '<meta name="' . esc_attr( $name ) . '" content="' . esc_attr( $s['verify'][ $key ] ) . '">';
		}
	}

	$url = '' !== $c['canonical'] ? $c['canonical'] : goede_hosting_seo_current_url();
	$og  = array(
		'og:locale'      => get_locale(),
		'og:type'        => $c['type'],
		'og:title'       => $c['og_title'],
		'og:description' => $c['og_desc'],
		'og:url'         => $url,
		'og:site_name'   => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
	);
	if ( 'article' === $c['type'] && $c['post'] ) {
		$og['article:published_time'] = get_post_time( 'c', true, $c['post'] );
		$og['article:modified_time']  = get_post_modified_time( 'c', true, $c['post'] );
	}
	if ( $c['image'] ) {
		$og['og:image']        = $c['image']['url'];
		$og['og:image:width']  = (string) $c['image']['width'];
		$og['og:image:height'] = (string) $c['image']['height'];
		$og['og:image:alt']    = $c['image']['alt'];
	}
	foreach ( $og as $property => $value ) {
		if ( '' !== (string) $value ) {
			$out[] = '<meta property="' . esc_attr( $property ) . '" content="' . ( 'og:url' === $property || 'og:image' === $property ? esc_url( $value ) : esc_attr( $value ) ) . '">';
		}
	}
	$out[]  = '<meta name="twitter:card" content="' . ( $c['image'] ? 'summary_large_image' : 'summary' ) . '">';
	$handle = function_exists( 'goede_hosting_seo_twitter_handle' ) ? goede_hosting_seo_twitter_handle() : ltrim( trim( (string) $s['twitter'] ), '@' );
	if ( '' !== $handle ) {
		$out[] = '<meta name="twitter:site" content="@' . esc_attr( $handle ) . '">';
	}

	echo "\n<!-- Goede Hosting SEO -->\n" . implode( "\n", $out ) . "\n<!-- /Goede Hosting SEO -->\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every value is escaped above.
}
add_action( 'wp_head', 'goede_hosting_seo_head', 2 );

/**
 * Image blocks without an alt text get the one from the media library (where it
 * was described once). Off with the filter goede_hosting_seo_alt_fallback.
 *
 * @param string $html  Block HTML.
 * @param array  $block Block.
 * @return string
 */
function goede_hosting_seo_image_alt_fallback( $html, $block ) {
	$id = (int) ( $block['attrs']['id'] ?? 0 );
	if ( ! $id || ! apply_filters( 'goede_hosting_seo_alt_fallback', true ) || ! preg_match( '/<img\b[^>]*\balt=""/i', $html ) ) {
		return $html;
	}
	$alt = trim( (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) );
	return '' === $alt ? $html : (string) preg_replace( '/(<img\b[^>]*\b)alt=""/i', '$1alt="' . esc_attr( $alt ) . '"', $html, 1 );
}
add_filter( 'render_block_core/image', 'goede_hosting_seo_image_alt_fallback', 10, 2 );
