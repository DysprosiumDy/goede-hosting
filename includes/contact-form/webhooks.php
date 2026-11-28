<?php
/**
 * Forms: webhooks. After a submission the form can POST the answers as JSON to a
 * URL (Zapier, Make, n8n, a CRM …). Set per form by an administrator: the URL
 * (https only) and a secret that signs every request.
 *
 * Request: POST, Content-Type application/json, headers
 *   X-GoedeHosting-Event:     inzending
 *   X-GoedeHosting-Timestamp: Unix time
 *   X-GoedeHosting-Signature: sha256=<HMAC-SHA256 of "<timestamp>.<body>" with the secret>
 * Body: { event, form: {id, title}, entry: {id}, submitted_at, page, fields: {key: {label, value}},
 * files: {key: name} }. File contents and download links are never sent.
 *
 * Sent in the background (WP-Cron, right after the submission) with
 * wp_safe_remote_post(), which refuses local and private network addresses. The
 * result is shown in the submission; a failed request is tried once more after
 * five minutes.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/** Cron hook that sends one webhook. */
const GOEDE_HOSTING_WEBHOOK_CRON = 'goede_hosting_form_webhook';

/**
 * Sanitises a webhook URL: https only, else ''.
 *
 * @param mixed $value Raw value.
 * @return string
 */
function goede_hosting_form_sanitize_webhook_url( $value ) {
	$url = esc_url_raw( trim( (string) $value ), array( 'https' ) );
	return '' !== $url && wp_http_validate_url( $url ) ? $url : '';
}

/**
 * Schedules the webhook of a stored submission (when its form has one).
 *
 * @param int $entry_id Submission ID.
 * @param int $form_id  Form post ID.
 */
function goede_hosting_form_queue_webhook( $entry_id, $form_id ) {
	if ( ! $entry_id || ! $form_id || '' === (string) get_post_meta( $form_id, 'gh_form_webhook_url', true ) ) {
		return;
	}
	update_post_meta( $entry_id, '_gh_webhook', __( 'Wordt verstuurd …', 'goede-hosting' ) );
	wp_schedule_single_event( time(), GOEDE_HOSTING_WEBHOOK_CRON, array( (int) $entry_id, 1 ) );
}

/**
 * Builds the webhook body of a submission.
 *
 * @param int $entry_id Submission ID.
 * @return array
 */
function goede_hosting_form_webhook_payload( $entry_id ) {
	$form_id = (int) get_post_meta( $entry_id, '_gh_formulier', true );
	$fields  = array();
	foreach ( goede_hosting_inzending_fields( $entry_id ) as $key => $label ) {
		$fields[ $key ] = array(
			'label' => $label,
			'value' => goede_hosting_inzending_meta( $entry_id, $key ),
		);
	}
	$files = array();
	foreach ( goede_hosting_form_entry_files( $entry_id ) as $key => $file ) {
		$files[ $key ] = is_array( $file ) ? (string) ( $file['name'] ?? '' ) : '';
	}
	return array(
		'event'        => 'inzending',
		'form'         => array(
			'id'    => $form_id,
			'title' => wp_specialchars_decode( get_the_title( $form_id ), ENT_QUOTES ),
		),
		'entry'        => array( 'id' => (int) $entry_id ),
		'submitted_at' => (string) get_post_time( 'c', true, $entry_id ),
		'page'         => goede_hosting_inzending_meta( $entry_id, 'pagina' ),
		'fields'       => $fields,
		'files'        => (object) $files,
	);
}

/**
 * Sends the webhook of a submission (cron callback).
 *
 * @param int $entry_id Submission ID.
 * @param int $attempt  1 or 2.
 */
function goede_hosting_form_send_webhook( $entry_id, $attempt = 1 ) {
	$entry_id = (int) $entry_id;
	if ( GOEDE_HOSTING_INZENDING !== get_post_type( $entry_id ) ) {
		return;
	}
	$form_id = (int) get_post_meta( $entry_id, '_gh_formulier', true );
	$url     = $form_id ? (string) get_post_meta( $form_id, 'gh_form_webhook_url', true ) : '';
	$secret  = $form_id ? (string) get_post_meta( $form_id, '_gh_form_webhook_secret', true ) : '';
	if ( '' === $url || '' === $secret ) {
		return;
	}
	$body = (string) wp_json_encode( goede_hosting_form_webhook_payload( $entry_id ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	$time = (string) time();

	$response = wp_safe_remote_post(
		$url,
		array(
			'timeout'     => 10,
			'redirection' => 0,
			'headers'     => array(
				'Content-Type'             => 'application/json; charset=utf-8',
				'User-Agent'               => 'GoedeHosting-Formulieren/' . GOEDE_HOSTING_VERSION,
				'X-GoedeHosting-Event'     => 'inzending',
				'X-GoedeHosting-Timestamp' => $time,
				'X-GoedeHosting-Signature' => 'sha256=' . hash_hmac( 'sha256', $time . '.' . $body, $secret ),
			),
			'body'        => $body,
		)
	);
	$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
	$ok       = $code >= 200 && $code < 300;
	$note     = $ok
		/* translators: 1: HTTP status, 2: date/time. */
		? sprintf( __( 'Verstuurd (%1$d) op %2$s', 'goede-hosting' ), $code, wp_date( 'Y-m-d H:i' ) )
		/* translators: 1: HTTP status or error, 2: attempt number. */
		: sprintf( __( 'Mislukt (%1$s), poging %2$d', 'goede-hosting' ), is_wp_error( $response ) ? $response->get_error_message() : (string) $code, (int) $attempt );
	update_post_meta( $entry_id, '_gh_webhook', $note );
	if ( ! $ok && $attempt < 2 ) {
		wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, GOEDE_HOSTING_WEBHOOK_CRON, array( $entry_id, 2 ) );
	}
}
add_action( GOEDE_HOSTING_WEBHOOK_CRON, 'goede_hosting_form_send_webhook', 10, 2 );
