<?php
/**
 * Forms: extra spam protection, on top of the honeypot, minimum fill time and
 * rate limits every form already has. Settings in Inzendingen > Instellingen:
 *
 *  - CAPTCHA: Cloudflare Turnstile or hCaptcha (site key + secret key from the
 *    provider). Checked on the server for every form; a failed check sends the
 *    visitor back with their answers.
 *  - Akismet (only when the Akismet plugin is active and switched on here): the
 *    answers and the visitor's IP address go to Akismet for a check. Mention
 *    this in the privacy statement before switching it on.
 *  - Block lists: words in any answer, and e-mail domains.
 *
 * Messages that Akismet or a block list catches get the normal confirmation (so
 * spammers learn nothing) but are not stored, mailed or sent to a webhook; the
 * settings page shows how many were stopped.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Spam settings: option => array( sanitize callback, default ).
 *
 * @return array
 */
function goede_hosting_spam_options() {
	return array(
		'goede_hosting_captcha'          => array( 'goede_hosting_spam_sanitize_provider', '' ),
		'goede_hosting_captcha_site_key' => array( 'sanitize_text_field', '' ),
		'goede_hosting_captcha_secret'   => array( 'goede_hosting_spam_sanitize_secret', '' ),
		'goede_hosting_akismet'          => array( 'goede_hosting_spam_sanitize_bool', '' ),
		'goede_hosting_spam_words'       => array( 'sanitize_textarea_field', '' ),
		'goede_hosting_spam_domains'     => array( 'sanitize_textarea_field', '' ),
	);
}

/**
 * Registers the spam settings in the Inzendingen settings group.
 */
function goede_hosting_spam_register_settings() {
	foreach ( goede_hosting_spam_options() as $option => $def ) {
		register_setting(
			'goede_hosting_contact',
			$option,
			array(
				'type'              => 'string',
				'sanitize_callback' => $def[0],
				'default'           => $def[1],
				'show_in_rest'      => false,
			)
		);
	}
}
add_action( 'admin_init', 'goede_hosting_spam_register_settings' );

/**
 * Sanitises the CAPTCHA provider.
 *
 * @param mixed $value Raw value.
 * @return string '', 'turnstile' or 'hcaptcha'.
 */
function goede_hosting_spam_sanitize_provider( $value ) {
	return in_array( $value, array( 'turnstile', 'hcaptcha' ), true ) ? $value : '';
}

/**
 * Keeps the stored secret when the field is left empty (it is never shown).
 *
 * @param mixed $value Raw value.
 * @return string
 */
function goede_hosting_spam_sanitize_secret( $value ) {
	$value = trim( sanitize_text_field( (string) $value ) );
	return '' === $value ? (string) get_option( 'goede_hosting_captcha_secret', '' ) : $value;
}

/**
 * Sanitises a checkbox.
 *
 * @param mixed $value Raw value.
 * @return string '1' or ''.
 */
function goede_hosting_spam_sanitize_bool( $value ) {
	return '1' === (string) $value ? '1' : '';
}

/**
 * The active CAPTCHA (provider + keys), or null when off or incomplete.
 *
 * @return array{provider: string, site_key: string, secret: string}|null
 */
function goede_hosting_captcha() {
	$provider = (string) get_option( 'goede_hosting_captcha', '' );
	$site_key = (string) get_option( 'goede_hosting_captcha_site_key', '' );
	$secret   = (string) get_option( 'goede_hosting_captcha_secret', '' );
	if ( '' === $provider || '' === $site_key || '' === $secret ) {
		return null;
	}
	return array(
		'provider' => $provider,
		'site_key' => $site_key,
		'secret'   => $secret,
	);
}

/**
 * The CAPTCHA widget for a form (and its script), '' when off.
 *
 * @return string HTML.
 */
function goede_hosting_captcha_widget() {
	$captcha = goede_hosting_captcha();
	if ( ! $captcha ) {
		return '';
	}
	if ( 'turnstile' === $captcha['provider'] ) {
		wp_enqueue_script( 'goede-hosting-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js', array(), null, array( 'strategy' => 'defer' ) ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- the provider serves its own current version.
		return '<div class="gh-form__captcha cf-turnstile" data-sitekey="' . esc_attr( $captcha['site_key'] ) . '" data-response-field-name="gh_captcha" data-appearance="interaction-only"></div>';
	}
	wp_enqueue_script( 'goede-hosting-hcaptcha', 'https://js.hcaptcha.com/1/api.js', array(), null, array( 'strategy' => 'defer' ) ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- idem.
	return '<div class="gh-form__captcha h-captcha" data-sitekey="' . esc_attr( $captcha['site_key'] ) . '"></div>';
}

/**
 * Checks the CAPTCHA answer with the provider. True when off.
 *
 * @return bool
 */
function goede_hosting_captcha_passes() {
	$captcha = goede_hosting_captcha();
	if ( ! $captcha ) {
		return true;
	}
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- the handler verified the nonce first.
	$field = 'turnstile' === $captcha['provider'] ? 'gh_captcha' : 'h-captcha-response';
	$token = isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) : '';
	// phpcs:enable
	if ( '' === $token || strlen( $token ) > 4096 ) {
		return false;
	}
	$url      = 'turnstile' === $captcha['provider'] ? 'https://challenges.cloudflare.com/turnstile/v0/siteverify' : 'https://api.hcaptcha.com/siteverify';
	$response = wp_safe_remote_post(
		$url,
		array(
			'timeout' => 8,
			'body'    => array(
				'secret'   => $captcha['secret'],
				'response' => $token,
			),
		)
	);
	if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
		return false;
	}
	$data = json_decode( wp_remote_retrieve_body( $response ), true );
	return is_array( $data ) && ! empty( $data['success'] );
}

/**
 * Whether a valid submission is spam by the block lists or Akismet.
 *
 * @param array $texts  key => answer text.
 * @param array $fields Normalised fields that were shown.
 * @return bool
 */
function goede_hosting_spam_is_blocked( $texts, $fields ) {
	$all = strtolower( implode( "\n", array_map( 'strval', $texts ) ) );

	$words = array_filter( array_map( 'trim', explode( "\n", strtolower( (string) get_option( 'goede_hosting_spam_words', '' ) ) ) ), 'strlen' );
	foreach ( $words as $word ) {
		if ( false !== strpos( $all, $word ) ) {
			return true;
		}
	}

	$domains = array_filter( array_map( 'trim', preg_split( '/[\s,]+/', strtolower( (string) get_option( 'goede_hosting_spam_domains', '' ) ) ) ), 'strlen' );
	if ( $domains ) {
		foreach ( $fields as $key => $field ) {
			if ( 'email' === $field['type'] && ! empty( $texts[ $key ] ) ) {
				$domain = strtolower( (string) substr( strrchr( $texts[ $key ], '@' ), 1 ) );
				foreach ( $domains as $blocked ) {
					$blocked = ltrim( $blocked, '@' );
					if ( $domain === $blocked || str_ends_with( $domain, '.' . $blocked ) ) {
						return true;
					}
				}
			}
		}
	}

	return goede_hosting_spam_akismet( $texts, $fields );
}

/**
 * Asks Akismet (when active and switched on).
 *
 * @param array $texts  key => answer text.
 * @param array $fields Normalised fields.
 * @return bool True for spam.
 */
function goede_hosting_spam_akismet( $texts, $fields ) {
	if ( '1' !== get_option( 'goede_hosting_akismet', '' ) || ! class_exists( 'Akismet' ) || ! method_exists( 'Akismet', 'http_post' ) || ! Akismet::get_api_key() ) {
		return false;
	}
	$email_key = goede_hosting_contact_email_key( $fields );
	$query     = array(
		'blog'                 => home_url(),
		'user_ip'              => goede_hosting_contact_client_ip(),
		'user_agent'           => isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 255 ) : '',
		'referrer'             => (string) wp_get_referer(),
		'comment_type'         => 'contact-form',
		'comment_author'       => goede_hosting_contact_sender_name( $texts, $fields ),
		'comment_author_email' => '' !== $email_key ? (string) ( $texts[ $email_key ] ?? '' ) : '',
		'comment_content'      => goede_hosting_form_all_fields_text( $texts, $fields ),
		'blog_lang'            => get_locale(),
		'blog_charset'         => 'UTF-8',
	);
	$response  = Akismet::http_post( Akismet::build_query( $query ), 'comment-check' );
	return is_array( $response ) && isset( $response[1] ) && 'true' === trim( (string) $response[1] );
}

/**
 * Counts a stopped message (shown on the settings page).
 */
function goede_hosting_spam_count() {
	update_option( 'goede_hosting_spam_stopped', (int) get_option( 'goede_hosting_spam_stopped', 0 ) + 1, false );
}

/**
 * Spam settings on the Inzendingen > Instellingen page.
 */
function goede_hosting_spam_settings_fields() {
	$provider = (string) get_option( 'goede_hosting_captcha', '' );
	$secret   = '' !== (string) get_option( 'goede_hosting_captcha_secret', '' );
	$akismet  = class_exists( 'Akismet' );
	echo '<h2>' . esc_html__( 'Spam', 'goede-hosting' ) . '</h2>';
	echo '<p>' . esc_html__( 'Elk formulier heeft al een verborgen veld, een minimale invultijd en limieten per uur. Hieronder extra bescherming.', 'goede-hosting' ) . '</p>';
	echo '<table class="form-table" role="presentation"><tbody>';

	echo '<tr><th scope="row"><label for="gh-captcha">' . esc_html__( 'CAPTCHA', 'goede-hosting' ) . '</label></th><td><select id="gh-captcha" name="goede_hosting_captcha">';
	foreach ( array(
		''          => __( 'Uit', 'goede-hosting' ),
		'turnstile' => 'Cloudflare Turnstile',
		'hcaptcha'  => 'hCaptcha',
	) as $value => $label ) {
		echo '<option value="' . esc_attr( $value ) . '"' . selected( $provider, $value, false ) . '>' . esc_html( $label ) . '</option>';
	}
	echo '</select><p class="description">' . esc_html__( 'Geldt voor alle formulieren. Maak bij de aanbieder een site aan voor dit domein en vul de sleutels in. Bezoekers maken dan contact met die dienst: noem dat in de privacyverklaring.', 'goede-hosting' ) . '</p></td></tr>';

	echo '<tr><th scope="row"><label for="gh-captcha-site">' . esc_html__( 'Sitesleutel', 'goede-hosting' ) . '</label></th><td><input type="text" class="regular-text" id="gh-captcha-site" name="goede_hosting_captcha_site_key" value="' . esc_attr( (string) get_option( 'goede_hosting_captcha_site_key', '' ) ) . '" autocomplete="off"></td></tr>';
	echo '<tr><th scope="row"><label for="gh-captcha-secret">' . esc_html__( 'Geheime sleutel', 'goede-hosting' ) . '</label></th><td><input type="password" class="regular-text" id="gh-captcha-secret" name="goede_hosting_captcha_secret" value="" autocomplete="new-password" placeholder="' . esc_attr( $secret ? __( 'opgeslagen (leeg laten om te houden)', 'goede-hosting' ) : '' ) . '"></td></tr>';

	echo '<tr><th scope="row">' . esc_html__( 'Akismet', 'goede-hosting' ) . '</th><td><label><input type="checkbox" name="goede_hosting_akismet" value="1"' . checked( '1', (string) get_option( 'goede_hosting_akismet', '' ), false ) . disabled( ! $akismet, true, false ) . '> ' . esc_html__( 'Inzendingen laten controleren door Akismet', 'goede-hosting' ) . '</label><p class="description">' . esc_html( $akismet ? __( 'De antwoorden en het IP-adres van de bezoeker gaan naar Akismet (Automattic). Noem dat in de privacyverklaring.', 'goede-hosting' ) : __( 'Installeer en activeer eerst de Akismet-plugin.', 'goede-hosting' ) ) . '</p></td></tr>';

	echo '<tr><th scope="row"><label for="gh-spam-words">' . esc_html__( 'Geblokkeerde woorden', 'goede-hosting' ) . '</label></th><td><textarea class="large-text" rows="4" id="gh-spam-words" name="goede_hosting_spam_words">' . esc_textarea( (string) get_option( 'goede_hosting_spam_words', '' ) ) . '</textarea><p class="description">' . esc_html__( 'Eén woord of zinsdeel per regel. Een bericht met een van deze woorden wordt niet bewaard of gemaild.', 'goede-hosting' ) . '</p></td></tr>';
	echo '<tr><th scope="row"><label for="gh-spam-domains">' . esc_html__( 'Geblokkeerde e-maildomeinen', 'goede-hosting' ) . '</label></th><td><textarea class="large-text" rows="3" id="gh-spam-domains" name="goede_hosting_spam_domains">' . esc_textarea( (string) get_option( 'goede_hosting_spam_domains', '' ) ) . '</textarea><p class="description">' . esc_html__( 'Bijvoorbeeld spamdomein.example. Ook subdomeinen worden geblokkeerd.', 'goede-hosting' ) . '</p></td></tr>';

	/* translators: %d: number of messages. */
	echo '<tr><th scope="row">' . esc_html__( 'Tegengehouden', 'goede-hosting' ) . '</th><td>' . esc_html( sprintf( _n( '%d bericht', '%d berichten', (int) get_option( 'goede_hosting_spam_stopped', 0 ), 'goede-hosting' ), (int) get_option( 'goede_hosting_spam_stopped', 0 ) ) ) . '</td></tr>';
	echo '</tbody></table>';
}
