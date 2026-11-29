<?php
/**
 * Forms: build forms in the block editor and place them anywhere.
 *
 *  - Post type gh_formulier (Goede Hosting > Formulieren). Its editor is the form
 *    builder: drag "Formulierveld" blocks in, set type, label, options and
 *    conditions in the sidebar; "Volgende stap" splits the form into steps;
 *    headings and paragraphs are shown as they are.
 *  - Block "Goede Hosting Formulier" (and [goedehosting_formulier id="…"]) shows a
 *    form on a page.
 *  - Form settings (sidebar, panel "Formulier"): button text, confirmation text
 *    and, for administrators, the recipient.
 *
 * The field definitions are read from the saved form post on every request and
 * every submission, so the browser can never add or change fields.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/** Post type of forms. */
const GOEDE_HOSTING_FORMULIER = 'gh_formulier';

/** Form settings that decide where data goes: set and read by administrators only. */
const GOEDE_HOSTING_FORM_ADMIN_META = array( 'gh_form_recipient', 'gh_form_notifications', 'gh_form_redirect_url', 'gh_form_webhook_url' );

require_once __DIR__ . '/class-goede-hosting-forms-rest-controller.php';

/**
 * Registers the post type, its settings and the blocks.
 */
function goede_hosting_forms_register() {
	register_post_type(
		GOEDE_HOSTING_FORMULIER,
		array(
			'labels'                => array(
				'name'               => __( 'Formulieren', 'goede-hosting' ),
				'singular_name'      => __( 'Formulier', 'goede-hosting' ),
				'menu_name'          => __( 'Formulieren', 'goede-hosting' ),
				'all_items'          => __( 'Formulieren', 'goede-hosting' ),
				'add_new'            => __( 'Nieuw formulier', 'goede-hosting' ),
				'add_new_item'       => __( 'Nieuw formulier', 'goede-hosting' ),
				'edit_item'          => __( 'Formulier bewerken', 'goede-hosting' ),
				'new_item'           => __( 'Nieuw formulier', 'goede-hosting' ),
				'search_items'       => __( 'Formulieren zoeken', 'goede-hosting' ),
				'not_found'          => __( 'Nog geen formulieren.', 'goede-hosting' ),
				'not_found_in_trash' => __( 'Geen formulieren in de prullenbak.', 'goede-hosting' ),
				'item_published'     => __( 'Formulier gepubliceerd.', 'goede-hosting' ),
				'item_updated'       => __( 'Formulier bijgewerkt.', 'goede-hosting' ),
			),
			'public'                => false,
			'publicly_queryable'    => false,
			'exclude_from_search'   => true,
			'show_ui'               => true,
			'show_in_menu'          => 'goede-hosting',
			'show_in_nav_menus'     => false,
			'show_in_admin_bar'     => false,
			'show_in_rest'          => true,
			'rest_base'             => 'gh-formulieren',
			'rest_controller_class' => 'Goede_Hosting_Forms_REST_Controller',
			// 'custom-fields' is needed for the settings in the REST data; its old box is removed.
			'supports'              => array( 'title', 'editor', 'revisions', 'custom-fields' ),
			'has_archive'           => false,
			'rewrite'               => false,
			'query_var'             => false,
			'can_export'            => true,
			'delete_with_user'      => false,
			// Editors and administrators (the same rights as for pages).
			'capability_type'       => 'page',
			'map_meta_cap'          => true,
			'template'              => goede_hosting_forms_default_template(),
		)
	);

	$meta = array(
		'gh_form_button'        => array( 'sanitize_text_field', 'edit_pages' ),
		'gh_form_success'       => array( 'sanitize_textarea_field', 'edit_pages' ),
		// Everything that decides where data goes: administrators only (also to read,
		// see goede_hosting_form_rest_hide_admin_meta()).
		'gh_form_recipient'     => array( 'sanitize_email', 'manage_options' ),
		'gh_form_notifications' => array( 'goede_hosting_form_sanitize_notifications', 'manage_options' ),
		'gh_form_redirect_url'  => array( 'goede_hosting_form_sanitize_redirect_url', 'manage_options' ),
		'gh_form_webhook_url'   => array( 'goede_hosting_form_sanitize_webhook_url', 'manage_options' ),
	);
	foreach ( $meta as $key => $def ) {
		register_post_meta(
			GOEDE_HOSTING_FORMULIER,
			$key,
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '',
				'show_in_rest'      => array(
					'schema' => array(
						'type'    => 'string',
						'context' => array( 'edit' ),
					),
				),
				'sanitize_callback' => $def[0],
				'auth_callback'     => function () use ( $def ) {
					return current_user_can( $def[1] );
				},
			)
		);
	}
	register_post_meta(
		GOEDE_HOSTING_FORMULIER,
		'gh_form_redirect_page',
		array(
			'type'              => 'integer',
			'single'            => true,
			'default'           => 0,
			'show_in_rest'      => array(
				'schema' => array(
					'type'    => 'integer',
					'context' => array( 'edit' ),
				),
			),
			'sanitize_callback' => 'absint',
			'auth_callback'     => function () {
				return current_user_can( 'edit_pages' );
			},
		)
	);

	$version = GOEDE_HOSTING_VERSION;
	wp_register_style( 'goede-hosting-forms', GOEDE_HOSTING_URL . 'assets/css/forms.css', array(), $version );
	wp_register_script( 'goede-hosting-forms', GOEDE_HOSTING_URL . 'assets/js/forms.js', array(), $version, array( 'in_footer' => true ) );
	wp_register_script(
		'goede-hosting-forms-editor',
		GOEDE_HOSTING_URL . 'assets/js/forms-editor.js',
		array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-data', 'wp-core-data', 'wp-server-side-render', 'wp-i18n', 'wp-plugins', 'wp-editor' ),
		$version,
		true
	);
	wp_add_inline_script(
		'goede-hosting-forms-editor',
		'window.goedeHostingForms = ' . wp_json_encode(
			array(
				'types'      => goede_hosting_form_field_types(),
				'operators'  => goede_hosting_form_logic_operators(),
				'extensions' => goede_hosting_form_allowed_extensions(),
				'reserved'   => goede_hosting_form_reserved_keys(),
				'maxUpload'  => goede_hosting_form_max_upload_mb(),
				'canMail'    => current_user_can( 'manage_options' ),
				'postType'   => GOEDE_HOSTING_FORMULIER,
				'newUrl'     => admin_url( 'post-new.php?post_type=' . GOEDE_HOSTING_FORMULIER ),
				'templates'  => goede_hosting_form_templates(),
				'tags'       => array( '{veld:naam}', '{alle_velden}', '{formulier}', '{pagina}', '{datum}', '{inzending}' ),
			)
		) . ';',
		'before'
	);

	$field_attrs = array(
		'type'        => array(
			'type'    => 'string',
			'default' => 'text',
		),
		'label'       => array(
			'type'    => 'string',
			'default' => '',
		),
		'key'         => array(
			'type'    => 'string',
			'default' => '',
		),
		'required'    => array(
			'type'    => 'boolean',
			'default' => false,
		),
		'placeholder' => array(
			'type'    => 'string',
			'default' => '',
		),
		'help'        => array(
			'type'    => 'string',
			'default' => '',
		),
		'options'     => array(
			'type'    => 'string',
			'default' => '',
		),
		'default'     => array(
			'type'    => 'string',
			'default' => '',
		),
		'min'         => array(
			'type'    => 'string',
			'default' => '',
		),
		'max'         => array(
			'type'    => 'string',
			'default' => '',
		),
		'width'       => array(
			'type'    => 'string',
			'default' => 'full',
		),
		'accept'      => array(
			'type'    => 'string',
			'default' => '',
		),
		'maxSize'     => array(
			'type'    => 'number',
			'default' => 5,
		),
		'summary'     => array(
			'type'    => 'boolean',
			'default' => false,
		),
		'logic'       => array(
			'type'    => 'object',
			'default' => array(),
		),
	);
	register_block_type(
		'goede-hosting/veld',
		array(
			'api_version'     => 3,
			'title'           => __( 'Formulierveld', 'goede-hosting' ),
			'description'     => __( 'Eén veld van een formulier: tekst, e-mail, keuzes, datum, bestand, toestemming …', 'goede-hosting' ),
			'category'        => 'widgets',
			'icon'            => 'feedback',
			'editor_script'   => 'goede-hosting-forms-editor',
			'editor_style'    => 'goede-hosting-forms',
			'attributes'      => $field_attrs,
			'supports'        => array(
				'html'     => false,
				'reusable' => false,
			),
			'render_callback' => '__return_empty_string',
		)
	);
	register_block_type(
		'goede-hosting/stap',
		array(
			'api_version'     => 3,
			'title'           => __( 'Volgende stap', 'goede-hosting' ),
			'description'     => __( 'Splitst het formulier: de velden hierna komen op een volgende stap.', 'goede-hosting' ),
			'category'        => 'widgets',
			'icon'            => 'controls-forward',
			'editor_script'   => 'goede-hosting-forms-editor',
			'editor_style'    => 'goede-hosting-forms',
			'attributes'      => array(
				'label' => array(
					'type'    => 'string',
					'default' => '',
				),
			),
			'supports'        => array(
				'html'     => false,
				'reusable' => false,
			),
			'render_callback' => '__return_empty_string',
		)
	);
	register_block_type(
		'goede-hosting/formulier',
		array(
			'api_version'     => 3,
			'title'           => __( 'Goede Hosting Formulier', 'goede-hosting' ),
			'description'     => __( 'Toont een formulier uit Goede Hosting > Formulieren.', 'goede-hosting' ),
			'category'        => 'widgets',
			'icon'            => 'forms',
			'editor_script'   => 'goede-hosting-forms-editor',
			'editor_style'    => 'goede-hosting-forms',
			'attributes'      => array(
				'formId' => array(
					'type'    => 'number',
					'default' => 0,
				),
			),
			'supports'        => array( 'html' => false ),
			'render_callback' => 'goede_hosting_forms_render_block',
		)
	);
	add_shortcode( 'goedehosting_formulier', 'goede_hosting_forms_shortcode' );
}
add_action( 'init', 'goede_hosting_forms_register' );

/**
 * The settings only administrators may change are not in the REST data for
 * anyone else either (editors don't see those panels; an absent value is not
 * sent back on save, so their saves keep working).
 *
 * @param WP_REST_Response $response Response.
 * @return WP_REST_Response
 */
function goede_hosting_form_rest_hide_admin_meta( $response ) {
	if ( ! current_user_can( 'manage_options' ) && isset( $response->data['meta'] ) && is_array( $response->data['meta'] ) ) {
		$response->data['meta'] = array_diff_key( $response->data['meta'], array_flip( GOEDE_HOSTING_FORM_ADMIN_META ) );
	}
	return $response;
}
add_filter( 'rest_prepare_' . GOEDE_HOSTING_FORMULIER, 'goede_hosting_form_rest_hide_admin_meta' );

/**
 * The administrators' form settings count as protected meta: never listed in the
 * "Custom fields" box (where editors could read the webhook URL) or editable there.
 *
 * @param bool   $is_protected Protected so far.
 * @param string $key          Meta key.
 * @return bool
 */
function goede_hosting_form_protect_meta( $is_protected, $key ) {
	return $is_protected || in_array( $key, GOEDE_HOSTING_FORM_ADMIN_META, true );
}
add_filter( 'is_protected_meta', 'goede_hosting_form_protect_meta', 10, 2 );

/**
 * No "Custom fields" box on forms at all: the settings have their own panels.
 */
function goede_hosting_form_remove_custom_fields_box() {
	remove_meta_box( 'postcustom', GOEDE_HOSTING_FORMULIER, 'normal' );
}
add_action( 'add_meta_boxes_' . GOEDE_HOSTING_FORMULIER, 'goede_hosting_form_remove_custom_fields_box', 99 );

/**
 * Starting fields of a new form.
 *
 * @return array Block template.
 */
function goede_hosting_forms_default_template() {
	return array(
		array(
			'goede-hosting/veld',
			array(
				'type'     => 'text',
				'label'    => __( 'Naam', 'goede-hosting' ),
				'key'      => 'naam',
				'required' => true,
				'summary'  => false,
			),
		),
		array(
			'goede-hosting/veld',
			array(
				'type'     => 'email',
				'label'    => __( 'E-mail', 'goede-hosting' ),
				'key'      => 'email',
				'required' => true,
			),
		),
		array(
			'goede-hosting/veld',
			array(
				'type'     => 'textarea',
				'label'    => __( 'Bericht', 'goede-hosting' ),
				'key'      => 'bericht',
				'required' => true,
			),
		),
	);
}

/**
 * In the form editor only form blocks, headings, paragraphs and separators.
 *
 * @param bool|string[]           $allowed Allowed block names.
 * @param WP_Block_Editor_Context $context Editor context.
 * @return bool|string[]
 */
function goede_hosting_forms_allowed_blocks( $allowed, $context ) {
	$in_form = isset( $context->post ) && $context->post instanceof WP_Post && GOEDE_HOSTING_FORMULIER === $context->post->post_type;
	if ( $in_form ) {
		return array( 'goede-hosting/veld', 'goede-hosting/stap', 'core/heading', 'core/paragraph', 'core/separator', 'core/list', 'core/list-item' );
	}
	// Elsewhere (pages, the site editor) the field and step blocks are not offered.
	if ( true === $allowed ) {
		$allowed = array_keys( WP_Block_Type_Registry::get_instance()->get_all_registered() );
	}
	return is_array( $allowed ) ? array_values( array_diff( $allowed, array( 'goede-hosting/veld', 'goede-hosting/stap' ) ) ) : $allowed;
}
add_filter( 'allowed_block_types_all', 'goede_hosting_forms_allowed_blocks', 10, 2 );

/**
 * The field blocks only make sense inside a form.
 */
function goede_hosting_forms_editor_assets() {
	wp_enqueue_script( 'goede-hosting-forms-editor' );
	wp_enqueue_style( 'goede-hosting-forms' );
}
add_action( 'enqueue_block_editor_assets', 'goede_hosting_forms_editor_assets' );

// -----------------------------------------------------------------------------
// Reading a form
// -----------------------------------------------------------------------------

/**
 * A form post that can be shown and submitted (published, our post type).
 *
 * @param int $form_id Post ID.
 * @return WP_Post|null
 */
function goede_hosting_form_post( $form_id ) {
	$post = $form_id ? get_post( (int) $form_id ) : null;
	return $post instanceof WP_Post && GOEDE_HOSTING_FORMULIER === $post->post_type && 'publish' === $post->post_status ? $post : null;
}

/**
 * Items of a form in order: fields, steps and text blocks.
 *
 * @param int $form_id Form post ID.
 * @return array{fields: array<string, array>, items: array} items: array( kind field|step|html, key|label|html ).
 */
function goede_hosting_form_structure( $form_id ) {
	static $cache = array();
	$form_id      = (int) $form_id;
	if ( isset( $cache[ $form_id ] ) ) {
		return $cache[ $form_id ];
	}
	$post   = goede_hosting_form_post( $form_id );
	$raw    = array();
	$items  = array();
	$blocks = $post ? parse_blocks( $post->post_content ) : array();
	foreach ( $blocks as $block ) {
		$name = $block['blockName'] ?? '';
		$a    = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		if ( 'goede-hosting/veld' === $name ) {
			$label = trim( (string) ( $a['label'] ?? '' ) );
			$key   = sanitize_key( (string) ( $a['key'] ?? '' ) );
			if ( '' === $key ) {
				$key = sanitize_key( remove_accents( $label ) );
			}
			if ( '' === $key ) {
				$key = 'veld';
			}
			$base = $key;
			for ( $n = 2; isset( $raw[ $key ] ); $n++ ) {
				$key = $base . '-' . $n;
			}
			$type        = (string) ( $a['type'] ?? 'text' );
			$raw[ $key ] = array(
				'label'        => '' !== $label ? $label : $key,
				'type'         => $type,
				'required'     => ! empty( $a['required'] ),
				'placeholder'  => (string) ( $a['placeholder'] ?? '' ),
				'help'         => (string) ( $a['help'] ?? '' ),
				'options'      => (string) ( $a['options'] ?? '' ),
				'default'      => (string) ( $a['default'] ?? '' ),
				'min'          => (string) ( $a['min'] ?? '' ),
				'max'          => (string) ( $a['max'] ?? '' ),
				'width'        => (string) ( $a['width'] ?? 'full' ),
				'accept'       => (string) ( $a['accept'] ?? '' ),
				'max_size'     => isset( $a['maxSize'] ) ? (float) $a['maxSize'] : 5,
				'summary'      => ! empty( $a['summary'] ),
				'logic'        => is_array( $a['logic'] ?? null ) ? $a['logic'] : array(),
				'autocomplete' => goede_hosting_form_guess_autocomplete( $type, $key ),
			);
			$items[]     = array(
				'kind' => 'field',
				'key'  => $key,
			);
		} elseif ( 'goede-hosting/stap' === $name ) {
			$items[] = array(
				'kind'  => 'step',
				'label' => (string) ( $a['label'] ?? '' ),
			);
		} elseif ( in_array( $name, array( 'core/heading', 'core/paragraph', 'core/separator', 'core/list' ), true ) ) {
			// Written by editors (edit_pages); still limited to post HTML.
			$items[] = array(
				'kind' => 'html',
				'html' => wp_kses_post( render_block( $block ) ),
			);
		}
	}
	$fields = goede_hosting_form_normalize_fields( $raw );
	// Drop items of fields the normaliser refused.
	$items             = array_values(
		array_filter(
			$items,
			function ( $item ) use ( $fields ) {
				return 'field' !== $item['kind'] || isset( $fields[ $item['key'] ] );
			}
		)
	);
	$cache[ $form_id ] = array(
		'fields' => $fields,
		'items'  => $items,
	);
	return $cache[ $form_id ];
}

/**
 * Normalised fields of a form.
 *
 * @param int $form_id Form post ID.
 * @return array<string, array>
 */
function goede_hosting_form_fields( $form_id ) {
	return goede_hosting_form_structure( $form_id )['fields'];
}

/**
 * Autocomplete hint for common fields (helps people fill in forms quickly).
 *
 * @param string $type Field type.
 * @param string $key  Field key.
 * @return string
 */
function goede_hosting_form_guess_autocomplete( $type, $key ) {
	if ( 'email' === $type ) {
		return 'email';
	}
	if ( 'tel' === $type ) {
		return 'tel';
	}
	if ( 'url' === $type ) {
		return 'url';
	}
	$map = array(
		'naam'       => 'name',
		'voornaam'   => 'given-name',
		'achternaam' => 'family-name',
		'bedrijf'    => 'organization',
		'postcode'   => 'postal-code',
		'plaats'     => 'address-level2',
		'woonplaats' => 'address-level2',
		'adres'      => 'street-address',
	);
	return 'text' === $type && isset( $map[ $key ] ) ? $map[ $key ] : '';
}

/**
 * Settings of a form.
 *
 * @param int $form_id Form post ID.
 * @return array{button: string, success: string, recipient: string}
 */
function goede_hosting_form_settings( $form_id ) {
	return array(
		'button'    => (string) get_post_meta( $form_id, 'gh_form_button', true ),
		'success'   => (string) get_post_meta( $form_id, 'gh_form_success', true ),
		'recipient' => sanitize_email( (string) get_post_meta( $form_id, 'gh_form_recipient', true ) ),
	);
}

// -----------------------------------------------------------------------------
// Showing a form
// -----------------------------------------------------------------------------

/**
 * Block render callback.
 *
 * @param array $attributes Block attributes.
 * @return string
 */
function goede_hosting_forms_render_block( $attributes ) {
	return goede_hosting_form( isset( $attributes['formId'] ) ? (int) $attributes['formId'] : 0 );
}

/**
 * Shortcode [goedehosting_formulier id="123"].
 *
 * @param array $atts Attributes.
 * @return string
 */
function goede_hosting_forms_shortcode( $atts ) {
	$atts = shortcode_atts( array( 'id' => 0 ), $atts, 'goedehosting_formulier' );
	return goede_hosting_form( absint( $atts['id'] ) );
}

/**
 * HTML of a form (template goede-hosting/form.php in the theme, else the plugin's).
 *
 * @param int $form_id Form post ID.
 * @return string
 */
function goede_hosting_form( $form_id ) {
	$form = goede_hosting_form_post( $form_id );
	if ( ! $form ) {
		return current_user_can( 'edit_pages' ) ? '<p class="gh-form__missing">' . esc_html__( 'Kies een gepubliceerd formulier in de blokinstellingen.', 'goede-hosting' ) . '</p>' : '';
	}
	$structure = goede_hosting_form_structure( $form->ID );
	if ( ! $structure['fields'] ) {
		return '';
	}
	$settings = goede_hosting_form_settings( $form->ID );
	$data     = goede_hosting_contact_form_data(
		array(
			'button_text'  => $settings['button'],
			'success_text' => $settings['success'],
			'id'           => 'formulier-' . $form->ID,
			'form_id'      => $form->ID,
		)
	);

	// Steps: the items between "Volgende stap" blocks.
	$steps = array(
		array(
			'label' => '',
			'items' => array(),
		),
	);
	foreach ( $structure['items'] as $item ) {
		if ( 'step' === $item['kind'] ) {
			if ( $steps[ count( $steps ) - 1 ]['items'] ) {
				$steps[] = array(
					'label' => $item['label'],
					'items' => array(),
				);
			}
			continue;
		}
		$steps[ count( $steps ) - 1 ]['items'][] = $item;
	}
	$data['steps']     = $steps;
	$data['has_files'] = (bool) wp_list_filter( $structure['fields'], array( 'type' => 'file' ) );
	$data['logic']     = array_filter( wp_list_pluck( $structure['fields'], 'logic' ) );

	if ( apply_filters( 'goede_hosting_form_css', true, $form->ID ) ) {
		wp_enqueue_style( 'goede-hosting-forms' );
	}
	wp_enqueue_script( 'goede-hosting-forms' );
	return goede_hosting_render_template( 'form.php', $data );
}

/**
 * Sanitises the redirect URL after sending (http/https only).
 *
 * @param mixed $value Raw value.
 * @return string
 */
function goede_hosting_form_sanitize_redirect_url( $value ) {
	return esc_url_raw( trim( (string) $value ), array( 'https', 'http' ) );
}

/**
 * A form with a webhook URL always gets a secret (generated on save). The secret
 * is not in the REST data at all; administrators see it in the box "Webhook".
 *
 * @param WP_Post $post Saved form.
 */
function goede_hosting_form_ensure_webhook_secret( $post ) {
	if ( '' !== (string) get_post_meta( $post->ID, 'gh_form_webhook_url', true ) && '' === (string) get_post_meta( $post->ID, '_gh_form_webhook_secret', true ) ) {
		update_post_meta( $post->ID, '_gh_form_webhook_secret', wp_generate_password( 40, false, false ) );
	}
}
add_action( 'rest_after_insert_' . GOEDE_HOSTING_FORMULIER, 'goede_hosting_form_ensure_webhook_secret' );

/**
 * Box "Webhook" (administrators): the signing secret, and a new one on request.
 *
 * @param WP_Post $post Form.
 */
function goede_hosting_form_webhook_box_register( $post ) {
	if ( current_user_can( 'manage_options' ) ) {
		add_meta_box( 'goede-hosting-webhook', __( 'Webhook', 'goede-hosting' ), 'goede_hosting_form_webhook_box', GOEDE_HOSTING_FORMULIER, 'normal', 'low' );
	}
	unset( $post );
}
add_action( 'add_meta_boxes_' . GOEDE_HOSTING_FORMULIER, 'goede_hosting_form_webhook_box_register' );

/**
 * The webhook box.
 *
 * @param WP_Post $post Form.
 */
function goede_hosting_form_webhook_box( $post ) {
	$url    = (string) get_post_meta( $post->ID, 'gh_form_webhook_url', true );
	$secret = (string) get_post_meta( $post->ID, '_gh_form_webhook_secret', true );
	wp_nonce_field( 'goede_hosting_webhook_' . $post->ID, 'gh_webhook_nonce' );
	echo '<p>' . esc_html__( 'Stel het webhook-adres in bij Formulier in de zijbalk. Elk verzoek is ondertekend: header X-GoedeHosting-Signature = sha256=HMAC-SHA256("<X-GoedeHosting-Timestamp>.<body>", sleutel).', 'goede-hosting' ) . '</p>';
	if ( '' === $url ) {
		echo '<p class="description">' . esc_html__( 'Nog geen webhook-adres ingesteld.', 'goede-hosting' ) . '</p>';
		return;
	}
	printf(
		'<p><label for="gh-webhook-secret"><strong>%1$s</strong></label><br><input type="text" readonly class="large-text code" id="gh-webhook-secret" value="%2$s" onclick="this.select()"></p><p><label><input type="checkbox" name="gh_webhook_new_secret" value="1"> %3$s</label></p>',
		esc_html__( 'Sleutel', 'goede-hosting' ),
		esc_attr( '' !== $secret ? $secret : __( '(wordt gemaakt bij opslaan)', 'goede-hosting' ) ),
		esc_html__( 'Nieuwe sleutel maken bij opslaan (de oude werkt dan niet meer)', 'goede-hosting' )
	);
}

/**
 * Saves the webhook box (nonce + capability).
 *
 * @param int $post_id Form ID.
 */
function goede_hosting_form_webhook_box_save( $post_id ) {
	if ( ! isset( $_POST['gh_webhook_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['gh_webhook_nonce'] ) ), 'goede_hosting_webhook_' . $post_id ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( isset( $_POST['gh_webhook_new_secret'] ) || '' === (string) get_post_meta( $post_id, '_gh_form_webhook_secret', true ) ) {
		update_post_meta( $post_id, '_gh_form_webhook_secret', wp_generate_password( 40, false, false ) );
	}
}
add_action( 'save_post_' . GOEDE_HOSTING_FORMULIER, 'goede_hosting_form_webhook_box_save' );
