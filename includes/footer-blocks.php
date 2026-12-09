<?php
/**
 * Footer blocks every site can place where it wants (always loaded, not a module):
 *
 * - "Gebouwd door Goede Hosting" (goede-hosting/credit, shortcode [goedehosting_credit]): the link to goedehosting.nl,
 *   opening in a new tab. Inserted locked against removal: it can be moved, deleting it takes a deliberate unlock.
 * - "Sociale media" (goede-hosting/sociale-media, shortcode [goedehosting_sociale_media]): an icon per social profile
 *   in Instellingen > Bedrijfsgegevens (Instagram, YouTube, Facebook, LinkedIn, X, TikTok, Pinterest); other profiles
 *   (Google Bedrijfsprofiel, websites) get no icon.
 *
 * Both render on the server, so the Site Editor shows them as on the site. The plugin's CSS only lays them out; the
 * theme gives them their look (classes goedehosting-credit, gh-social, gh-social-link, gh-social-<platform>).
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * The credit link.
 *
 * @return string HTML.
 */
function goede_hosting_credit_link() {
	return '<a class="goedehosting-credit-link" href="https://goedehosting.nl/" target="_blank" rel="noopener">'
		. esc_html__( 'Gebouwd door Goede Hosting', 'goede-hosting' ) . '</a>';
}

/**
 * Social platforms with an icon: host pattern => slug, label and inner SVG (24x24, stroke = currentColor).
 *
 * @return array<string, array{slug:string, label:string, paths:string}>
 */
function goede_hosting_social_platforms() {
	return array(
		'#(^|\.)instagram\.com$#'           => array(
			'slug'  => 'instagram',
			'label' => 'Instagram',
			'paths' => '<rect x="2.5" y="2.5" width="19" height="19" rx="5"></rect><circle cx="12" cy="12" r="4.2"></circle><path d="M17.4 6.6h.01"></path>',
		),
		'#(^|\.)(youtube\.com|youtu\.be)$#' => array(
			'slug'  => 'youtube',
			'label' => 'YouTube',
			'paths' => '<path d="M22.5 6.4a2.8 2.8 0 0 0-1.9-2C18.9 4 12 4 12 4s-6.9 0-8.6.4a2.8 2.8 0 0 0-1.9 2A29 29 0 0 0 1 12a29 29 0 0 0 .5 5.6 2.8 2.8 0 0 0 1.9 2c1.7.4 8.6.4 8.6.4s6.9 0 8.6-.4a2.8 2.8 0 0 0 1.9-2A29 29 0 0 0 23 12a29 29 0 0 0-.5-5.6z"></path><path d="M9.8 15.3l5.7-3.3-5.7-3.3z"></path>',
		),
		'#(^|\.)(facebook\.com|fb\.com)$#'  => array(
			'slug'  => 'facebook',
			'label' => 'Facebook',
			'paths' => '<path d="M18 2h-3a5 5 0 0 0-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 0 1 1-1h3z"></path>',
		),
		'#(^|\.)linkedin\.com$#'            => array(
			'slug'  => 'linkedin',
			'label' => 'LinkedIn',
			'paths' => '<path d="M16 8a6 6 0 0 1 6 6v7h-4v-7a2 2 0 0 0-4 0v7h-4v-7a6 6 0 0 1 6-6z"></path><rect x="2" y="9" width="4" height="12"></rect><circle cx="4" cy="4" r="2"></circle>',
		),
		'#(^|\.)(x\.com|twitter\.com)$#'    => array(
			'slug'  => 'x',
			'label' => 'X',
			'paths' => '<path d="M4 4h4.5L20 20h-4.5z"></path><path d="M4 20l6.8-7.4M20 4l-6.8 7.4"></path>',
		),
		'#(^|\.)tiktok\.com$#'              => array(
			'slug'  => 'tiktok',
			'label' => 'TikTok',
			'paths' => '<path d="M14 3v11.5a3.5 3.5 0 1 1-3.5-3.5"></path><path d="M14 3c.5 2.6 2.4 4.4 5 4.6"></path>',
		),
		'#(^|\.)pinterest\.[a-z.]+$#'       => array(
			'slug'  => 'pinterest',
			'label' => 'Pinterest',
			'paths' => '<circle cx="12" cy="12" r="9.5"></circle><path d="M10.5 9.5c.4-1.5 1.4-2.2 2.6-2.2 1.7 0 2.9 1.2 2.9 2.9 0 2.2-1.2 4-2.9 4-.9 0-1.5-.6-1.3-1.4M11.3 11l-2.3 10"></path>',
		),
	);
}

/**
 * The profiles (one URL per line) that have an icon, in the order given, one per platform.
 *
 * @param string $profiles Profile URLs, one per line.
 * @return array<int, array{url:string, slug:string, label:string, paths:string}>
 */
function goede_hosting_social_links( $profiles ) {
	$out  = array();
	$seen = array();
	foreach ( preg_split( '/[\r\n]+/', (string) $profiles ) as $line ) {
		$url  = esc_url_raw( trim( $line ), array( 'https', 'http' ) );
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( '' === $host || ! preg_match( '#^https?://#i', $url ) ) {
			continue;
		}
		foreach ( goede_hosting_social_platforms() as $pattern => $platform ) {
			if ( preg_match( $pattern, $host ) ) {
				if ( ! isset( $seen[ $platform['slug'] ] ) ) {
					$seen[ $platform['slug'] ] = true;
					$out[]                     = array( 'url' => $url ) + $platform;
				}
				break;
			}
		}
	}
	return $out;
}

/**
 * The icon list items for the profiles in Bedrijfsgegevens, '' without any.
 *
 * @return string HTML (<li> items).
 */
function goede_hosting_social_items() {
	$profiles = function_exists( 'goede_hosting_company' ) ? goede_hosting_company( 'profiles' ) : '';
	$name     = get_bloginfo( 'name' );
	$items    = '';
	foreach ( goede_hosting_social_links( $profiles ) as $p ) {
		/* translators: 1: company name, 2: platform, e.g. Instagram. */
		$label  = sprintf( __( '%1$s op %2$s (opent in een nieuw tabblad)', 'goede-hosting' ), $name, $p['label'] );
		$items .= sprintf(
			'<li><a class="gh-social-link gh-social-%1$s" href="%2$s" target="_blank" rel="noopener" aria-label="%3$s"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">%4$s</svg></a></li>',
			esc_attr( $p['slug'] ),
			esc_url( $p['url'] ),
			esc_attr( $label ),
			$p['paths'] // Fixed SVG markup from goede_hosting_social_platforms().
		);
	}
	return $items;
}

/**
 * Whether the block is rendered for the editor's preview (ServerSideRender).
 *
 * @return bool
 */
function goede_hosting_footer_blocks_in_editor() {
	return defined( 'REST_REQUEST' ) && REST_REQUEST;
}

/**
 * Render: "Gebouwd door Goede Hosting".
 *
 * @return string
 */
function goede_hosting_render_credit() {
	return '<p ' . get_block_wrapper_attributes( array( 'class' => 'goedehosting-credit' ) ) . '>' . goede_hosting_credit_link() . '</p>';
}

/**
 * Render: "Sociale media".
 *
 * @return string
 */
function goede_hosting_render_social() {
	$items = goede_hosting_social_items();
	if ( '' === $items ) {
		// Nothing on the site; in the editor a hint, so the block can still be found and placed.
		return goede_hosting_footer_blocks_in_editor()
			? '<p ' . get_block_wrapper_attributes( array( 'class' => 'gh-social-empty' ) ) . '>' . esc_html__( 'Sociale media: nog geen profielen met een icoon. Voeg ze toe in Instellingen > Bedrijfsgegevens.', 'goede-hosting' ) . '</p>'
			: '';
	}
	wp_enqueue_style( 'goede-hosting-footer-blocks' );
	return '<ul ' . get_block_wrapper_attributes( array( 'class' => 'gh-social' ) ) . '>' . $items . '</ul>';
}

/**
 * Registers both blocks, their shortcodes, the editor script and the stylesheet.
 */
function goede_hosting_footer_blocks_register() {
	wp_register_style( 'goede-hosting-footer-blocks', GOEDE_HOSTING_URL . 'assets/css/footer-blocks.css', array(), GOEDE_HOSTING_VERSION );
	wp_register_script( 'goede-hosting-footer-blocks', GOEDE_HOSTING_URL . 'assets/js/footer-blocks.js', array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render' ), GOEDE_HOSTING_VERSION, true );
	$supports = array(
		'html'     => false,
		'multiple' => false,
		'color'    => array(
			'text'       => true,
			'background' => false,
			'link'       => true,
		),
		'spacing'  => array( 'margin' => true ),
	);
	register_block_type(
		'goede-hosting/credit',
		array(
			'api_version'     => 3,
			'title'           => __( 'Gebouwd door Goede Hosting', 'goede-hosting' ),
			'description'     => __( 'De vermelding van Goede Hosting, met een link naar goedehosting.nl (opent in een nieuw tabblad). Verplaatsen kan altijd; verwijderen pas na ontgrendelen.', 'goede-hosting' ),
			'category'        => 'theme',
			'icon'            => 'admin-site-alt3',
			'keywords'        => array( 'goede hosting', 'credit', 'footer', 'gebouwd door' ),
			'editor_script'   => 'goede-hosting-footer-blocks',
			'attributes'      => array(
				// Inserted locked against removal (it can be moved; unlocking is a deliberate step).
				'lock' => array(
					'type'    => 'object',
					'default' => array( 'remove' => true ),
				),
			),
			'supports'        => $supports + array( 'typography' => array( 'fontSize' => true ) ),
			'render_callback' => 'goede_hosting_render_credit',
		)
	);
	register_block_type(
		'goede-hosting/sociale-media',
		array(
			'api_version'     => 3,
			'title'           => __( 'Sociale media', 'goede-hosting' ),
			'description'     => __( 'Iconen met links naar de profielen uit Instellingen > Bedrijfsgegevens (Instagram, YouTube, Facebook, LinkedIn, X, TikTok, Pinterest).', 'goede-hosting' ),
			'category'        => 'theme',
			'icon'            => 'share',
			'keywords'        => array( 'social', 'instagram', 'facebook', 'youtube', 'linkedin', 'iconen' ),
			'editor_script'   => 'goede-hosting-footer-blocks',
			'style'           => 'goede-hosting-footer-blocks',
			'supports'        => $supports,
			'render_callback' => 'goede_hosting_render_social',
		)
	);
}
add_action( 'init', 'goede_hosting_footer_blocks_register' );

/**
 * [goedehosting_credit] → the "Gebouwd door Goede Hosting" link.
 *
 * @return string
 */
function goede_hosting_sc_credit() {
	return goede_hosting_credit_link();
}
add_shortcode( 'goedehosting_credit', 'goede_hosting_sc_credit' );

/**
 * [goedehosting_sociale_media] → the icons, '' without profiles.
 *
 * @return string
 */
function goede_hosting_sc_social() {
	$items = goede_hosting_social_items();
	if ( '' === $items ) {
		return '';
	}
	wp_enqueue_style( 'goede-hosting-footer-blocks' );
	return '<ul class="gh-social">' . $items . '</ul>';
}
add_shortcode( 'goedehosting_sociale_media', 'goede_hosting_sc_social' );
