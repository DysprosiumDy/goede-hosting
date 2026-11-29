<?php
/**
 * SEO module: breadcrumbs ("kruimelpad").
 *
 * One trail per page, used twice: in the schema graph (BreadcrumbList, always)
 * and visibly with the block "Kruimelpad" or [goedehosting_kruimelpad] (where the
 * theme or editor places it). Home > parent pages > page; for posts the posts
 * page and the first category; for terms their parents.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * The trail of the current page.
 *
 * @return array<int, array{name: string, url: string}>
 */
function goede_hosting_seo_breadcrumbs() {
	static $trail = null;
	if ( null !== $trail ) {
		return $trail;
	}
	$label      = trim( (string) goede_hosting_seo_settings()['schema']['crumb_home'] );
	$trail      = array(
		array(
			'name' => '' !== $label ? $label : __( 'Home', 'goede-hosting' ),
			'url'  => home_url( '/' ),
		),
	);
	$add        = function ( $name, $url ) use ( &$trail ) {
		$name = trim( wp_strip_all_tags( wp_specialchars_decode( (string) $name, ENT_QUOTES ) ) );
		if ( '' !== $name ) {
			$trail[] = array(
				'name' => $name,
				'url'  => (string) $url,
			);
		}
	};
	$posts_page = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_for_posts' ) : 0;
	$term_trail = function ( $term ) use ( $add ) {
		foreach ( array_reverse( get_ancestors( $term->term_id, $term->taxonomy, 'taxonomy' ) ) as $parent_id ) {
			$parent = get_term( $parent_id, $term->taxonomy );
			if ( $parent instanceof WP_Term ) {
				$add( $parent->name, get_term_link( $parent ) );
			}
		}
		$add( $term->name, get_term_link( $term ) );
	};

	// The front page has only "Home".
	if ( is_home() && ! is_front_page() ) {
		if ( $posts_page ) {
			$add( get_the_title( $posts_page ), get_permalink( $posts_page ) );
		}
	} elseif ( is_singular() && ! is_front_page() ) {
		$post = get_queried_object();
		if ( $post instanceof WP_Post ) {
			if ( 'post' === $post->post_type ) {
				if ( $posts_page ) {
					$add( get_the_title( $posts_page ), get_permalink( $posts_page ) );
				}
				$categories = get_the_category( $post->ID );
				if ( $categories && 'uncategorized' !== $categories[0]->slug ) {
					$term_trail( $categories[0] );
				}
			} elseif ( 'page' !== $post->post_type ) {
				$archive = get_post_type_archive_link( $post->post_type );
				$object  = get_post_type_object( $post->post_type );
				if ( $archive && $object ) {
					$add( $object->labels->name, $archive );
				}
			}
			foreach ( array_reverse( get_post_ancestors( $post ) ) as $ancestor ) {
				if ( 'publish' === get_post_status( $ancestor ) ) {
					$add( get_the_title( $ancestor ), get_permalink( $ancestor ) );
				}
			}
			$add( get_the_title( $post ), get_permalink( $post ) );
		}
	} elseif ( is_category() || is_tag() || is_tax() ) {
		$term = get_queried_object();
		if ( $term instanceof WP_Term ) {
			if ( $posts_page && in_array( $term->taxonomy, array( 'category', 'post_tag' ), true ) ) {
				$add( get_the_title( $posts_page ), get_permalink( $posts_page ) );
			}
			$term_trail( $term );
		}
	} elseif ( is_post_type_archive() ) {
		$type = get_query_var( 'post_type' );
		$type = is_array( $type ) ? (string) reset( $type ) : (string) $type;
		$add( post_type_archive_title( '', false ), get_post_type_archive_link( $type ) );
	} elseif ( is_author() ) {
		$author = get_queried_object();
		if ( $author instanceof WP_User ) {
			$add( $author->display_name, get_author_posts_url( $author->ID ) );
		}
	} elseif ( is_date() ) {
		$add( get_the_archive_title(), goede_hosting_seo_current_url() );
	} elseif ( is_search() ) {
		/* translators: %s: search term. */
		$add( sprintf( __( 'Zoeken: %s', 'goede-hosting' ), get_search_query( false ) ), get_search_link() );
	} elseif ( is_404() ) {
		$add( __( 'Pagina niet gevonden', 'goede-hosting' ), goede_hosting_seo_current_url() );
	}

	$trail = array_values(
		array_filter(
			(array) apply_filters( 'goede_hosting_seo_breadcrumbs', $trail ),
			fn( $crumb ) => is_array( $crumb ) && ! empty( $crumb['name'] ) && isset( $crumb['url'] ) && ! is_wp_error( $crumb['url'] )
		)
	);
	return $trail;
}

/**
 * The visible breadcrumbs.
 *
 * @param array $args showHome, showCurrent; wrapper: extra attributes string for <nav>.
 * @return string HTML.
 */
function goede_hosting_seo_breadcrumbs_html( $args = array() ) {
	$args  = wp_parse_args(
		$args,
		array(
			'showHome'    => true,
			'showCurrent' => true,
			'wrapper'     => 'class="gh-crumbs"',
		)
	);
	$trail = goede_hosting_seo_breadcrumbs();
	if ( is_front_page() || count( $trail ) < 2 ) {
		return '';
	}
	if ( ! $args['showHome'] ) {
		array_shift( $trail );
	}
	$last = count( $trail ) - 1;
	$html = '';
	foreach ( $trail as $i => $crumb ) {
		if ( $i === $last ) {
			if ( $args['showCurrent'] ) {
				$html .= '<li><span aria-current="page">' . esc_html( $crumb['name'] ) . '</span></li>';
			}
			continue;
		}
		$html .= '<li><a href="' . esc_url( $crumb['url'] ) . '">' . esc_html( $crumb['name'] ) . '</a></li>';
	}
	if ( '' === $html ) {
		return '';
	}
	wp_enqueue_style( 'goede-hosting-seo' );
	return '<nav ' . $args['wrapper'] . ' aria-label="' . esc_attr__( 'Kruimelpad', 'goede-hosting' ) . '"><ol>' . $html . '</ol></nav>';
}

/**
 * Registers the block, the shortcode and the stylesheet.
 */
function goede_hosting_seo_breadcrumbs_register() {
	wp_register_style( 'goede-hosting-seo', GOEDE_HOSTING_URL . 'assets/css/seo.css', array(), GOEDE_HOSTING_VERSION );
	wp_register_script( 'goede-hosting-seo-blocks', GOEDE_HOSTING_URL . 'assets/js/seo-blocks.js', array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-data' ), GOEDE_HOSTING_VERSION, true );
	register_block_type(
		'goede-hosting/kruimelpad',
		array(
			'api_version'     => 3,
			'title'           => __( 'Kruimelpad', 'goede-hosting' ),
			'description'     => __( 'Laat zien waar de bezoeker is: Home › Bovenliggende pagina › Deze pagina.', 'goede-hosting' ),
			'category'        => 'theme',
			'icon'            => 'arrow-right-alt2',
			'keywords'        => array( 'breadcrumbs', 'kruimels', 'navigatie' ),
			'editor_script'   => 'goede-hosting-seo-blocks',
			'style'           => 'goede-hosting-seo',
			'attributes'      => array(
				'showHome'    => array(
					'type'    => 'boolean',
					'default' => true,
				),
				'showCurrent' => array(
					'type'    => 'boolean',
					'default' => true,
				),
			),
			'supports'        => array(
				'html'       => false,
				'align'      => array( 'wide', 'full' ),
				'color'      => array(
					'text'       => true,
					'background' => false,
					'link'       => true,
				),
				'typography' => array( 'fontSize' => true ),
				'spacing'    => array(
					'margin'  => true,
					'padding' => true,
				),
			),
			'render_callback' => function ( $attributes ) {
				return goede_hosting_seo_breadcrumbs_html(
					array(
						'showHome'    => ! empty( $attributes['showHome'] ),
						'showCurrent' => ! empty( $attributes['showCurrent'] ),
						'wrapper'     => get_block_wrapper_attributes( array( 'class' => 'gh-crumbs' ) ),
					)
				);
			},
		)
	);
	add_shortcode(
		'goedehosting_kruimelpad',
		function () {
			return goede_hosting_seo_breadcrumbs_html();
		}
	);
}
add_action( 'init', 'goede_hosting_seo_breadcrumbs_register' );
