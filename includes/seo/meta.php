<?php
/**
 * SEO module: fields per page / post and per term, and the automatic description.
 *
 * Post meta (editor panel "SEO", for everyone who may edit that post):
 *   _gh_seo_title, _gh_seo_desc, _gh_seo_noindex, _gh_seo_nofollow,
 *   _gh_seo_canonical, _gh_seo_og_title, _gh_seo_og_desc, _gh_seo_og_image,
 *   _gh_seo_schema (page type for the schema), _gh_seo_keyphrase (focus keyphrases, one per line)
 * plus _gh_seo_auto: the automatic description, worked out from the content
 * when the post is saved (read-only in the editor).
 *
 * Term meta (fields on the term edit screen): _gh_seo_title, _gh_seo_desc, _gh_seo_noindex.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Post meta fields: key => type.
 *
 * @return array<string, string>
 */
function goede_hosting_seo_post_fields() {
	return array(
		'_gh_seo_title'     => 'string',
		'_gh_seo_desc'      => 'string',
		'_gh_seo_noindex'   => 'boolean',
		'_gh_seo_nofollow'  => 'boolean',
		'_gh_seo_canonical' => 'string',
		'_gh_seo_og_title'  => 'string',
		'_gh_seo_og_desc'   => 'string',
		'_gh_seo_og_image'  => 'integer',
		'_gh_seo_schema'    => 'string',
		'_gh_seo_keyphrase' => 'string',
		'_gh_seo_profile'   => 'string',
	);
}

/**
 * Fields that can take a page out of search engines or point them elsewhere:
 * only for users with the advanced capability (default: administrators).
 *
 * @return string[]
 */
function goede_hosting_seo_advanced_fields() {
	return array( '_gh_seo_noindex', '_gh_seo_nofollow', '_gh_seo_canonical', '_gh_seo_schema' );
}

/**
 * Whether the current user may change the advanced SEO fields.
 *
 * @return bool
 */
function goede_hosting_seo_can_advanced() {
	return current_user_can( (string) apply_filters( 'goede_hosting_seo_advanced_capability', 'manage_options' ) );
}

/**
 * Page addresses that don't need to score on keyphrases and text length
 * (contact, privacy, terms, thank-you pages …).
 *
 * @return string[]
 */
function goede_hosting_seo_light_slugs() {
	return (array) apply_filters(
		'goede_hosting_seo_light_slugs',
		array( 'contact', 'privacy', 'privacyverklaring', 'privacybeleid', 'privacy-policy', 'cookies', 'cookiebeleid', 'cookieverklaring', 'algemene-voorwaarden', 'voorwaarden', 'disclaimer', 'colofon', 'bedankt', 'dank-je', 'dankjewel', 'thank-you', 'thanks', 'sitemap', 'inloggen', 'account', 'mijn-account', 'winkelwagen', 'afrekenen', 'cart', 'checkout' )
	);
}

/**
 * Analysis profile of a post: 'light' (no keyphrase or length checks) or 'full'.
 *
 * @param WP_Post $post Post.
 * @return string
 */
function goede_hosting_seo_profile( $post ) {
	$own = (string) get_post_meta( $post->ID, '_gh_seo_profile', true );
	if ( in_array( $own, array( 'light', 'full' ), true ) ) {
		return $own;
	}
	$light = in_array( $post->post_name, goede_hosting_seo_light_slugs(), true )
		|| (int) get_option( 'wp_page_for_privacy_policy' ) === $post->ID
		|| 'ContactPage' === get_post_meta( $post->ID, '_gh_seo_schema', true );
	return $light ? 'light' : 'full';
}

/**
 * Registers the post meta for every public post type (late, after the post types).
 */
function goede_hosting_seo_register_meta() {
	foreach ( goede_hosting_seo_post_types() as $type ) {
		foreach ( goede_hosting_seo_post_fields() as $key => $kind ) {
			register_post_meta(
				$type,
				$key,
				array(
					'type'              => $kind,
					'single'            => true,
					'default'           => 'boolean' === $kind ? false : ( 'integer' === $kind ? 0 : '' ),
					// Keyphrases are a site's own strategy: only in the editor (edit context), not public.
					'show_in_rest'      => '_gh_seo_keyphrase' === $key ? array( 'schema' => array( 'context' => array( 'edit' ) ) ) : true,
					'sanitize_callback' => goede_hosting_seo_sanitizer( $key ),
					'auth_callback'     => function ( $allowed, $meta_key, $post_id ) {
						if ( in_array( $meta_key, goede_hosting_seo_advanced_fields(), true ) && ! goede_hosting_seo_can_advanced() ) {
							return false;
						}
						return current_user_can( 'edit_post', $post_id );
					},
				)
			);
		}
		// The automatic description: a read-only REST field (not meta), so the editor
		// shows it but never sends it back when saving.
		register_rest_field(
			$type,
			'gh_seo_auto',
			array(
				'get_callback' => function ( $data ) {
					$post = get_post( (int) $data['id'] );
					return $post && current_user_can( 'edit_post', $post->ID ) ? goede_hosting_seo_post_auto( $post ) : '';
				},
				'schema'       => array(
					'type'     => 'string',
					'context'  => array( 'edit' ),
					'readonly' => true,
				),
			)
		);
	}
}
add_action( 'init', 'goede_hosting_seo_register_meta', 99 );

/**
 * Sanitize callback per field.
 *
 * @param string $key Meta key.
 * @return callable
 */
function goede_hosting_seo_sanitizer( $key ) {
	switch ( $key ) {
		case '_gh_seo_noindex':
		case '_gh_seo_nofollow':
			return 'rest_sanitize_boolean';
		case '_gh_seo_og_image':
			return 'absint';
		case '_gh_seo_profile':
			return function ( $value ) {
				return in_array( (string) $value, array( 'light', 'full' ), true ) ? (string) $value : '';
			};
		case '_gh_seo_schema':
			return function ( $value ) {
				return array_key_exists( (string) $value, goede_hosting_seo_page_types() ) ? (string) $value : '';
			};
		case '_gh_seo_keyphrase':
			return function ( $value ) {
				// Up to five keyphrases, one per line (the first is the main one).
				$lines = array_filter( array_map( 'trim', explode( "\n", sanitize_textarea_field( (string) $value ) ) ) );
				return implode( "\n", array_slice( array_map( fn( $line ) => mb_substr( $line, 0, 80 ), $lines ), 0, 5 ) );
			};
		case '_gh_seo_canonical':
			return function ( $value ) {
				return esc_url_raw( trim( (string) $value ), array( 'https', 'http' ) );
			};
		case '_gh_seo_desc':
		case '_gh_seo_og_desc':
			return function ( $value ) {
				return mb_substr( trim( sanitize_textarea_field( (string) $value ) ), 0, 400 );
			};
		default:
			return function ( $value ) {
				return mb_substr( trim( sanitize_text_field( (string) $value ) ), 0, 200 );
			};
	}
}

// -----------------------------------------------------------------------------
// Automatic description
// -----------------------------------------------------------------------------

/**
 * Description taken from a post: its excerpt, else the first paragraphs of the
 * rendered content (navigation, forms and headings are skipped).
 *
 * @param WP_Post $post Post.
 * @return string Plain text, at most ~155 characters.
 */
function goede_hosting_seo_auto_description( $post ) {
	return goede_hosting_seo_auto_from_html( (string) do_blocks( (string) $post->post_content ), (string) $post->post_excerpt );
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
	preg_match_all( '#<p\b[^>]*>(.*?)</p>#is', $html, $m );
	$text = '';
	foreach ( $m[1] as $paragraph ) {
		$paragraph = trim( wp_strip_all_tags( strip_shortcodes( $paragraph ) ) );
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
 * Works out the automatic description when a post is saved.
 *
 * @param int     $post_id Post ID.
 * @param WP_Post $post    Post.
 */
function goede_hosting_seo_save_auto_description( $post_id, $post ) {
	if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ! in_array( $post->post_type, goede_hosting_seo_post_types(), true ) ) {
		return;
	}
	update_post_meta( $post_id, '_gh_seo_auto', goede_hosting_seo_auto_description( $post ) );
	update_post_meta( $post_id, '_gh_seo_auto_v', strtotime( $post->post_modified_gmt ) . '|' . GOEDE_HOSTING_SEO_AUTO_VERSION );
}
add_action( 'save_post', 'goede_hosting_seo_save_auto_description', 20, 2 );

/**
 * The automatic description of a post (computed once and kept when missing,
 * e.g. for pages saved before the module was on).
 *
 * @param WP_Post $post Post.
 * @return string
 */
function goede_hosting_seo_post_auto( $post ) {
	$stamp = strtotime( $post->post_modified_gmt ) . '|' . GOEDE_HOSTING_SEO_AUTO_VERSION;
	if ( get_post_meta( $post->ID, '_gh_seo_auto_v', true ) === $stamp ) {
		return (string) get_post_meta( $post->ID, '_gh_seo_auto', true );
	}
	$text = goede_hosting_seo_auto_description( $post );
	update_post_meta( $post->ID, '_gh_seo_auto', $text );
	update_post_meta( $post->ID, '_gh_seo_auto_v', $stamp );
	return $text;
}

// -----------------------------------------------------------------------------
// Term fields
// -----------------------------------------------------------------------------

/**
 * Adds the field hooks for every public taxonomy.
 */
function goede_hosting_seo_term_hooks() {
	foreach ( goede_hosting_seo_taxonomies() as $taxonomy ) {
		add_action( $taxonomy . '_edit_form_fields', 'goede_hosting_seo_term_fields', 20 );
	}
}
add_action( 'admin_init', 'goede_hosting_seo_term_hooks' );

/**
 * SEO fields on the term edit screen.
 *
 * @param WP_Term $term Term.
 */
function goede_hosting_seo_term_fields( $term ) {
	wp_nonce_field( 'goede_hosting_seo_term_' . $term->term_id, 'gh_seo_nonce' );
	$title   = (string) get_term_meta( $term->term_id, '_gh_seo_title', true );
	$desc    = (string) get_term_meta( $term->term_id, '_gh_seo_desc', true );
	$noindex = '1' === get_term_meta( $term->term_id, '_gh_seo_noindex', true );
	echo '<tr class="form-field"><th scope="row" colspan="2"><h2 style="margin:0">' . esc_html__( 'SEO', 'goede-hosting' ) . '</h2></th></tr>';
	printf(
		'<tr class="form-field"><th scope="row"><label for="gh-seo-title">%1$s</label></th><td><input type="text" id="gh-seo-title" name="gh_seo_title" value="%2$s" maxlength="200"><p class="description">%3$s</p></td></tr>',
		esc_html__( 'SEO-titel', 'goede-hosting' ),
		esc_attr( $title ),
		esc_html__( 'Leeg: volgens de instellingen in Goede Hosting > SEO.', 'goede-hosting' )
	);
	printf(
		'<tr class="form-field"><th scope="row"><label for="gh-seo-desc">%1$s</label></th><td><textarea id="gh-seo-desc" name="gh_seo_desc" rows="3" maxlength="400">%2$s</textarea><p class="description">%3$s</p></td></tr>',
		esc_html__( 'Metabeschrijving', 'goede-hosting' ),
		esc_textarea( $desc ),
		esc_html__( 'Leeg: de beschrijving van de categorie zelf.', 'goede-hosting' )
	);
	printf(
		'<tr class="form-field"><th scope="row">%1$s</th><td><label><input type="checkbox" name="gh_seo_noindex" value="1"%2$s> %3$s</label></td></tr>',
		esc_html__( 'Zoekmachines', 'goede-hosting' ),
		checked( $noindex, true, false ),
		esc_html__( 'Niet in zoekmachines tonen (noindex)', 'goede-hosting' )
	);
}

/**
 * Saves the term fields (own nonce + capability).
 *
 * @param int $term_id Term ID.
 */
function goede_hosting_seo_save_term( $term_id ) {
	if ( ! isset( $_POST['gh_seo_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['gh_seo_nonce'] ) ), 'goede_hosting_seo_term_' . $term_id ) || ! current_user_can( 'edit_term', $term_id ) ) {
		return;
	}
	$title = isset( $_POST['gh_seo_title'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST['gh_seo_title'] ) ), 0, 200 ) : '';
	$desc  = isset( $_POST['gh_seo_desc'] ) ? mb_substr( sanitize_textarea_field( wp_unslash( $_POST['gh_seo_desc'] ) ), 0, 400 ) : '';
	update_term_meta( $term_id, '_gh_seo_title', $title );
	update_term_meta( $term_id, '_gh_seo_desc', $desc );
	if ( isset( $_POST['gh_seo_noindex'] ) ) {
		update_term_meta( $term_id, '_gh_seo_noindex', '1' );
	} else {
		delete_term_meta( $term_id, '_gh_seo_noindex' );
	}
}
add_action( 'edited_term', 'goede_hosting_seo_save_term' );

/**
 * The editor panel "SEO" (all public post types, also in the site editor's page editing).
 */
function goede_hosting_seo_editor_assets() {
	if ( '' !== goede_hosting_seo_conflict() ) {
		return;
	}
	$s = goede_hosting_seo_settings();
	wp_register_script( 'goede-hosting-seo-analysis', GOEDE_HOSTING_URL . 'assets/js/seo-analysis.js', array(), GOEDE_HOSTING_VERSION, true );
	wp_enqueue_script(
		'goede-hosting-seo-editor',
		GOEDE_HOSTING_URL . 'assets/js/seo-editor.js',
		array( 'wp-plugins', 'wp-element', 'wp-components', 'wp-data', 'wp-core-data', 'wp-block-editor', 'wp-blocks', 'wp-editor', 'wp-api-fetch', 'goede-hosting-seo-analysis' ),
		GOEDE_HOSTING_VERSION,
		true
	);
	$image = goede_hosting_seo_image( (int) $s['image'] );
	wp_add_inline_script(
		'goede-hosting-seo-editor',
		'window.goedeHostingSeo = ' . wp_json_encode(
			array(
				'postTypes'    => goede_hosting_seo_post_types(),
				'siteName'     => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				'tagline'      => wp_specialchars_decode( get_bloginfo( 'description' ), ENT_QUOTES ),
				'sep'          => $s['sep'],
				'singleTitle'  => $s['titles']['single'],
				'homeTitle'    => $s['titles']['home'],
				'homeDesc'     => '' !== trim( (string) $s['home_desc'] ) ? goede_hosting_seo_fill( $s['home_desc'] ) : '',
				'frontPageId'  => 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0,
				'homeUrl'      => home_url( '/' ),
				'defaultImage' => $image['url'] ?? '',
				'pageTypes'    => goede_hosting_seo_page_types(),
				'advanced'     => goede_hosting_seo_can_advanced(),
				'lightSlugs'   => goede_hosting_seo_light_slugs(),
				'privacyId'    => (int) get_option( 'wp_page_for_privacy_policy' ),
				'overviewUrl'  => current_user_can( 'manage_options' ) ? admin_url( 'admin.php?page=goede-hosting-seo-overview' ) : '',
			)
		) . ';',
		'before'
	);
}
add_action( 'enqueue_block_editor_assets', 'goede_hosting_seo_editor_assets' );
