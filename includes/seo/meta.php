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
		'_gh_seo_src'       => 'string',
	);
}

/**
 * Where the values of a post came from, for the fields that were not typed by a
 * user: key => "import:yoast", "import:rankmath", "pakket", "wijzigingen" (an SEO
 * change file) or "auto:<hash>" (a copied automatic text). A field without a marker and with a value is the
 * user's own; an empty field is automatic.
 *
 * @param int    $id   Object ID.
 * @param string $kind 'post' or 'term'.
 * @return array<string, string>
 */
function goede_hosting_seo_sources( $id, $kind = 'post' ) {
	$raw  = 'post' === $kind ? get_post_meta( $id, '_gh_seo_src', true ) : get_term_meta( $id, '_gh_seo_src', true );
	$data = json_decode( (string) $raw, true );
	return is_array( $data ) ? $data : array();
}

/**
 * Records (or clears, with '') where a field's value came from.
 *
 * @param int    $id     Object ID.
 * @param string $key    Meta key.
 * @param string $source Source marker, '' to clear.
 * @param string $kind   'post' or 'term'.
 */
function goede_hosting_seo_set_source( $id, $key, $source, $kind = 'post' ) {
	$sources = goede_hosting_seo_sources( $id, $kind );
	if ( '' === $source ) {
		unset( $sources[ $key ] );
	} else {
		$sources[ $key ] = $source;
	}
	$value = $sources ? wp_json_encode( $sources ) : '';
	if ( 'post' === $kind ) {
		'' === $value ? delete_post_meta( $id, '_gh_seo_src' ) : update_post_meta( $id, '_gh_seo_src', $value );
	} else {
		'' === $value ? delete_term_meta( $id, '_gh_seo_src' ) : update_term_meta( $id, '_gh_seo_src', $value );
	}
}

/**
 * SEO fields of a page from a content package ("seo" per page in manifest.json):
 * title, description, keyphrases (string or list), social title and description.
 * Only empty fields are filled unless overwriting; they are marked "pakket".
 * The admin-only fields (noindex, canonical …) are never taken from a package.
 *
 * @param int   $post_id   Post ID.
 * @param array $fields    Fields from the package.
 * @param bool  $overwrite Overwrite existing values.
 * @return int Number of fields set.
 */
function goede_hosting_seo_apply_page_fields( $post_id, $fields, $overwrite = false ) {
	$map  = array(
		'title'          => '_gh_seo_title',
		'description'    => '_gh_seo_desc',
		'keyphrase'      => '_gh_seo_keyphrase',
		'keyphrases'     => '_gh_seo_keyphrase',
		'og_title'       => '_gh_seo_og_title',
		'og_description' => '_gh_seo_og_desc',
	);
	$done = 0;
	foreach ( $map as $name => $key ) {
		if ( ! isset( $fields[ $name ] ) ) {
			continue;
		}
		$value = is_array( $fields[ $name ] ) ? implode( "\n", array_map( 'strval', array_filter( $fields[ $name ], 'is_scalar' ) ) ) : ( is_scalar( $fields[ $name ] ) ? (string) $fields[ $name ] : '' );
		$clean = call_user_func( goede_hosting_seo_sanitizer( $key ), $value );
		if ( '' === $clean || ( ! $overwrite && '' !== (string) get_post_meta( $post_id, $key, true ) ) ) {
			continue;
		}
		update_post_meta( $post_id, $key, $clean );
		goede_hosting_seo_set_source( $post_id, $key, 'pakket' );
		++$done;
	}
	return $done;
}

/**
 * A keyphrase suggestion from a title: lower case, at most four words, without
 * small words at the ends. Used when a page has no keyphrase of its own.
 *
 * @param string $title Title.
 * @return string
 */
function goede_hosting_seo_suggest_keyphrase( $title ) {
	$words = preg_split( '/\s+/u', trim( (string) preg_replace( '/[^\p{L}\p{N}\s-]+/u', ' ', mb_strtolower( wp_strip_all_tags( (string) $title ) ) ) ) );
	$stop  = array( 'de', 'het', 'een', 'en', 'van', 'voor', 'met', 'over', 'bij', 'je', 'jouw', 'uw', 'onze', 'ons', 'in', 'op' );
	$words = array_values( array_filter( (array) $words, 'strlen' ) );
	while ( $words && in_array( $words[0], $stop, true ) ) {
		array_shift( $words );
	}
	while ( $words && in_array( end( $words ), $stop, true ) ) {
		array_pop( $words );
	}
	return implode( ' ', array_slice( $words, 0, 4 ) );
}

/**
 * The automatic keyphrase of a post: from its title; for a front page called
 * "Home" or "Start", from the site's tagline or name instead.
 *
 * @param WP_Post     $post  Post.
 * @param string|null $title Title to use instead of the saved one (editor).
 * @return string
 */
function goede_hosting_seo_auto_keyphrase( $post, $title = null ) {
	$title = null === $title ? (string) get_the_title( $post ) : (string) $title;
	$front = 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $post->ID;
	if ( $front && in_array( mb_strtolower( trim( $title ) ), array( '', 'home', 'homepage', 'start', 'welkom', 'voorpagina' ), true ) ) {
		$tagline = wp_specialchars_decode( (string) get_bloginfo( 'description' ), ENT_QUOTES );
		$title   = '' !== trim( $tagline ) ? $tagline : wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
	}
	return goede_hosting_seo_suggest_keyphrase( $title );
}

/**
 * The keyphrases of a post: its own, else the automatic one from the title.
 *
 * @param WP_Post $post Post.
 * @return array{phrases: string[], automatic: bool}
 */
function goede_hosting_seo_keyphrases( $post ) {
	$own = array_values( array_filter( array_map( 'trim', explode( "\n", (string) get_post_meta( $post->ID, '_gh_seo_keyphrase', true ) ) ), 'strlen' ) );
	if ( $own ) {
		return array(
			'phrases'   => $own,
			'automatic' => false,
		);
	}
	$auto = goede_hosting_seo_auto_keyphrase( $post );
	return array(
		'phrases'   => '' !== $auto ? array( $auto ) : array(),
		'automatic' => true,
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
 * Whether a given user may change the advanced SEO fields.
 *
 * @param int $user_id User ID.
 * @return bool
 */
function goede_hosting_seo_user_can_advanced( $user_id ) {
	return $user_id > 0 && user_can( $user_id, (string) apply_filters( 'goede_hosting_seo_advanced_capability', 'manage_options' ) );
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
		|| 'ContactPage' === goede_hosting_seo_page_type( $post );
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
					'show_in_rest'      => in_array( $key, array( '_gh_seo_keyphrase', '_gh_seo_src' ), true ) ? array( 'schema' => array( 'context' => array( 'edit' ) ) ) : true,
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
		case '_gh_seo_src':
			return function ( $value ) {
				$data = json_decode( (string) $value, true );
				$out  = array();
				foreach ( is_array( $data ) ? $data : array() as $key => $source ) {
					if ( is_string( $key ) && 0 === strpos( $key, '_gh_seo_' ) && preg_match( '/^(import:(yoast|rankmath)|pakket|wijzigingen|auto:[a-f0-9]{8})$/', (string) $source ) ) {
						$out[ $key ] = (string) $source;
					}
				}
				return $out ? wp_json_encode( $out ) : '';
			};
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
	// The same rendering as the editor's analysis, so both show the same text.
	return goede_hosting_seo_auto_from_html( goede_hosting_seo_render( $post ), (string) $post->post_excerpt );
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
	// Out of date on a visitor's request: the stored text now, a fresh one from cron
	// (working it out renders the whole page a second time and writes to the database).
	$visitor = ! is_admin() && ! wp_doing_cron() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST );
	if ( $visitor && metadata_exists( 'post', $post->ID, '_gh_seo_auto' ) ) {
		if ( ! wp_next_scheduled( 'goede_hosting_seo_refresh_auto', array( $post->ID ) ) ) {
			wp_schedule_single_event( time(), 'goede_hosting_seo_refresh_auto', array( $post->ID ) );
		}
		return (string) get_post_meta( $post->ID, '_gh_seo_auto', true );
	}
	$text = goede_hosting_seo_auto_description( $post );
	update_post_meta( $post->ID, '_gh_seo_auto', $text );
	update_post_meta( $post->ID, '_gh_seo_auto_v', $stamp );
	return $text;
}

/**
 * Cron: works out the automatic description of one post again.
 *
 * @param int $post_id Post ID.
 */
function goede_hosting_seo_refresh_auto( $post_id ) {
	$post = get_post( (int) $post_id );
	if ( $post ) {
		goede_hosting_seo_post_auto( $post );
	}
}
add_action( 'goede_hosting_seo_refresh_auto', 'goede_hosting_seo_refresh_auto' );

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
	foreach ( array(
		'_gh_seo_title' => $title,
		'_gh_seo_desc'  => $desc,
	) as $key => $value ) {
		$old = (string) get_term_meta( $term_id, $key, true );
		if ( '' === $value ) {
			delete_term_meta( $term_id, $key );
		} else {
			update_term_meta( $term_id, $key, $value );
		}
		if ( $old !== $value ) {
			goede_hosting_seo_set_source( $term_id, $key, '', 'term' ); // Changed by hand: own value now.
		}
	}
	if ( goede_hosting_seo_can_advanced() ) {
		if ( isset( $_POST['gh_seo_noindex'] ) ) {
			update_term_meta( $term_id, '_gh_seo_noindex', '1' );
		} else {
			delete_term_meta( $term_id, '_gh_seo_noindex' );
		}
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
				'analysis'     => function_exists( 'goede_hosting_seo_analysis_routes' ),
				'limits'       => goede_hosting_seo_limits(),
				'widthTable'   => goede_hosting_seo_width_table(),
				'advanced'     => goede_hosting_seo_can_advanced(),
				'lightSlugs'   => goede_hosting_seo_light_slugs(),
				'privacyId'    => (int) get_option( 'wp_page_for_privacy_policy' ),
				'overviewUrl'  => current_user_can( goede_hosting_seo_capability() ) ? admin_url( 'admin.php?page=goede-hosting-seo-overview' ) : '',
			)
		) . ';',
		'before'
	);
}
add_action( 'enqueue_block_editor_assets', 'goede_hosting_seo_editor_assets' );

/**
 * Page types that can be chosen per page (editor panel SEO).
 *
 * @return array<string, string> schema.org type => label ('' = automatic).
 */
function goede_hosting_seo_page_types() {
	return array(
		''               => __( 'Automatisch', 'goede-hosting' ),
		'WebPage'        => __( 'Gewone pagina', 'goede-hosting' ),
		'AboutPage'      => __( 'Over ons', 'goede-hosting' ),
		'ContactPage'    => __( 'Contact', 'goede-hosting' ),
		'FAQPage'        => __( 'Veelgestelde vragen', 'goede-hosting' ),
		'CollectionPage' => __( 'Overzicht', 'goede-hosting' ),
	);
}

/**
 * The page type of a post: chosen per page, else recognised from its address or
 * content (contact page, about page, FAQ with at least three questions).
 *
 * @param WP_Post $post     Post.
 * @param string  $fallback Type when nothing is recognised.
 * @return string schema.org type.
 */
function goede_hosting_seo_page_type( $post, $fallback = 'WebPage' ) {
	$own = (string) get_post_meta( $post->ID, '_gh_seo_schema', true );
	if ( '' !== $own && array_key_exists( $own, goede_hosting_seo_page_types() ) ) {
		return $own;
	}
	$auto = goede_hosting_seo_page_type_auto( $post );
	return '' !== $auto ? $auto : $fallback;
}

/**
 * The recognised page type ('' when nothing fits).
 *
 * @param WP_Post     $post    Post.
 * @param string|null $slug    Address to use instead of the saved one (editor).
 * @param string|null $content Content to use instead of the saved one (editor).
 * @return string
 */
function goede_hosting_seo_page_type_auto( $post, $slug = null, $content = null ) {
	$slug    = null === $slug ? (string) $post->post_name : (string) $slug;
	$content = null === $content ? (string) $post->post_content : (string) $content;
	$slugs   = (array) apply_filters(
		'goede_hosting_seo_page_type_slugs',
		array(
			'ContactPage' => array( 'contact', 'contact-opnemen', 'neem-contact-op', 'contactgegevens' ),
			'AboutPage'   => array( 'over-ons', 'over', 'over-mij', 'wie-zijn-wij', 'about', 'about-us', 'ons-team', 'team' ),
			'FAQPage'     => array( 'faq', 'veelgestelde-vragen', 'vragen' ),
		)
	);
	foreach ( $slugs as $type => $list ) {
		if ( in_array( $slug, (array) $list, true ) ) {
			return $type;
		}
	}
	if ( preg_match( '#<!-- wp:(goede-hosting/(contact-form|formulier)|goedehosting/contact-form)\b#', $content ) ) {
		return 'ContactPage';
	}
	if ( substr_count( $content, '<!-- wp:details' ) >= 3 ) {
		return 'FAQPage';
	}
	return '';
}
