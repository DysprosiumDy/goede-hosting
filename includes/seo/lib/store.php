<?php
/**
 * SEO module: storing the settings. Only what differs from the defaults is kept
 * (the rest stays automatic); the sanitiser is idempotent and knows the form
 * input, a complete exported set ("_v") and partial updates. Always loaded, so
 * the front end can change a setting safely (e.g. the IndexNow key).
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sanitises the settings.
 *
 * @param mixed $input Raw input.
 * @return array
 */
function goede_hosting_seo_sanitize( $input ) {
	$input    = is_array( $input ) ? $input : array();
	$defaults = goede_hosting_seo_defaults();
	// Fields stored in Bedrijfsgegevens: only those this input really sends are saved there.
	$shared = function_exists( 'goede_hosting_company_shared' ) ? array_values( goede_hosting_company_shared() ) : array();
	$sent   = array();
	foreach ( $shared as $key ) {
		if ( isset( $input['schema'] ) && is_array( $input['schema'] ) && array_key_exists( $key, $input['schema'] ) ) {
			$sent[] = $key;
		}
	}
	if ( ! empty( $input['_form'] ) ) {
		// The form: groups of sub-modules that were not on the page keep their values.
		$shown   = array_map( 'strval', (array) ( $input['_shown'] ?? array() ) );
		$current = goede_hosting_seo_settings();
		foreach ( array( 'schema', 'redirects', 'indexnow' ) as $group ) {
			if ( ! in_array( $group, $shown, true ) ) {
				$input[ $group ] = $current[ $group ];
			}
		}
		// The verification codes are for administrators only (see settings.php): others keep them.
		if ( ! current_user_can( 'manage_options' ) ) {
			$input['verify'] = $current['verify'];
		}
	} else {
		// Not the settings form: what is missing is not "off". A stored or exported set
		// ("_v") starts from the defaults, a partial update from the current settings.
		$base = ! empty( $input['_v'] ) ? $defaults : goede_hosting_seo_settings();
		if ( isset( $input['exclude'] ) ) {
			$base['exclude'] = array();
		}
		$input = array_replace_recursive( goede_hosting_seo_settings_to_input( $base ), goede_hosting_seo_settings_to_input( $input ) );
	}
	$out           = array(
		'sep'          => in_array( $input['sep'] ?? '', goede_hosting_seo_separators(), true ) ? $input['sep'] : $defaults['sep'],
		'titles'       => array(),
		'home_desc'    => mb_substr( sanitize_textarea_field( (string) ( $input['home_desc'] ?? '' ) ), 0, 400 ),
		'noindex'      => array(),
		'exclude'      => array(),
		'image'        => absint( $input['image'] ?? 0 ),
		'twitter'      => mb_substr( preg_replace( '/[^A-Za-z0-9_@]/', '', (string) ( $input['twitter'] ?? '' ) ), 0, 30 ),
		'verify'       => array(),
		'robots_extra' => mb_substr( sanitize_textarea_field( (string) ( $input['robots_extra'] ?? '' ) ), 0, 3000 ),
		'llms'         => ! empty( $input['llms'] ),
		'llms_intro'   => mb_substr( sanitize_textarea_field( (string) ( $input['llms_intro'] ?? '' ) ), 0, 600 ),
		'schema'       => array(),
		'redirects'    => array(
			'auto'    => ! empty( $input['redirects']['auto'] ),
			'log_404' => ! empty( $input['redirects']['log_404'] ),
		),
		'indexnow'     => array(
			'on'  => ! empty( $input['indexnow']['on'] ),
			'key' => (string) goede_hosting_seo_settings()['indexnow']['key'],
		),
	);
	$schema        = is_array( $input['schema'] ?? null ) ? $input['schema'] : array();
	$out['schema'] = array(
		'type'        => ( function_exists( 'goede_hosting_seo_org_types' ) ? array_key_exists( (string) ( $schema['type'] ?? '' ), goede_hosting_seo_org_types() ) : (bool) preg_match( '/^[A-Za-z]{2,40}$/', (string) ( $schema['type'] ?? '' ) ) ) ? (string) $schema['type'] : '',
		'name'        => mb_substr( sanitize_text_field( (string) ( $schema['name'] ?? '' ) ), 0, 200 ),
		'logo'        => absint( $schema['logo'] ?? 0 ),
		'same_as'     => mb_substr( sanitize_textarea_field( (string) ( $schema['same_as'] ?? '' ) ), 0, 3000 ),
		'hours'       => mb_substr( sanitize_textarea_field( (string) ( $schema['hours'] ?? '' ) ), 0, 1000 ),
		'special'     => mb_substr( sanitize_textarea_field( (string) ( $schema['special'] ?? '' ) ), 0, 2000 ),
		'map'         => mb_substr( esc_url_raw( trim( (string) ( $schema['map'] ?? '' ) ), array( 'https' ) ), 0, 500 ),
		'price_range' => mb_substr( sanitize_text_field( (string) ( $schema['price_range'] ?? '' ) ), 0, 30 ),
		'country'     => preg_match( '/^[A-Za-z]{2}$/', (string) ( $schema['country'] ?? '' ) ) ? strtoupper( $schema['country'] ) : '',
		'crumb_home'  => mb_substr( sanitize_text_field( (string) ( $schema['crumb_home'] ?? '' ) ), 0, 40 ),
	);
	// IndexNow needs a key (32 hex characters) that is also served as a file; made once.
	if ( $out['indexnow']['on'] && ! preg_match( '/^[a-f0-9]{32}$/', $out['indexnow']['key'] ) ) {
		$out['indexnow']['key'] = bin2hex( random_bytes( 16 ) );
	}
	foreach ( array_keys( $defaults['titles'] ) as $key ) {
		$value                 = trim( sanitize_text_field( (string) ( $input['titles'][ $key ] ?? '' ) ) );
		$out['titles'][ $key ] = '' !== $value ? mb_substr( $value, 0, 200 ) : $defaults['titles'][ $key ];
	}
	$noindex_keys = array_merge( array( 'author', 'date', 'paged' ), goede_hosting_seo_taxonomies() );
	foreach ( $noindex_keys as $key ) {
		$out['noindex'][ $key ] = ! empty( $input['noindex'][ $key ] );
	}
	foreach ( goede_hosting_seo_post_types() as $type ) {
		if ( ! empty( $input['exclude'][ $type ] ) ) {
			$out['exclude'][] = 'post_type:' . $type;
		}
	}
	foreach ( array( 'google', 'bing' ) as $key ) {
		$value = (string) ( $input['verify'][ $key ] ?? '' );
		// Someone may paste the whole meta tag: keep only the code.
		if ( preg_match( '/content=["\']([^"\']+)["\']/', $value, $m ) ) {
			$value = $m[1];
		}
		$out['verify'][ $key ] = mb_substr( preg_replace( '/[^A-Za-z0-9_\-=]/', '', $value ), 0, 100 );
	}
	if ( $shared ) {
		goede_hosting_company_shared_store( array_intersect_key( $out['schema'], array_flip( $sent ) ) );
		foreach ( $shared as $key ) {
			$out['schema'][ $key ] = $defaults['schema'][ $key ]; // Not stored here.
		}
	}
	// Only what differs from the defaults is stored: the rest stays automatic and
	// follows better defaults (or a preset) later.
	return array( '_v' => 2 ) + goede_hosting_seo_settings_diff( $out, $defaults );
}

/**
 * The part of the settings that differs from the defaults.
 *
 * @param array $values   Values.
 * @param array $defaults Defaults.
 * @return array
 */
function goede_hosting_seo_settings_diff( $values, $defaults ) {
	$diff = array();
	foreach ( $values as $key => $value ) {
		$default = $defaults[ $key ] ?? null;
		if ( is_array( $value ) && is_array( $default ) && ! wp_is_numeric_array( $value ) && ( ! $default || ! wp_is_numeric_array( $default ) ) && 'exclude' !== $key ) {
			$sub = goede_hosting_seo_settings_diff( $value, $default );
			if ( $sub ) {
				$diff[ $key ] = $sub;
			}
			continue;
		}
		if ( null === $default ) {
			$default = is_bool( $value ) ? false : ( is_int( $value ) ? 0 : ( is_array( $value ) ? array() : '' ) );
		}
		if ( $value !== $default ) {
			$diff[ $key ] = $value;
		}
	}
	return $diff;
}

/**
 * The settings as exported (settings file, content export): only what this site set
 * itself, without what belongs to this site alone (verification codes, IndexNow key,
 * images). Profielen and Openingstijden come from where they are stored.
 *
 * @return array
 */
function goede_hosting_seo_settings_export_data() {
	$settings = get_option( GOEDE_HOSTING_SEO_OPTION, array() );
	$settings = is_array( $settings ) ? $settings : array();
	if ( isset( $settings['indexnow'] ) && is_array( $settings['indexnow'] ) ) {
		unset( $settings['indexnow']['key'] );
	}
	if ( isset( $settings['schema'] ) && is_array( $settings['schema'] ) ) {
		unset( $settings['schema']['logo'] );
	}
	unset( $settings['image'], $settings['verify'], $settings['_v'] );
	$shown = goede_hosting_seo_settings();
	foreach ( array( 'same_as', 'hours' ) as $key ) {
		if ( '' !== (string) $shown['schema'][ $key ] ) {
			$settings['schema'][ $key ] = $shown['schema'][ $key ];
		}
	}
	return $settings;
}

/**
 * Whether a setting was set on this site (not the default).
 *
 * @param string|string[] $path Key or keys (e.g. array( 'titles', 'home' )).
 * @return bool
 */
function goede_hosting_seo_setting_is_own( $path ) {
	$path = (array) $path;
	if ( 2 === count( $path ) && 'schema' === $path[0] && function_exists( 'goede_hosting_company_shared' ) && in_array( $path[1], goede_hosting_company_shared(), true ) ) {
		return '' !== (string) goede_hosting_seo_settings()['schema'][ $path[1] ]; // Stored in Bedrijfsgegevens.
	}
	$value = get_option( GOEDE_HOSTING_SEO_OPTION, array() );
	foreach ( $path as $key ) {
		if ( ! is_array( $value ) || ! array_key_exists( $key, $value ) ) {
			return false;
		}
		$value = $value[ $key ];
	}
	return true;
}

/**
 * Allowed separators.
 *
 * @return string[]
 */
function goede_hosting_seo_separators() {
	return array( '·', '|', '–', '—', '•', '-', '/', '›' );
}

/**
 * The stored settings in the shape of the settings form (what the sanitiser expects).
 *
 * @param array $settings Stored settings.
 * @return array
 */
function goede_hosting_seo_settings_to_input( $settings ) {
	if ( ! isset( $settings['exclude'] ) ) {
		return $settings;
	}
	$exclude = array();
	foreach ( (array) $settings['exclude'] as $key => $item ) {
		if ( is_string( $item ) && 0 === strpos( $item, 'post_type:' ) ) {
			$exclude[ substr( $item, 10 ) ] = 1; // Stored shape: a list of "post_type:x".
		} elseif ( is_string( $key ) && ! empty( $item ) ) {
			$exclude[ $key ] = 1; // Form shape: type => 1.
		}
	}
	$settings['exclude'] = $exclude;
	return $settings;
}

/**
 * Applies settings from an export or a content package (sanitised like the form).
 *
 * @param array $data      Settings.
 * @param bool  $overwrite Also when this site already has saved settings.
 * @return bool Whether they were applied.
 */
function goede_hosting_seo_apply_settings( $data, $overwrite = true ) {
	if ( ! is_array( $data ) || ( ! $overwrite && false !== get_option( GOEDE_HOSTING_SEO_OPTION, false ) ) ) {
		return false;
	}
	foreach ( array( 'titles', 'noindex', 'exclude', 'verify', 'schema', 'redirects', 'indexnow' ) as $group ) {
		if ( isset( $data[ $group ] ) && ! is_array( $data[ $group ] ) ) {
			unset( $data[ $group ] ); // A wrong type (hand-edited file): the default.
		}
	}
	$current = goede_hosting_seo_settings();
	// Without "overschrijven": Profielen and Openingstijden already filled in (Bedrijfsgegevens) stay.
	if ( ! $overwrite && isset( $data['schema'] ) && function_exists( 'goede_hosting_company_shared' ) ) {
		foreach ( goede_hosting_company_shared() as $seo_key ) {
			if ( '' !== (string) $current['schema'][ $seo_key ] ) {
				unset( $data['schema'][ $seo_key ] );
			}
		}
	}
	// Images are attachments of the other site: keep this site's own.
	$data['image'] = $current['image'];
	if ( isset( $data['schema'] ) && is_array( $data['schema'] ) ) {
		$data['schema']['logo'] = $current['schema']['logo'];
	}
	unset( $data['indexnow']['key'] );
	// Search Console / Bing verification proves ownership: only typed on this site itself.
	$data['verify']          = $current['verify'];
	$data['indexnow']['key'] = $current['indexnow']['key'];
	unset( $data['_form'] );
	// A complete set: what it doesn't mention is the default (not this site's old value).
	$data['_v'] = 2;
	$clean      = goede_hosting_seo_sanitize( $data );
	// The sanitiser is idempotent, so register_setting's filter may run it again.
	update_option( GOEDE_HOSTING_SEO_OPTION, $clean );
	goede_hosting_seo_settings( true );
	return true;
}

/**
 * Changes some settings (the rest stays as it is), sanitised like the form.
 *
 * @param array $changes Partial settings, e.g. array( 'indexnow' => array( 'on' => true ) ).
 */
function goede_hosting_seo_update_settings( $changes ) {
	update_option( GOEDE_HOSTING_SEO_OPTION, goede_hosting_seo_sanitize( (array) $changes ) );
	goede_hosting_seo_settings( true );
}
