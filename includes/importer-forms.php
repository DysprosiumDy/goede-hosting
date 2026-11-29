<?php
/**
 * Importer: forms (Goede Hosting > Formulieren) from a content package.
 *
 * The manifest.json of a package can hold "forms": a list of
 *   { "key": "contact", "slug": "contact", "title": "Contact",
 *     "button": "Verzend", "success": "Bedankt! …",
 *     "fields": [ { "key": "naam", "label": "Naam", "type": "text", "required": true,
 *                   "placeholder": "…", "help": "…", "options": "a\nb", "default": "",
 *                   "width": "full|half", "summary": true }, … ] }
 * Only structured fields: the importer writes the "Formulierveld" blocks itself, so
 * a package can't bring HTML into a form. Where data goes (recipient, notifications,
 * webhook, external redirect) never comes from a package: that stays per site, set
 * by an administrator.
 *
 * A form is found by its slug. New: created. Unchanged since the last import:
 * updated. Changed by hand (fields, button or confirmation): left alone.
 * Needs the module "contact-form"; without it, forms are skipped with a warning.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and checks the forms of a manifest.
 *
 * @param array $manifest Decoded manifest.json.
 * @return array|WP_Error key => form.
 */
function goede_hosting_importer_read_forms( $manifest ) {
	$list = isset( $manifest['forms'] ) && is_array( $manifest['forms'] ) ? $manifest['forms'] : array();
	if ( count( $list ) > 20 ) {
		return new WP_Error( 'goedehosting_import_form', __( 'manifest.json bevat te veel formulieren (meer dan 20).', 'goede-hosting' ) );
	}
	$widths = array( 'full', 'half' );
	$forms  = array();
	foreach ( $list as $item ) {
		$key   = is_array( $item ) && isset( $item['key'] ) && is_string( $item['key'] ) ? $item['key'] : '';
		$slug  = is_array( $item ) && isset( $item['slug'] ) && is_string( $item['slug'] ) ? $item['slug'] : '';
		$title = is_array( $item ) && isset( $item['title'] ) && is_string( $item['title'] ) ? sanitize_text_field( $item['title'] ) : '';
		if ( '' === $key || sanitize_key( $key ) !== $key || isset( $forms[ $key ] ) || '' === $slug || sanitize_title( $slug ) !== $slug || '' === $title ) {
			/* translators: %s: form key */
			return new WP_Error( 'goedehosting_import_form', sprintf( __( 'Ongeldig of dubbel formulier in manifest.json: %s', 'goede-hosting' ), sanitize_text_field( $key ) ) );
		}
		$fields = array();
		foreach ( isset( $item['fields'] ) && is_array( $item['fields'] ) ? array_slice( $item['fields'], 0, 50 ) : array() as $field ) {
			if ( ! is_array( $field ) || ! isset( $field['label'] ) || ! is_string( $field['label'] ) ) {
				continue;
			}
			$type     = isset( $field['type'] ) && is_string( $field['type'] ) ? sanitize_key( $field['type'] ) : 'text';
			$fields[] = array(
				'type'        => $type,
				'label'       => mb_substr( sanitize_text_field( $field['label'] ), 0, 200 ),
				'key'         => isset( $field['key'] ) && is_string( $field['key'] ) ? sanitize_key( $field['key'] ) : '',
				'required'    => ! empty( $field['required'] ),
				'placeholder' => isset( $field['placeholder'] ) && is_string( $field['placeholder'] ) ? mb_substr( sanitize_text_field( $field['placeholder'] ), 0, 200 ) : '',
				'help'        => isset( $field['help'] ) && is_string( $field['help'] ) ? mb_substr( sanitize_text_field( $field['help'] ), 0, 300 ) : '',
				'options'     => isset( $field['options'] ) && is_string( $field['options'] ) ? mb_substr( sanitize_textarea_field( $field['options'] ), 0, 3000 ) : '',
				'default'     => isset( $field['default'] ) && is_string( $field['default'] ) ? mb_substr( sanitize_text_field( $field['default'] ), 0, 200 ) : '',
				'width'       => isset( $field['width'] ) && in_array( $field['width'], $widths, true ) ? $field['width'] : 'full',
				'summary'     => ! empty( $field['summary'] ),
			);
		}
		if ( ! $fields ) {
			/* translators: %s: form key */
			return new WP_Error( 'goedehosting_import_form', sprintf( __( 'Formulier "%s" heeft geen velden.', 'goede-hosting' ), $key ) );
		}
		$forms[ $key ] = array(
			'key'     => $key,
			'slug'    => $slug,
			'title'   => $title,
			'button'  => isset( $item['button'] ) && is_string( $item['button'] ) ? mb_substr( sanitize_text_field( $item['button'] ), 0, 100 ) : '',
			'success' => isset( $item['success'] ) && is_string( $item['success'] ) ? mb_substr( sanitize_textarea_field( $item['success'] ), 0, 1000 ) : '',
			'fields'  => $fields,
		);
	}
	return $forms;
}

/**
 * Block markup of a form: one "Formulierveld" block per field.
 *
 * @param array $form Package form.
 * @return string
 */
function goede_hosting_importer_form_markup( $form ) {
	$types  = function_exists( 'goede_hosting_form_field_types' ) ? array_keys( goede_hosting_form_field_types() ) : array( 'text' );
	$blocks = array();
	foreach ( $form['fields'] as $field ) {
		$attrs    = array_filter(
			array(
				'type'        => in_array( $field['type'], $types, true ) ? $field['type'] : 'text',
				'label'       => $field['label'],
				'key'         => $field['key'],
				'required'    => $field['required'],
				'placeholder' => $field['placeholder'],
				'help'        => $field['help'],
				'options'     => $field['options'],
				'default'     => $field['default'],
				'width'       => 'half' === $field['width'] ? 'half' : '',
				'summary'     => $field['summary'],
			)
		);
		$blocks[] = serialize_block(
			array(
				'blockName'    => 'goede-hosting/veld',
				'attrs'        => $attrs,
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);
	}
	return implode( "\n\n", $blocks );
}

/**
 * Fingerprint of what the import controls of a form: its fields, button and confirmation.
 *
 * @param string $content Block markup.
 * @param string $button  Button text.
 * @param string $success Confirmation text.
 * @return string
 */
function goede_hosting_importer_form_hash( $content, $button, $success ) {
	return sha1( $content . "\n" . $button . "\n" . $success );
}

/**
 * What the import will do with a form: create, update, same or manual.
 *
 * @param array $form Package form.
 * @return array action, post (WP_Post|null).
 */
function goede_hosting_importer_form_action( $form ) {
	$post = defined( 'GOEDE_HOSTING_FORMULIER' ) ? get_page_by_path( $form['slug'], OBJECT, GOEDE_HOSTING_FORMULIER ) : null;
	if ( ! $post instanceof WP_Post || 'trash' === $post->post_status ) {
		return array(
			'action' => 'create',
			'post'   => null,
		);
	}
	$now    = goede_hosting_importer_form_hash( $post->post_content, (string) get_post_meta( $post->ID, 'gh_form_button', true ), (string) get_post_meta( $post->ID, 'gh_form_success', true ) );
	$stored = (string) get_post_meta( $post->ID, '_goedehosting_import_hash', true );
	if ( '' === $stored || ! hash_equals( $stored, $now ) ) {
		$action = 'manual';
	} else {
		$new    = goede_hosting_importer_form_hash( goede_hosting_importer_form_markup( $form ), $form['button'], $form['success'] );
		$action = hash_equals( $now, $new ) ? 'same' : 'update';
	}
	return array(
		'action' => $action,
		'post'   => $post,
	);
}

/**
 * Imports the forms of a package.
 *
 * @param array $forms  key => form.
 * @param array $result Import result (forms and warnings are added).
 * @return array
 */
function goede_hosting_importer_run_forms( $forms, $result ) {
	if ( ! $forms ) {
		return $result;
	}
	if ( ! defined( 'GOEDE_HOSTING_FORMULIER' ) ) {
		$result['warnings'][] = __( 'De formulieren uit het pakket zijn overgeslagen: de module Formulieren staat uit.', 'goede-hosting' );
		return $result;
	}
	foreach ( $forms as $form ) {
		$plan = goede_hosting_importer_form_action( $form );
		if ( 'manual' === $plan['action'] || 'same' === $plan['action'] ) {
			$result['forms'][] = array(
				'title'  => $form['title'],
				'id'     => $plan['post']->ID,
				'action' => $plan['action'],
			);
			continue;
		}
		$content = goede_hosting_importer_form_markup( $form );
		$data    = array(
			'post_type'    => GOEDE_HOSTING_FORMULIER,
			'post_status'  => 'publish',
			'post_title'   => $form['title'],
			'post_name'    => $form['slug'],
			'post_content' => $content,
		);
		if ( $plan['post'] ) {
			$data['ID'] = $plan['post']->ID;
			$id         = wp_update_post( wp_slash( $data ), true );
		} else {
			$id = wp_insert_post( wp_slash( $data ), true );
		}
		if ( is_wp_error( $id ) || ! $id ) {
			/* translators: 1: form title, 2: error message */
			$result['errors'][] = sprintf( __( 'Formulier "%1$s" kon niet worden opgeslagen: %2$s', 'goede-hosting' ), $form['title'], is_wp_error( $id ) ? $id->get_error_message() : '' );
			continue;
		}
		$id = (int) $id;
		update_post_meta( $id, 'gh_form_button', $form['button'] );
		update_post_meta( $id, 'gh_form_success', $form['success'] );
		$saved = get_post( $id );
		update_post_meta( $id, '_goedehosting_import_hash', goede_hosting_importer_form_hash( $saved ? $saved->post_content : $content, $form['button'], $form['success'] ) );
		update_post_meta( $id, '_goedehosting_import_key', $form['key'] );
		$result['forms'][] = array(
			'title'  => $form['title'],
			'id'     => $id,
			'action' => $plan['action'],
		);
	}
	return $result;
}

/**
 * Labels of the actions, for the preview (what will happen) and the result (what happened).
 *
 * @param bool $done For the result.
 * @return array<string, string>
 */
function goede_hosting_importer_form_labels( $done = false ) {
	return array(
		'create' => $done ? __( 'aangemaakt', 'goede-hosting' ) : __( 'aanmaken', 'goede-hosting' ),
		'update' => $done ? __( 'bijgewerkt', 'goede-hosting' ) : __( 'bijwerken', 'goede-hosting' ),
		'same'   => __( 'ongewijzigd', 'goede-hosting' ),
		'manual' => __( 'handmatig gewijzigd, blijft staan', 'goede-hosting' ),
	);
}
