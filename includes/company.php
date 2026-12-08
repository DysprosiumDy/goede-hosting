<?php
/**
 * Module "company": Bedrijfsgegevens, stored once in Settings > Bedrijfsgegevens
 * (option goedehosting_company) and used everywhere:
 *
 *  - PHP: goede_hosting_company( 'email' ), goede_hosting_company_link( 'whatsapp' );
 *  - core Paragraph, Heading and Button blocks: block bindings source
 *    "goedehosting/company" (keys: see goede_hosting_company_binding_keys());
 *  - any text: [goedehosting_email], [goedehosting_telefoon],
 *    [goedehosting_whatsapp tekst="…"], [goedehosting_kvk], [goedehosting_adres]
 *    and [goedehosting_jaar] (optional link="nee").
 *
 * All values are empty until filled in (or set by a content package import).
 * Extra fields: filter goede_hosting_company_fields.
 *
 * Profielen (profiles) and Openingstijden (hours) are stored here only. The SEO
 * module shows them as its schema same_as / hours and saves its form fields for
 * them here. See goede_hosting_company_shared().
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Field definitions: key => label, input type, help text, shortcode hints.
 * Types: text, email, tel, checkbox, textarea (optional 'max': length, default 1000).
 *
 * @return array<string, array{label:string, type:string, help:string, codes:string[], max?:int}>
 */
function goede_hosting_company_fields() {
	$no_link = __( 'zonder link', 'goede-hosting' );
	$fields  = array(
		'email'      => array(
			'label' => __( 'E-mailadres', 'goede-hosting' ),
			'type'  => 'email',
			'help'  => __( 'Ook het adres waar het contactformulier naartoe gaat, tenzij daar een ander adres is ingesteld.', 'goede-hosting' ),
			'codes' => array( '[goedehosting_email]', $no_link . ': [goedehosting_email link="nee"]' ),
		),
		'phone'      => array(
			'label' => __( 'Telefoonnummer (zoals getoond)', 'goede-hosting' ),
			'type'  => 'text',
			'help'  => '',
			'codes' => array( '[goedehosting_telefoon]', $no_link . ': [goedehosting_telefoon link="nee"]' ),
		),
		'phone_e164' => array(
			'label' => __( 'Telefoonnummer (internationaal, voor de link)', 'goede-hosting' ),
			'type'  => 'tel',
			'help'  => __( 'Met + en landcode, zonder spaties, bijvoorbeeld +31201234567.', 'goede-hosting' ),
			'codes' => array(),
		),
		'whatsapp'   => array(
			'label' => __( 'WhatsApp-nummer', 'goede-hosting' ),
			'type'  => 'text',
			'help'  => __( 'Alleen cijfers, met landcode, zonder +, bijvoorbeeld 31612345678. Leeg laten om WhatsApp te verbergen.', 'goede-hosting' ),
			'codes' => array( '[goedehosting_whatsapp tekst="Stuur een WhatsApp-bericht"]' ),
		),
		'address1'   => array(
			'label' => __( 'Adres: straat en huisnummer', 'goede-hosting' ),
			'type'  => 'text',
			'help'  => '',
			'codes' => array( '[goedehosting_adres]' ),
		),
		'address2'   => array(
			'label' => __( 'Adres: postcode en plaats', 'goede-hosting' ),
			'type'  => 'text',
			'help'  => '',
			'codes' => array(),
		),
		'kvk'        => array(
			'label' => __( 'KvK-nummer', 'goede-hosting' ),
			'type'  => 'text',
			'help'  => '',
			'codes' => array( '[goedehosting_kvk]' ),
		),
		'profiles'   => array(
			'label' => __( 'Sociale media en profielen', 'goede-hosting' ),
			'type'  => 'textarea',
			'help'  => __( 'Eén adres per regel: Facebook, Instagram, LinkedIn, YouTube, Google Bedrijfsprofiel … Dezelfde profielen als in de SEO-instellingen: pas je ze hier aan, dan veranderen ze daar ook (en andersom).', 'goede-hosting' ),
			'codes' => array(),
			'max'   => 3000,
		),
		'hours'      => array(
			'label' => __( 'Openingstijden', 'goede-hosting' ),
			'type'  => 'textarea',
			'help'  => __( 'Eén regel per blok, bijvoorbeeld "ma-vr 09:00-17:00", "di, do 13:00-21:00" of "wo gesloten". Dezelfde openingstijden als in de SEO-instellingen: pas je ze hier aan, dan veranderen ze daar ook (en andersom).', 'goede-hosting' ),
			'codes' => array(),
		),
	);
	$fields  = apply_filters( 'goede_hosting_company_fields', $fields );
	foreach ( $fields as $key => $field ) {
		$fields[ $key ] = wp_parse_args(
			$field,
			array(
				'label' => $key,
				'type'  => 'text',
				'help'  => '',
				'codes' => array(),
			)
		);
	}
	return $fields;
}

/**
 * Keys of the company details (also the keys a content package may set).
 *
 * @return string[]
 */
function goede_hosting_company_keys() {
	return array_keys( goede_hosting_company_fields() );
}

/**
 * All company details, or one of them. Unknown or unset keys are ''.
 *
 * @param string|null $key Detail key, or null for the full array.
 * @return array<string, string>|string
 */
function goede_hosting_company( $key = null ) {
	$stored = get_option( 'goedehosting_company', array() );
	$stored = is_array( $stored ) ? $stored : array();
	$values = array();
	foreach ( goede_hosting_company_keys() as $field ) {
		$values[ $field ] = isset( $stored[ $field ] ) && is_scalar( $stored[ $field ] ) ? (string) $stored[ $field ] : '';
	}
	if ( null === $key ) {
		return $values;
	}
	return isset( $values[ $key ] ) ? $values[ $key ] : '';
}

/**
 * Link for a company detail: mailto:, tel: or https://wa.me/… URL, or ''.
 * The returned URL is not escaped; escape it on output.
 *
 * @param string $key email, phone (telefoon) or whatsapp.
 * @return string
 */
function goede_hosting_company_link( $key ) {
	$c = goede_hosting_company();
	switch ( $key ) {
		case 'email':
			return '' !== $c['email'] ? 'mailto:' . $c['email'] : '';
		case 'phone':
		case 'phone_e164':
		case 'telefoon':
			return '' !== $c['phone_e164'] ? 'tel:' . $c['phone_e164'] : '';
		case 'whatsapp':
			return '' !== $c['whatsapp'] ? 'https://wa.me/' . $c['whatsapp'] : '';
	}
	return '';
}

/**
 * Values offered to the block bindings source.
 *
 * @return array<string, array{label:string, value:string}>
 */
function goede_hosting_company_binding_keys() {
	$c   = goede_hosting_company();
	$out = array(
		'email'         => array(
			'label' => __( 'E-mailadres', 'goede-hosting' ),
			'value' => $c['email'],
		),
		'email_link'    => array(
			'label' => __( 'E-mailadres (link)', 'goede-hosting' ),
			'value' => goede_hosting_company_link( 'email' ),
		),
		'telefoon'      => array(
			'label' => __( 'Telefoonnummer', 'goede-hosting' ),
			'value' => $c['phone'],
		),
		'telefoon_link' => array(
			'label' => __( 'Telefoonnummer (link)', 'goede-hosting' ),
			'value' => goede_hosting_company_link( 'phone' ),
		),
		'whatsapp_link' => array(
			'label' => __( 'WhatsApp (link)', 'goede-hosting' ),
			'value' => goede_hosting_company_link( 'whatsapp' ),
		),
		'kvk'           => array(
			'label' => __( 'KvK-nummer', 'goede-hosting' ),
			'value' => $c['kvk'],
		),
	);
	// Extra fields from the filter are available under their own key.
	foreach ( goede_hosting_company_fields() as $key => $field ) {
		if ( ! isset( $out[ $key ] ) && ! in_array( $field['type'], array( 'checkbox', 'textarea' ), true ) ) {
			$out[ $key ] = array(
				'label' => $field['label'],
				'value' => $c[ $key ],
			);
		}
	}
	return $out;
}

// -----------------------------------------------------------------------------
// Settings screen
// -----------------------------------------------------------------------------

/**
 * Sanitises the company details.
 *
 * @param mixed $in Raw input.
 * @return array<string, string>
 */
function goede_hosting_company_sanitize( $in ) {
	$in     = is_array( $in ) ? $in : array();
	$out    = array();
	$stored = get_option( 'goedehosting_company', array() );
	$stored = is_array( $stored ) ? $stored : array();
	$shared = goede_hosting_company_shared();
	foreach ( goede_hosting_company_fields() as $key => $field ) {
		if ( isset( $shared[ $key ] ) && ! array_key_exists( $key, $in ) ) {
			// Not sent (an older form or a partial update): not the same as emptied.
			$in[ $key ] = isset( $stored[ $key ] ) ? $stored[ $key ] : '';
		}
		$raw         = isset( $in[ $key ] ) && is_scalar( $in[ $key ] ) ? (string) $in[ $key ] : '';
		$out[ $key ] = goede_hosting_company_sanitize_field( $key, $raw, $field );
	}
	return $out;
}

/**
 * Sanitises one company detail (settings screen and content packages).
 *
 * @param string $key   Field key.
 * @param string $raw   Raw value.
 * @param array  $field Field definition (goede_hosting_company_fields()).
 * @return string
 */
function goede_hosting_company_sanitize_field( $key, $raw, $field ) {
	switch ( $key ) {
		case 'email':
			return sanitize_email( $raw );
		case 'phone_e164':
			$e164 = ltrim( (string) preg_replace( '/[^\d+]/', '', str_replace( '(0)', '', $raw ) ), '+' );
			return '' !== $e164 ? '+' . $e164 : '';
		case 'whatsapp':
			return (string) preg_replace( '/\D/', '', $raw );
	}
	$type = isset( $field['type'] ) ? $field['type'] : 'text';
	if ( 'checkbox' === $type ) {
		return '' !== $raw && '0' !== $raw ? '1' : '';
	}
	if ( 'textarea' === $type ) {
		return mb_substr( sanitize_textarea_field( $raw ), 0, isset( $field['max'] ) ? (int) $field['max'] : 1000 );
	}
	return 'email' === $type ? sanitize_email( $raw ) : sanitize_text_field( $raw );
}

/**
 * Registers the option.
 */
function goede_hosting_company_register_setting() {
	register_setting(
		'goedehosting_company',
		'goedehosting_company',
		array(
			'type'              => 'array',
			'sanitize_callback' => 'goede_hosting_company_sanitize',
			'default'           => array(),
			'show_in_rest'      => false,
		)
	);
}
add_action( 'admin_init', 'goede_hosting_company_register_setting' );

/**
 * Lets options.php save Bedrijfsgegevens with the company capability (it asks
 * for manage_options otherwise).
 *
 * @return string
 */
function goede_hosting_company_option_page_capability() {
	return goede_hosting_company_capability();
}
add_filter( 'option_page_capability_goedehosting_company', 'goede_hosting_company_option_page_capability' );

/**
 * Adds Settings > Bedrijfsgegevens. Users without manage_options (Editors) still
 * see it there: WordPress shows the Settings menu with only the entries they may open.
 */
function goede_hosting_company_menu() {
	add_options_page(
		__( 'Bedrijfsgegevens', 'goede-hosting' ),
		__( 'Bedrijfsgegevens', 'goede-hosting' ),
		goede_hosting_company_capability(),
		'goedehosting-bedrijfsgegevens',
		'goede_hosting_company_page'
	);
}
add_action( 'admin_menu', 'goede_hosting_company_menu' );

/**
 * "Shortcode: [x] · zonder link: [y]" under a field; each code is selectable with one click.
 *
 * @param string[] $codes Codes, optionally prefixed with "label: ".
 * @return string Escaped HTML.
 */
function goede_hosting_company_shortcode_hint( $codes ) {
	if ( ! $codes ) {
		return '';
	}
	$parts = array();
	foreach ( $codes as $code ) {
		$label = '';
		if ( false !== strpos( $code, ': ' ) ) {
			list( $label, $code ) = explode( ': ', $code, 2 );
			$label               .= ': ';
		}
		$parts[] = esc_html( $label ) . '<code class="goede-hosting-sc" style="user-select:all">' . esc_html( $code ) . '</code>';
	}
	return '<p class="description">' . esc_html__( 'Shortcode:', 'goede-hosting' ) . ' ' . implode( ' &middot; ', $parts ) . '</p>';
}

/**
 * Renders the settings screen.
 */
function goede_hosting_company_page() {
	if ( ! current_user_can( goede_hosting_company_capability() ) ) {
		return;
	}
	$c = goede_hosting_company();

	echo '<div class="wrap"><h1>' . esc_html__( 'Bedrijfsgegevens', 'goede-hosting' ) . '</h1>';
	echo '<p>' . esc_html__( 'Deze gegevens worden op de hele site gebruikt: in blokken, via blokkoppelingen en met de shortcodes hieronder. Pas ze hier aan en ze veranderen overal.', 'goede-hosting' ) . '</p>';
	echo '<p>' . esc_html__( 'Het huidige jaar (bijvoorbeeld in de footer):', 'goede-hosting' ) . ' <code class="goede-hosting-sc" style="user-select:all">[goedehosting_jaar]</code></p>';
	echo '<form method="post" action="options.php">';
	settings_fields( 'goedehosting_company' );
	echo '<table class="form-table" role="presentation">';
	foreach ( goede_hosting_company_fields() as $key => $f ) {
		$help  = '' !== $f['help'] ? '<p class="description">' . esc_html( $f['help'] ) . '</p>' : '';
		$codes = goede_hosting_company_shortcode_hint( $f['codes'] );
		if ( 'checkbox' === $f['type'] ) {
			printf(
				'<tr><th scope="row">%2$s</th><td><label><input type="checkbox" id="gh-%1$s" name="goedehosting_company[%1$s]" value="1"%3$s> %2$s</label>%4$s%5$s</td></tr>',
				esc_attr( $key ),
				esc_html( $f['label'] ),
				checked( '1', $c[ $key ], false ),
				$help, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				$codes // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the helper.
			);
			continue;
		}
		if ( 'textarea' === $f['type'] ) {
			printf(
				'<tr><th scope="row"><label for="gh-%1$s">%2$s</label></th><td><textarea class="regular-text code" rows="4" id="gh-%1$s" name="goedehosting_company[%1$s]">%3$s</textarea>%4$s%5$s</td></tr>',
				esc_attr( $key ),
				esc_html( $f['label'] ),
				esc_textarea( $c[ $key ] ),
				$help, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				$codes // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the helper.
			);
			continue;
		}
		printf(
			'<tr><th scope="row"><label for="gh-%1$s">%2$s</label></th><td><input type="%3$s" class="regular-text" id="gh-%1$s" name="goedehosting_company[%1$s]" value="%4$s">%5$s%6$s</td></tr>',
			esc_attr( $key ),
			esc_html( $f['label'] ),
			esc_attr( in_array( $f['type'], array( 'email', 'tel' ), true ) ? $f['type'] : 'text' ),
			esc_attr( $c[ $key ] ),
			$help, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			$codes // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the helper.
		);
	}
	echo '</table>';
	submit_button();
	echo '</form></div>';

	// Copy shortcodes as plain text, so the editor doesn't paste them as inline code.
	wp_print_inline_script_tag(
		"document.addEventListener('copy',function(e){var s=window.getSelection();if(!s||!s.anchorNode)return;var n=s.anchorNode.nodeType===1?s.anchorNode:s.anchorNode.parentNode;if(!n.closest||!n.closest('.goede-hosting-sc'))return;e.clipboardData.setData('text/plain',s.toString());e.preventDefault();});"
	);
}

// -----------------------------------------------------------------------------
// Profielen and Openingstijden: stored here, shown and saved by the SEO module too
// -----------------------------------------------------------------------------

/**
 * Company fields that the SEO settings show as one of theirs (schema group).
 * They are stored in the company details only; with this module off, the SEO
 * module stores them itself.
 *
 * @return array<string, string> Company key => SEO schema key.
 */
function goede_hosting_company_shared() {
	return array(
		'profiles' => 'same_as',
		'hours'    => 'hours',
	);
}

/**
 * A value from an option array, '' when missing.
 *
 * @param mixed    $option Option value.
 * @param string[] $path   Keys.
 * @return string
 */
function goede_hosting_company_shared_read( $option, $path ) {
	foreach ( $path as $key ) {
		if ( ! is_array( $option ) || ! isset( $option[ $key ] ) ) {
			return '';
		}
		$option = $option[ $key ];
	}
	return is_scalar( $option ) ? (string) $option : '';
}

/**
 * The SEO settings with the shared fields from the company details (called by
 * goede_hosting_seo_settings()).
 *
 * @param array $settings SEO settings (merged with the defaults).
 * @return array
 */
function goede_hosting_company_shared_overlay( $settings ) {
	$stored = get_option( 'goedehosting_company', array() );
	foreach ( goede_hosting_company_shared() as $field => $seo_key ) {
		$settings['schema'][ $seo_key ] = goede_hosting_company_shared_read( $stored, array( $field ) );
	}
	return $settings;
}

/**
 * Saves shared fields that came in through the SEO settings (form, settings file,
 * content package) into the company details. Only the keys given are changed.
 *
 * @param array<string, string> $values SEO schema key => sanitised value.
 */
function goede_hosting_company_shared_store( $values ) {
	$stored  = get_option( 'goedehosting_company', array() );
	$stored  = is_array( $stored ) ? $stored : array();
	$changed = false;
	foreach ( goede_hosting_company_shared() as $field => $seo_key ) {
		if ( array_key_exists( $seo_key, $values ) && goede_hosting_company_shared_read( $stored, array( $field ) ) !== (string) $values[ $seo_key ] ) {
			$stored[ $field ] = (string) $values[ $seo_key ];
			$changed          = true;
		}
	}
	if ( $changed ) {
		update_option( 'goedehosting_company', $stored );
	}
}

/**
 * Moves shared fields that the SEO settings still store themselves (saved before
 * 1.2.5, or while this module was off) into the company details. A filled-in
 * company value wins. Runs once per such value: afterwards the SEO option no longer
 * holds them, so this is only an array lookup.
 */
function goede_hosting_company_shared_adopt() {
	$seo = get_option( 'goede_hosting_seo', array() );
	if ( ! is_array( $seo ) || ! isset( $seo['schema'] ) || ! is_array( $seo['schema'] ) ) {
		return;
	}
	$company = get_option( 'goedehosting_company', array() );
	$company = is_array( $company ) ? $company : array();
	$moved   = false;
	$filled  = false;
	foreach ( goede_hosting_company_shared() as $field => $seo_key ) {
		if ( ! array_key_exists( $seo_key, $seo['schema'] ) ) {
			continue;
		}
		$value = goede_hosting_company_shared_read( $seo, array( 'schema', $seo_key ) );
		unset( $seo['schema'][ $seo_key ] );
		$moved = true;
		if ( '' !== $value && '' === goede_hosting_company_shared_read( $company, array( $field ) ) ) {
			$company[ $field ] = $value;
			$filled            = true;
		}
	}
	if ( $filled ) {
		update_option( 'goedehosting_company', $company );
	}
	if ( $moved ) {
		update_option( 'goede_hosting_seo', $seo );
	}
}
add_action( 'init', 'goede_hosting_company_shared_adopt', 1 );

/**
 * The SEO settings show the company details: read them again when those change.
 */
function goede_hosting_company_shared_refresh() {
	if ( function_exists( 'goede_hosting_seo_settings' ) ) {
		goede_hosting_seo_settings( true );
	}
}
add_action( 'update_option_goedehosting_company', 'goede_hosting_company_shared_refresh' );
add_action( 'add_option_goedehosting_company', 'goede_hosting_company_shared_refresh' );

// -----------------------------------------------------------------------------
// Shortcodes
// -----------------------------------------------------------------------------

/**
 * Whether a shortcode asks for plain text (link="nee").
 *
 * @param array $atts Parsed attributes.
 * @return bool
 */
function goede_hosting_sc_no_link( $atts ) {
	return in_array( strtolower( trim( (string) $atts['link'] ) ), array( 'nee', 'no', '0', 'false' ), true );
}

/**
 * [goedehosting_email] → linked address; link="nee" → address only.
 *
 * @param array|string $atts Attributes.
 * @return string
 */
function goede_hosting_sc_email( $atts ) {
	$atts  = shortcode_atts( array( 'link' => 'ja' ), $atts, 'goedehosting_email' );
	$email = goede_hosting_company( 'email' );
	if ( '' === $email || goede_hosting_sc_no_link( $atts ) ) {
		return esc_html( $email );
	}
	return '<a href="' . esc_url( goede_hosting_company_link( 'email' ), array( 'mailto' ) ) . '">' . esc_html( $email ) . '</a>';
}
add_shortcode( 'goedehosting_email', 'goede_hosting_sc_email' );

/**
 * [goedehosting_telefoon] → linked number; link="nee" → number only.
 *
 * @param array|string $atts Attributes.
 * @return string
 */
function goede_hosting_sc_phone( $atts ) {
	$atts  = shortcode_atts( array( 'link' => 'ja' ), $atts, 'goedehosting_telefoon' );
	$phone = goede_hosting_company( 'phone' );
	$link  = goede_hosting_company_link( 'phone' );
	if ( '' === $phone || '' === $link || goede_hosting_sc_no_link( $atts ) ) {
		return esc_html( $phone );
	}
	return '<a href="' . esc_url( $link, array( 'tel' ) ) . '">' . esc_html( $phone ) . '</a>';
}
add_shortcode( 'goedehosting_telefoon', 'goede_hosting_sc_phone' );

/**
 * [goedehosting_whatsapp tekst="Stuur een WhatsApp-bericht"] → WhatsApp link; link="nee" → text only.
 *
 * @param array|string $atts Attributes.
 * @return string
 */
function goede_hosting_sc_whatsapp( $atts ) {
	$atts = shortcode_atts(
		array(
			'tekst' => __( 'WhatsApp', 'goede-hosting' ),
			'link'  => 'ja',
		),
		$atts,
		'goedehosting_whatsapp'
	);
	$link = goede_hosting_company_link( 'whatsapp' );
	if ( '' === $link || goede_hosting_sc_no_link( $atts ) ) {
		return esc_html( $atts['tekst'] );
	}
	return '<a href="' . esc_url( $link ) . '" target="_blank" rel="noopener">' . esc_html( $atts['tekst'] ) . '</a>';
}
add_shortcode( 'goedehosting_whatsapp', 'goede_hosting_sc_whatsapp' );

/**
 * [goedehosting_kvk] → KvK number (plain text).
 *
 * @return string
 */
function goede_hosting_sc_kvk() {
	return esc_html( goede_hosting_company( 'kvk' ) );
}
add_shortcode( 'goedehosting_kvk', 'goede_hosting_sc_kvk' );

/**
 * [goedehosting_adres] → address on one line; scheiding="<br>" for two lines.
 *
 * @param array|string $atts Attributes.
 * @return string
 */
function goede_hosting_sc_address( $atts ) {
	$atts  = shortcode_atts( array( 'scheiding' => ', ' ), $atts, 'goedehosting_adres' );
	$parts = array_filter( array( goede_hosting_company( 'address1' ), goede_hosting_company( 'address2' ) ), 'strlen' );
	$glue  = '<br>' === strtolower( trim( (string) $atts['scheiding'] ) ) ? '<br>' : esc_html( (string) $atts['scheiding'] );
	return implode( $glue, array_map( 'esc_html', $parts ) );
}
add_shortcode( 'goedehosting_adres', 'goede_hosting_sc_address' );

/**
 * [goedehosting_jaar] → current year (site time zone).
 *
 * @return string
 */
function goede_hosting_sc_year() {
	return esc_html( wp_date( 'Y' ) );
}
add_shortcode( 'goedehosting_jaar', 'goede_hosting_sc_year' );

// -----------------------------------------------------------------------------
// Block bindings source (core Paragraph / Heading / Button)
// -----------------------------------------------------------------------------

/**
 * Value for the block bindings source goedehosting/company.
 * Args: {"key":"whatsapp_link","tekst":"Hallo …"} adds a suggested message.
 *
 * @param array $source_args Binding args.
 * @return string|null
 */
function goede_hosting_company_binding_value( $source_args ) {
	$fields = goede_hosting_company_binding_keys();
	$key    = isset( $source_args['key'] ) && is_string( $source_args['key'] ) ? $source_args['key'] : '';
	if ( ! isset( $fields[ $key ] ) ) {
		return null;
	}
	$value = $fields[ $key ]['value'];
	if ( 'whatsapp_link' === $key && '' !== $value && ! empty( $source_args['tekst'] ) && is_string( $source_args['tekst'] ) ) {
		$value .= '?text=' . rawurlencode( $source_args['tekst'] );
	}
	return $value;
}

/**
 * Registers the block bindings source.
 */
function goede_hosting_company_register_binding() {
	if ( function_exists( 'register_block_bindings_source' ) ) {
		register_block_bindings_source(
			'goedehosting/company',
			array(
				'label'              => __( 'Bedrijfsgegevens', 'goede-hosting' ),
				'get_value_callback' => 'goede_hosting_company_binding_value',
			)
		);
	}
}
add_action( 'init', 'goede_hosting_company_register_binding' );
