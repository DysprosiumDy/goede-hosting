<?php
/**
 * Forms: notifications (e-mails after a submission) and confirmations (what the
 * visitor sees afterwards).
 *
 * Notifications (form setting gh_form_notifications, administrators only, because
 * they decide where mail goes): up to five, each with recipients, subject, message
 * and an optional Reply-To field. Variables in subject and message:
 *   {veld:<naam>}  one answer           {alle_velden}  every answer
 *   {formulier}    title of the form    {pagina}       page it was sent from
 *   {datum}        date and time        {inzending}    link to the submission (admin)
 * A recipient can be {veld:<naam>} of an e-mail field (a confirmation to the
 * sender); per-IP and site-wide limits keep that from being abused.
 * Without notifications the form sends the standard mail, as the contact form does.
 *
 * Confirmation: a message (default), a page (editors) or an external URL
 * (administrators only).
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/** Most notifications per form, recipients per notification. */
const GOEDE_HOSTING_FORM_MAX_NOTIFICATIONS = 5;
const GOEDE_HOSTING_FORM_MAX_RECIPIENTS    = 5;

/**
 * Sanitises the notifications setting (JSON string in, JSON string out).
 *
 * @param mixed $value Raw value.
 * @return string
 */
function goede_hosting_form_sanitize_notifications( $value ) {
	$list = is_string( $value ) ? json_decode( $value, true ) : $value;
	$out  = array();
	foreach ( is_array( $list ) ? array_slice( $list, 0, GOEDE_HOSTING_FORM_MAX_NOTIFICATIONS ) : array() as $n ) {
		if ( ! is_array( $n ) ) {
			continue;
		}
		$to = array();
		foreach ( preg_split( '/[\s,;]+/', (string) ( $n['to'] ?? '' ) ) as $address ) {
			if ( preg_match( '/^\{veld:([a-z0-9_-]+)\}$/', $address, $m ) ) {
				$to[] = '{veld:' . $m[1] . '}';
			} elseif ( is_email( $address ) ) {
				$to[] = sanitize_email( $address );
			}
		}
		$out[] = array(
			'to'       => implode( ', ', array_slice( array_unique( $to ), 0, GOEDE_HOSTING_FORM_MAX_RECIPIENTS ) ),
			'subject'  => substr( sanitize_text_field( (string) ( $n['subject'] ?? '' ) ), 0, 200 ),
			'message'  => substr( sanitize_textarea_field( (string) ( $n['message'] ?? '' ) ), 0, 5000 ),
			'reply_to' => sanitize_key( (string) ( $n['reply_to'] ?? '' ) ),
		);
	}
	return (string) wp_json_encode( $out );
}

/**
 * Notifications of a form.
 *
 * @param int $form_id Form post ID.
 * @return array
 */
function goede_hosting_form_notifications( $form_id ) {
	$list = json_decode( (string) get_post_meta( $form_id, 'gh_form_notifications', true ), true );
	return is_array( $list ) ? $list : array();
}

/**
 * Plain text of all answers (for {alle_velden} and the standard mail).
 *
 * @param array $values key => text.
 * @param array $fields Normalised fields that were shown.
 * @return string
 */
function goede_hosting_form_all_fields_text( $values, $fields ) {
	$lines = array();
	$long  = array();
	foreach ( $fields as $key => $field ) {
		$value = wp_specialchars_decode( (string) ( $values[ $key ] ?? '' ), ENT_QUOTES );
		if ( '' === $value || 'hidden' === $field['type'] ) {
			// Only what the visitor actually filled in.
			continue;
		}
		if ( 'textarea' === $field['type'] ) {
			$long[] = '';
			$long[] = $field['label'] . ':';
			$long[] = $value;
		} else {
			$lines[] = $field['label'] . ': ' . $value;
		}
	}
	return implode( "\n", array_merge( $lines, $long ) );
}

/**
 * Replaces the variables in a notification text.
 *
 * @param string $text     Text with {…} variables.
 * @param array  $context  values, fields, form_id, source, entry_id.
 * @param bool   $one_line For subjects: no line breaks at all.
 * @return string
 */
function goede_hosting_form_replace_tags( $text, $context, $one_line = false ) {
	$values = $context['values'];
	$fields = $context['fields'];
	$tags   = array(
		'{alle_velden}' => goede_hosting_form_all_fields_text( $values, $fields ),
		'{formulier}'   => $context['form_id'] ? wp_specialchars_decode( get_the_title( $context['form_id'] ), ENT_QUOTES ) : __( 'Contactformulier', 'goede-hosting' ),
		'{pagina}'      => (string) $context['source'],
		'{datum}'       => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ),
		'{inzending}'   => $context['entry_id'] ? admin_url( 'post.php?post=' . (int) $context['entry_id'] . '&action=edit' ) : '',
	);
	$text   = strtr( (string) $text, $tags );
	$text   = (string) preg_replace_callback(
		'/\{veld:([a-z0-9_-]+)\}/',
		function ( $m ) use ( $values ) {
			return wp_specialchars_decode( (string) ( $values[ $m[1] ] ?? '' ), ENT_QUOTES );
		},
		$text
	);
	// Subjects end up in a mail header: never a line break (CR/LF header injection).
	return $one_line ? trim( (string) preg_replace( '/[\r\n\t]+/', ' ', $text ) ) : $text;
}

/**
 * Sends the notifications of a form post. Without notifications: the standard
 * mail to the form's recipient.
 *
 * @param array $context values, fields, form_id, source, entry_id, recipient.
 * @return string[] Addresses a mail went to (empty when none went out).
 */
function goede_hosting_form_send_notifications( $context ) {
	$notifications = $context['form_id'] ? goede_hosting_form_notifications( $context['form_id'] ) : array();
	if ( ! $notifications ) {
		return goede_hosting_contact_send_mail( $context['values'], $context['fields'], $context['recipient'], $context['entry_id'], $context['source'] ) ? array( $context['recipient'] ) : array();
	}
	$sent_to = array();
	foreach ( $notifications as $n ) {
		$to = array();
		foreach ( array_filter( array_map( 'trim', explode( ',', (string) $n['to'] ) ) ) as $address ) {
			if ( preg_match( '/^\{veld:([a-z0-9_-]+)\}$/', $address, $m ) ) {
				// Only e-mail fields can be a recipient.
				$field   = $context['fields'][ $m[1] ] ?? null;
				$address = $field && 'email' === $field['type'] ? (string) ( $context['values'][ $m[1] ] ?? '' ) : '';
			}
			if ( is_email( $address ) ) {
				$to[] = $address;
			}
		}
		if ( ! $to ) {
			continue;
		}
		$subject = '' !== $n['subject'] ? $n['subject'] : '{formulier}: ' . goede_hosting_contact_summary( $context['values'], $context['fields'] );
		$message = '' !== $n['message'] ? $n['message'] : "{alle_velden}\n\n{pagina}";
		$headers = array( 'Content-Type: text/plain; charset=UTF-8' );
		$from    = goede_hosting_contact_from_header();
		if ( '' !== $from ) {
			$headers[] = $from;
		}
		$reply = $n['reply_to'];
		if ( '' !== $reply && isset( $context['fields'][ $reply ] ) && 'email' === $context['fields'][ $reply ]['type'] && is_email( $context['values'][ $reply ] ?? '' ) ) {
			$headers[] = 'Reply-To: ' . $context['values'][ $reply ];
		}
		$to = array_slice( array_unique( $to ), 0, GOEDE_HOSTING_FORM_MAX_RECIPIENTS );
		if ( wp_mail( $to, goede_hosting_form_replace_tags( $subject, $context, true ), goede_hosting_form_replace_tags( $message, $context ), $headers ) ) {
			$sent_to = array_merge( $sent_to, $to );
		}
	}
	return array_values( array_unique( $sent_to ) );
}

/**
 * Where to send the visitor after a successful submission of a form post: an
 * external URL (set by an administrator), a page, or '' (back to the form with
 * the confirmation message).
 *
 * @param int $form_id Form post ID.
 * @return string Unescaped URL or ''.
 */
function goede_hosting_form_confirmation_url( $form_id ) {
	if ( ! $form_id ) {
		return '';
	}
	$url = esc_url_raw( (string) get_post_meta( $form_id, 'gh_form_redirect_url', true ), array( 'https', 'http' ) );
	if ( '' !== $url ) {
		return $url;
	}
	$page = (int) get_post_meta( $form_id, 'gh_form_redirect_page', true );
	if ( $page && 'publish' === get_post_status( $page ) ) {
		return (string) get_permalink( $page );
	}
	return '';
}
