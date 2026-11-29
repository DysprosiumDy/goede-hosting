<?php
/**
 * SEO module: Goede Hosting > SEO (administrators). One page, sensible defaults
 * already filled in; everything is optional.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Menu item.
 */
function goede_hosting_seo_menu() {
	add_submenu_page( 'goede-hosting', __( 'SEO', 'goede-hosting' ), __( 'SEO', 'goede-hosting' ), 'manage_options', 'goede-hosting-seo', 'goede_hosting_seo_page' );
}
add_action( 'admin_menu', 'goede_hosting_seo_menu', 20 );

/**
 * Registers the option.
 */
function goede_hosting_seo_register_setting() {
	register_setting(
		'goede_hosting_seo',
		GOEDE_HOSTING_SEO_OPTION,
		array(
			'type'              => 'array',
			'sanitize_callback' => 'goede_hosting_seo_sanitize',
			'default'           => array(),
			'show_in_rest'      => false,
		)
	);
}
add_action( 'admin_init', 'goede_hosting_seo_register_setting' );

/**
 * Sanitises the settings.
 *
 * @param mixed $input Raw input.
 * @return array
 */
function goede_hosting_seo_sanitize( $input ) {
	$input         = is_array( $input ) ? $input : array();
	$defaults      = goede_hosting_seo_defaults();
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
		'type'        => array_key_exists( (string) ( $schema['type'] ?? '' ), goede_hosting_seo_org_types() ) ? (string) $schema['type'] : 'Organization',
		'name'        => mb_substr( sanitize_text_field( (string) ( $schema['name'] ?? '' ) ), 0, 200 ),
		'logo'        => absint( $schema['logo'] ?? 0 ),
		'same_as'     => mb_substr( sanitize_textarea_field( (string) ( $schema['same_as'] ?? '' ) ), 0, 3000 ),
		'hours'       => mb_substr( sanitize_textarea_field( (string) ( $schema['hours'] ?? '' ) ), 0, 1000 ),
		'price_range' => mb_substr( sanitize_text_field( (string) ( $schema['price_range'] ?? '' ) ), 0, 30 ),
		'country'     => preg_match( '/^[A-Za-z]{2}$/', (string) ( $schema['country'] ?? '' ) ) ? strtoupper( $schema['country'] ) : 'NL',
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
	return $out;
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
 * The settings page.
 */
function goede_hosting_seo_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	wp_enqueue_media();
	$s     = goede_hosting_seo_settings();
	$name  = GOEDE_HOSTING_SEO_OPTION;
	$field = function ( $path ) use ( $name ) {
		return $name . '[' . implode( '][', (array) $path ) . ']';
	};
	echo '<div class="wrap goede-hosting-seo"><h1>' . esc_html__( 'SEO', 'goede-hosting' ) . '</h1>';

	$conflict = goede_hosting_seo_conflict();
	if ( '' !== $conflict ) {
		/* translators: %s: plugin name. */
		echo '<div class="notice notice-warning"><p>' . esc_html( sprintf( __( '%s is actief. Daarom zet deze module niets in de pagina\'s, zodat niets dubbel staat. Zet een van beide uit.', 'goede-hosting' ), $conflict ) ) . '</p></div>';
	}
	if ( ! get_option( 'blog_public' ) ) {
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'Zoekmachines worden nu ontmoedigd (Instellingen > Lezen). Alle pagina\'s krijgen noindex tot je dat uitzet.', 'goede-hosting' ) . '</p></div>';
	}
	echo '<p>' . esc_html__( 'Alles werkt al zonder instellen. Pas hier de standaarden aan; per pagina kan het in de editor, paneel SEO.', 'goede-hosting' ) . '</p>';
	$notice = get_transient( 'gh_seo_settings_notice_' . get_current_user_id() );
	if ( $notice ) {
		delete_transient( 'gh_seo_settings_notice_' . get_current_user_id() );
		echo '<div class="notice notice-' . esc_attr( $notice['type'] ) . ' is-dismissible"><p>' . esc_html( $notice['message'] ) . '</p></div>';
	}
	goede_hosting_seo_golive_box();
	echo '<form method="post" action="options.php">';
	settings_fields( 'goede_hosting_seo' );

	// Titles.
	echo '<h2>' . esc_html__( 'Titels en beschrijvingen', 'goede-hosting' ) . '</h2><table class="form-table" role="presentation"><tbody>';
	echo '<tr><th scope="row"><label for="gh-seo-sep">' . esc_html__( 'Scheidingsteken', 'goede-hosting' ) . '</label></th><td><select id="gh-seo-sep" name="' . esc_attr( $field( 'sep' ) ) . '">';
	foreach ( goede_hosting_seo_separators() as $sep ) {
		echo '<option value="' . esc_attr( $sep ) . '"' . selected( $s['sep'], $sep, false ) . '>' . esc_html( $sep ) . '</option>';
	}
	echo '</select></td></tr>';
	$labels = array(
		'home'    => __( 'Homepage', 'goede-hosting' ),
		'single'  => __( 'Pagina\'s en berichten', 'goede-hosting' ),
		'term'    => __( 'Categorieën en tags', 'goede-hosting' ),
		'archive' => __( 'Overzichtspagina\'s', 'goede-hosting' ),
		'author'  => __( 'Auteurspagina\'s', 'goede-hosting' ),
		'date'    => __( 'Datumarchieven', 'goede-hosting' ),
		'search'  => __( 'Zoekresultaten', 'goede-hosting' ),
		'404'     => __( 'Pagina niet gevonden', 'goede-hosting' ),
	);
	foreach ( $labels as $key => $label ) {
		printf(
			'<tr><th scope="row"><label for="gh-seo-t-%1$s">%2$s</label></th><td><input type="text" class="large-text" id="gh-seo-t-%1$s" name="%3$s" value="%4$s"></td></tr>',
			esc_attr( $key ),
			esc_html( $label ),
			esc_attr( $field( array( 'titles', $key ) ) ),
			esc_attr( $s['titles'][ $key ] )
		);
	}
	printf(
		'<tr><th scope="row"><label for="gh-seo-home-desc">%1$s</label></th><td><textarea class="large-text" rows="2" id="gh-seo-home-desc" name="%2$s" maxlength="400">%3$s</textarea><p class="description">%4$s</p></td></tr>',
		esc_html__( 'Beschrijving homepage', 'goede-hosting' ),
		esc_attr( $field( 'home_desc' ) ),
		esc_textarea( $s['home_desc'] ),
		esc_html__( 'Leeg: automatisch uit de inhoud van de homepage. Andere pagina\'s krijgen automatisch een beschrijving uit hun samenvatting of eerste alinea\'s.', 'goede-hosting' )
	);
	$vars = array();
	foreach ( goede_hosting_seo_variables() as $var => $help ) {
		$vars[] = '<code>' . esc_html( $var ) . '</code> ' . esc_html( $help );
	}
	echo '<tr><th scope="row">' . esc_html__( 'Variabelen', 'goede-hosting' ) . '</th><td><p class="description">' . implode( '<br>', $vars ) . '</p></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
	echo '</tbody></table>';

	// Indexing.
	echo '<h2>' . esc_html__( 'Zoekmachines en sitemap', 'goede-hosting' ) . '</h2><table class="form-table" role="presentation"><tbody>';
	echo '<tr><th scope="row">' . esc_html__( 'Niet in zoekmachines (noindex)', 'goede-hosting' ) . '</th><td><fieldset>';
	$noindex_labels = array(
		'author' => __( 'Auteurspagina\'s', 'goede-hosting' ),
		'date'   => __( 'Datumarchieven', 'goede-hosting' ),
		'paged'  => __( 'Pagina 2, 3 … van overzichten', 'goede-hosting' ),
	);
	foreach ( goede_hosting_seo_taxonomies() as $taxonomy ) {
		$object                      = get_taxonomy( $taxonomy );
		$noindex_labels[ $taxonomy ] = $object ? $object->labels->name : $taxonomy;
	}
	foreach ( $noindex_labels as $key => $label ) {
		printf(
			'<label><input type="checkbox" name="%1$s" value="1"%2$s> %3$s</label><br>',
			esc_attr( $field( array( 'noindex', $key ) ) ),
			checked( ! empty( $s['noindex'][ $key ] ), true, false ),
			esc_html( $label )
		);
	}
	echo '<p class="description">' . esc_html__( 'Zoekresultaten en "niet gevonden" krijgen altijd noindex. Wat noindex is, staat ook niet in de sitemap.', 'goede-hosting' ) . '</p></fieldset></td></tr>';
	echo '<tr><th scope="row">' . esc_html__( 'Soorten inhoud uitsluiten', 'goede-hosting' ) . '</th><td><fieldset>';
	foreach ( goede_hosting_seo_post_types() as $type ) {
		$object = get_post_type_object( $type );
		printf(
			'<label><input type="checkbox" name="%1$s" value="1"%2$s> %3$s</label><br>',
			esc_attr( $field( array( 'exclude', $type ) ) ),
			checked( in_array( 'post_type:' . $type, (array) $s['exclude'], true ), true, false ),
			esc_html( $object ? $object->labels->name : $type )
		);
	}
	echo '<p class="description">' . esc_html__( 'Aangevinkt: noindex en niet in de sitemap.', 'goede-hosting' ) . '</p></fieldset></td></tr>';
	echo '<tr><th scope="row">' . esc_html__( 'Sitemap', 'goede-hosting' ) . '</th><td><a href="' . esc_url( home_url( '/wp-sitemap.xml' ) ) . '" target="_blank" rel="noopener">' . esc_html( home_url( '/wp-sitemap.xml' ) ) . '</a><p class="description">' . esc_html__( 'Meld dit adres aan in Google Search Console en Bing Webmaster Tools.', 'goede-hosting' ) . '</p></td></tr>';
	echo '</tbody></table>';

	// Social.
	echo '<h2 id="social">' . esc_html__( 'Delen op sociale media', 'goede-hosting' ) . '</h2><table class="form-table" role="presentation"><tbody>';
	goede_hosting_seo_image_row( __( 'Standaardafbeelding', 'goede-hosting' ), $field( 'image' ), (int) $s['image'], __( 'Voor pagina\'s zonder eigen afbeelding of uitgelichte afbeelding. Liefst 1200 × 630 pixels. Leeg: het logo of het site-icoon.', 'goede-hosting' ) );
	printf(
		'<tr><th scope="row"><label for="gh-seo-x">%1$s</label></th><td><input type="text" class="regular-text" id="gh-seo-x" name="%2$s" value="%3$s" placeholder="@jouwbedrijf"></td></tr>',
		esc_html__( 'X-account', 'goede-hosting' ),
		esc_attr( $field( 'twitter' ) ),
		esc_attr( $s['twitter'] )
	);
	echo '</tbody></table>';

	// Schema.
	$sc = $s['schema'];
	echo '<h2 id="schema">' . esc_html__( 'Bedrijf in zoekresultaten (schema)', 'goede-hosting' ) . '</h2>';
	echo '<p>' . esc_html__( 'Google leest deze gegevens voor het kennispaneel, Google Maps en rijkere zoekresultaten. Adres, telefoon, e-mail en KvK-nummer komen uit Bedrijfsgegevens.', 'goede-hosting' ) . '</p><ul class="gh-seo-checks">';
	foreach ( goede_hosting_seo_schema_checks() as $check ) {
		printf(
			'<li><span class="dashicons %1$s" style="color:%2$s" aria-hidden="true"></span> %3$s</li>',
			$check['ok'] ? 'dashicons-yes-alt' : 'dashicons-warning',
			$check['ok'] ? '#00a32a' : '#dba617',
			esc_html( $check['text'] )
		);
	}
	echo '</ul><table class="form-table" role="presentation"><tbody>';
	echo '<tr><th scope="row"><label for="gh-seo-org-type">' . esc_html__( 'Soort bedrijf', 'goede-hosting' ) . '</label></th><td><select id="gh-seo-org-type" name="' . esc_attr( $field( array( 'schema', 'type' ) ) ) . '">';
	foreach ( goede_hosting_seo_org_types() as $type => $label ) {
		echo '<option value="' . esc_attr( $type ) . '"' . selected( $sc['type'], $type, false ) . '>' . esc_html( $label ) . '</option>';
	}
	echo '</select><p class="description">' . esc_html__( 'Heeft het bedrijf een adres waar klanten komen? Kies dan geen "Organisatie".', 'goede-hosting' ) . '</p></td></tr>';
	$text_row = function ( $id, $label, $path, $value, $help = '', $placeholder = '', $css_class = 'regular-text' ) use ( $field ) {
		printf(
			'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><input type="text" class="%7$s" id="%1$s" name="%3$s" value="%4$s" placeholder="%5$s">%6$s</td></tr>',
			esc_attr( $id ),
			esc_html( $label ),
			esc_attr( $field( $path ) ),
			esc_attr( $value ),
			esc_attr( $placeholder ),
			'' !== $help ? '<p class="description">' . esc_html( $help ) . '</p>' : '', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped here.
			esc_attr( $css_class )
		);
	};
	$text_row( 'gh-seo-org-name', __( 'Bedrijfsnaam', 'goede-hosting' ), array( 'schema', 'name' ), $sc['name'], __( 'Leeg: de naam van de site.', 'goede-hosting' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
	goede_hosting_seo_image_row( __( 'Logo', 'goede-hosting' ), $field( array( 'schema', 'logo' ) ), (int) $sc['logo'], __( 'Leeg: het logo van het thema of het site-icoon. Liefst PNG of JPG (Google leest geen SVG).', 'goede-hosting' ) );
	printf(
		'<tr><th scope="row"><label for="gh-seo-same-as">%1$s</label></th><td><textarea class="large-text code" rows="3" id="gh-seo-same-as" name="%2$s" placeholder="https://www.linkedin.com/company/…">%3$s</textarea><p class="description">%4$s</p></td></tr>',
		esc_html__( 'Profielen', 'goede-hosting' ),
		esc_attr( $field( array( 'schema', 'same_as' ) ) ),
		esc_textarea( $sc['same_as'] ),
		esc_html__( 'Eén adres per regel: LinkedIn, Facebook, Instagram, Google Bedrijfsprofiel …', 'goede-hosting' )
	);
	printf(
		'<tr><th scope="row"><label for="gh-seo-hours">%1$s</label></th><td><textarea class="regular-text code" rows="3" id="gh-seo-hours" name="%2$s" placeholder="ma-vr 09:00-17:00&#10;za 10:00-14:00">%3$s</textarea><p class="description">%4$s</p></td></tr>',
		esc_html__( 'Openingstijden', 'goede-hosting' ),
		esc_attr( $field( array( 'schema', 'hours' ) ) ),
		esc_textarea( $sc['hours'] ),
		esc_html__( 'Eén regel per blok, bijvoorbeeld "ma-vr 09:00-17:00" of "di, do 13:00-21:00". Alleen voor bedrijven met een adres.', 'goede-hosting' )
	);
	$text_row( 'gh-seo-price', __( 'Prijsniveau', 'goede-hosting' ), array( 'schema', 'price_range' ), $sc['price_range'], __( 'Bijvoorbeeld "€€" of "€10 - €100". Mag leeg.', 'goede-hosting' ), '', 'small-text' );
	$text_row( 'gh-seo-country', __( 'Land', 'goede-hosting' ), array( 'schema', 'country' ), $sc['country'], __( 'Tweeletterige landcode (NL, BE …).', 'goede-hosting' ), 'NL', 'small-text' );
	$text_row( 'gh-seo-crumb-home', __( 'Kruimelpad: eerste stap', 'goede-hosting' ), array( 'schema', 'crumb_home' ), $sc['crumb_home'], __( 'Het blok "Kruimelpad" toont het pad op de site; zoekmachines krijgen het altijd.', 'goede-hosting' ), 'Home' );
	echo '</tbody></table>';

	// Redirects and IndexNow.
	echo '<h2>' . esc_html__( 'Doorverwijzingen en snel indexeren', 'goede-hosting' ) . '</h2><table class="form-table" role="presentation"><tbody>';
	printf(
		'<tr><th scope="row">%1$s</th><td><fieldset><label><input type="checkbox" name="%2$s" value="1"%3$s> %4$s</label><br><label><input type="checkbox" name="%5$s" value="1"%6$s> %7$s</label><p class="description"><a href="%8$s">%9$s</a></p></fieldset></td></tr>',
		esc_html__( 'Doorverwijzingen', 'goede-hosting' ),
		esc_attr( $field( array( 'redirects', 'auto' ) ) ),
		checked( ! empty( $s['redirects']['auto'] ), true, false ),
		esc_html__( 'Automatisch doorverwijzen als het adres van een pagina verandert', 'goede-hosting' ),
		esc_attr( $field( array( 'redirects', 'log_404' ) ) ),
		checked( ! empty( $s['redirects']['log_404'] ), true, false ),
		esc_html__( 'Bijhouden welke adressen "niet gevonden" geven (zonder IP-adressen)', 'goede-hosting' ),
		esc_url( admin_url( 'admin.php?page=goede-hosting-redirects' ) ),
		esc_html__( 'Naar Doorverwijzingen', 'goede-hosting' )
	);
	printf(
		'<tr><th scope="row">IndexNow</th><td><label><input type="checkbox" name="%1$s" value="1"%2$s> %3$s</label><p class="description">%4$s</p></td></tr>',
		esc_attr( $field( array( 'indexnow', 'on' ) ) ),
		checked( ! empty( $s['indexnow']['on'] ), true, false ),
		esc_html__( 'Bing, Yandex, Seznam en Naver direct laten weten dat een pagina nieuw of veranderd is', 'goede-hosting' ),
		esc_html( trim( __( 'Google doet (nog) niet mee; die leest de sitemap. De sleutel wordt automatisch gemaakt.', 'goede-hosting' ) . ' ' . goede_hosting_indexnow_status() ) )
	);
	echo '</tbody></table>';

	// Verification + files.
	echo '<h2>' . esc_html__( 'Verificatie en bestanden', 'goede-hosting' ) . '</h2><table class="form-table" role="presentation"><tbody>';
	foreach ( array(
		'google' => 'Google Search Console',
		'bing'   => 'Bing Webmaster Tools',
	) as $key => $label ) {
		printf(
			'<tr><th scope="row"><label for="gh-seo-v-%1$s">%2$s</label></th><td><input type="text" class="regular-text code" id="gh-seo-v-%1$s" name="%3$s" value="%4$s"><p class="description">%5$s</p></td></tr>',
			esc_attr( $key ),
			esc_html( $label ),
			esc_attr( $field( array( 'verify', $key ) ) ),
			esc_attr( $s['verify'][ $key ] ),
			esc_html__( 'De code uit de HTML-tag (de hele tag plakken mag ook).', 'goede-hosting' )
		);
	}
	$physical = file_exists( ABSPATH . 'robots.txt' );
	printf(
		'<tr><th scope="row"><label for="gh-seo-robots">%1$s</label></th><td><textarea class="large-text code" rows="4" id="gh-seo-robots" name="%2$s"%3$s>%4$s</textarea><p class="description">%5$s <a href="%6$s" target="_blank" rel="noopener">robots.txt</a></p></td></tr>',
		esc_html__( 'Extra regels robots.txt', 'goede-hosting' ),
		esc_attr( $field( 'robots_extra' ) ),
		$physical ? ' disabled' : '',
		esc_textarea( $s['robots_extra'] ),
		esc_html( $physical ? __( 'Er staat een echt robots.txt-bestand op de server; dat gaat voor. Pas dat bestand aan of verwijder het.', 'goede-hosting' ) : __( 'Bijvoorbeeld "Disallow: /zoeken/". De sitemap staat er al in.', 'goede-hosting' ) ),
		esc_url( home_url( '/robots.txt' ) )
	);
	printf(
		'<tr><th scope="row">llms.txt</th><td><label><input type="checkbox" name="%1$s" value="1"%2$s> %3$s</label><p><textarea class="large-text" rows="2" name="%4$s" placeholder="%5$s">%6$s</textarea></p><p class="description">%7$s <a href="%8$s" target="_blank" rel="noopener">llms.txt</a></p></td></tr>',
		esc_attr( $field( 'llms' ) ),
		checked( ! empty( $s['llms'] ), true, false ),
		esc_html__( 'Overzicht van de site voor AI-assistenten (llms.txt)', 'goede-hosting' ),
		esc_attr( $field( 'llms_intro' ) ),
		esc_attr__( 'Korte omschrijving van het bedrijf (leeg: de beschrijving van de homepage)', 'goede-hosting' ),
		esc_textarea( $s['llms_intro'] ),
		esc_html__( 'Bevat alleen gepubliceerde pagina\'s die niet op noindex staan.', 'goede-hosting' ),
		esc_url( home_url( '/llms.txt' ) )
	);
	echo '</tbody></table>';

	submit_button();
	echo '</form>';
	goede_hosting_seo_transfer_box();
	echo '</div>';
	?>
	<script>
	( function () {
		if ( ! window.wp || ! wp.media ) { return; }
		document.querySelectorAll( '.gh-seo-image' ).forEach( function ( row ) {
			var input = row.querySelector( 'input' ), img = row.querySelector( 'img' ), frame;
			row.querySelector( '.gh-seo-image-pick' ).addEventListener( 'click', function () {
				frame = frame || wp.media( { library: { type: 'image' }, multiple: false } );
				frame.off( 'select' ).on( 'select', function () {
					var a = frame.state().get( 'selection' ).first().toJSON();
					input.value = a.id;
					img.src = ( a.sizes && a.sizes.medium ? a.sizes.medium.url : a.url );
					img.style.display = 'block';
				} );
				frame.open();
			} );
			row.querySelector( '.gh-seo-image-clear' ).addEventListener( 'click', function () { input.value = 0; img.style.display = 'none'; } );
		} );
	} )();
	</script>
	<?php
}

/**
 * A row with an image picker (media library).
 *
 * @param string $label Label.
 * @param string $name  Field name.
 * @param int    $id    Attachment ID.
 * @param string $help  Help text.
 */
function goede_hosting_seo_image_row( $label, $name, $id, $help ) {
	$image = $id ? wp_get_attachment_image_url( $id, 'medium' ) : '';
	printf(
		'<tr><th scope="row">%1$s</th><td class="gh-seo-image"><input type="hidden" name="%2$s" value="%3$s"><img src="%4$s" alt="" style="max-width:300px;height:auto;display:%5$s;margin-bottom:8px;border:1px solid #dcdcde"><br><button type="button" class="button gh-seo-image-pick">%6$s</button> <button type="button" class="button-link gh-seo-image-clear">%7$s</button><p class="description">%8$s</p></td></tr>',
		esc_html( $label ),
		esc_attr( $name ),
		esc_attr( (string) (int) $id ),
		esc_url( (string) $image ),
		$image ? 'block' : 'none',
		esc_html__( 'Afbeelding kiezen', 'goede-hosting' ),
		esc_html__( 'Weghalen', 'goede-hosting' ),
		esc_html( $help )
	);
}

// -----------------------------------------------------------------------------
// Go-live checklist
// -----------------------------------------------------------------------------

/**
 * Everything worth checking before (and after) a site goes live.
 *
 * @return array<int, array{ok: bool, text: string, link?: string, label?: string}>
 */
function goede_hosting_seo_golive_checks() {
	$s      = goede_hosting_seo_settings();
	$front  = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
	$checks = array();
	$add    = function ( $ok, $good, $bad, $link = '', $label = '' ) use ( &$checks ) {
		$checks[] = array_filter(
			array(
				'ok'    => (bool) $ok,
				'text'  => $ok ? $good : $bad,
				'link'  => $ok ? '' : $link,
				'label' => $ok ? '' : $label,
			),
			fn( $v ) => '' !== $v
		) + array( 'ok' => (bool) $ok );
	};
	$add( (bool) get_option( 'blog_public' ), __( 'Zoekmachines mogen de site bekijken.', 'goede-hosting' ), __( 'Zoekmachines worden ontmoedigd: de hele site staat op noindex.', 'goede-hosting' ), admin_url( 'options-reading.php' ), __( 'Aanpassen', 'goede-hosting' ) );
	$add( '' !== (string) get_option( 'permalink_structure' ), __( 'Nette adressen (permalinks) staan aan.', 'goede-hosting' ), __( 'Adressen zijn nog ?p=123: kies een nette structuur.', 'goede-hosting' ), admin_url( 'options-permalink.php' ), __( 'Aanpassen', 'goede-hosting' ) );
	$add( '' !== (string) $s['verify']['google'], __( 'Google Search Console-code staat erin.', 'goede-hosting' ), __( 'Nog geen Google Search Console-code (niet nodig als je via DNS hebt geverifieerd).', 'goede-hosting' ), '#gh-seo-v-google', __( 'Invullen', 'goede-hosting' ) );
	$own_desc = '' !== trim( (string) $s['home_desc'] ) || ( $front && '' !== (string) get_post_meta( $front, '_gh_seo_desc', true ) );
	$add( $own_desc, __( 'De homepage heeft een eigen beschrijving.', 'goede-hosting' ), __( 'De homepage heeft nog geen eigen beschrijving (nu automatisch).', 'goede-hosting' ), '#gh-seo-home-desc', __( 'Schrijven', 'goede-hosting' ) );
	$add( (bool) goede_hosting_seo_image( (int) $s['image'] ), __( 'Er is een afbeelding voor delen op sociale media.', 'goede-hosting' ), __( 'Geen afbeelding voor delen op sociale media (ook geen logo).', 'goede-hosting' ), '#social', __( 'Kiezen', 'goede-hosting' ) );
	$add( (bool) get_option( 'site_icon' ), __( 'Er is een site-icoon (staat naast de site in Google).', 'goede-hosting' ), __( 'Geen site-icoon: Google toont dan een leeg wereldbolletje.', 'goede-hosting' ), admin_url( 'options-general.php' ), __( 'Instellen', 'goede-hosting' ) );
	$privacy = (int) get_option( 'wp_page_for_privacy_policy' );
	$add( $privacy && 'publish' === get_post_status( $privacy ), __( 'De privacyverklaring is gepubliceerd.', 'goede-hosting' ), __( 'Geen gepubliceerde privacyverklaring ingesteld.', 'goede-hosting' ), admin_url( 'options-privacy.php' ), __( 'Instellen', 'goede-hosting' ) );
	$schema = array_filter( goede_hosting_seo_schema_checks(), fn( $c ) => ! $c['ok'] );
	/* translators: %d: number of points. */
	$add( ! $schema, __( 'Bedrijfsgegevens voor zoekmachines zijn compleet.', 'goede-hosting' ), sprintf( _n( 'Bedrijfsgegevens voor zoekmachines: %d punt open.', 'Bedrijfsgegevens voor zoekmachines: %d punten open.', count( $schema ), 'goede-hosting' ), count( $schema ) ), '#schema', __( 'Bekijken', 'goede-hosting' ) );
	return $checks;
}

/**
 * The checklist box at the top of the settings page.
 */
function goede_hosting_seo_golive_box() {
	$checks = goede_hosting_seo_golive_checks();
	$open   = count( array_filter( $checks, fn( $c ) => ! $c['ok'] ) );
	echo '<div class="card" style="max-width:820px;margin:12px 0 20px"><h2 style="margin-top:8px">' . esc_html( $open ? __( 'Klaar voor de start?', 'goede-hosting' ) : __( 'Klaar voor de start', 'goede-hosting' ) ) . '</h2>';
	/* translators: 1: done, 2: total. */
	echo '<p>' . esc_html( sprintf( __( '%1$d van de %2$d punten in orde.', 'goede-hosting' ), count( $checks ) - $open, count( $checks ) ) ) . '</p><ul class="gh-seo-checks">';
	foreach ( $checks as $check ) {
		printf(
			'<li><span class="dashicons %1$s" style="color:%2$s" aria-hidden="true"></span> %3$s%4$s</li>',
			$check['ok'] ? 'dashicons-yes-alt' : 'dashicons-warning',
			$check['ok'] ? '#00a32a' : '#dba617',
			esc_html( $check['text'] ),
			! empty( $check['link'] ) ? ' <a href="' . esc_url( $check['link'] ) . '">' . esc_html( $check['label'] ) . '</a>' : '' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped here.
		);
	}
	$sitemap = rawurlencode( home_url( '/' ) );
	echo '</ul><p class="description">' . esc_html__( 'Na de livegang: meld de sitemap aan in Google Search Console en Bing Webmaster Tools.', 'goede-hosting' ) . ' <a href="' . esc_url( 'https://search.google.com/search-console/sitemaps?resource_id=' . $sitemap ) . '" target="_blank" rel="noopener noreferrer">Search Console</a> · <a href="https://www.bing.com/webmasters/sitemaps" target="_blank" rel="noopener noreferrer">Bing</a></p></div>';
}

// -----------------------------------------------------------------------------
// Settings from one site to another
// -----------------------------------------------------------------------------

/**
 * The stored settings in the shape of the settings form (what the sanitiser expects).
 *
 * @param array $settings Stored settings.
 * @return array
 */
function goede_hosting_seo_settings_to_input( $settings ) {
	$exclude = array();
	foreach ( (array) ( $settings['exclude'] ?? array() ) as $item ) {
		if ( is_string( $item ) && 0 === strpos( $item, 'post_type:' ) ) {
			$exclude[ substr( $item, 10 ) ] = 1;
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
	$current = goede_hosting_seo_settings();
	// Images are attachments of the other site: keep this site's own.
	$data['image'] = $current['image'];
	if ( isset( $data['schema'] ) && is_array( $data['schema'] ) ) {
		$data['schema']['logo'] = $current['schema']['logo'];
	}
	unset( $data['indexnow']['key'] );
	$input = goede_hosting_seo_settings_to_input( array_replace( $current, $data ) );
	$clean = goede_hosting_seo_sanitize( $input );
	// The sanitiser of register_setting would run a second time on the stored shape.
	$filters = $GLOBALS['wp_filter'][ 'sanitize_option_' . GOEDE_HOSTING_SEO_OPTION ] ?? null;
	unset( $GLOBALS['wp_filter'][ 'sanitize_option_' . GOEDE_HOSTING_SEO_OPTION ] );
	update_option( GOEDE_HOSTING_SEO_OPTION, $clean );
	if ( $filters ) {
		$GLOBALS['wp_filter'][ 'sanitize_option_' . GOEDE_HOSTING_SEO_OPTION ] = $filters; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restores the filters removed above.
	}
	return true;
}

/**
 * Downloads the settings (and optionally the redirects) as JSON.
 */
function goede_hosting_seo_export_settings() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Je mag dit niet doen.', 'goede-hosting' ), 403 );
	}
	check_admin_referer( 'gh_seo_export_settings' );
	$settings = goede_hosting_seo_settings();
	unset( $settings['indexnow']['key'], $settings['image'], $settings['schema']['logo'], $settings['verify'] );
	$data = array(
		'plugin'   => 'goede-hosting-seo',
		'version'  => GOEDE_HOSTING_VERSION,
		'site'     => home_url( '/' ),
		'settings' => $settings,
	);
	if ( ! empty( $_GET['redirects'] ) ) {
		global $wpdb;
		$t                 = goede_hosting_redirect_tables();
		$data['redirects'] = (array) $wpdb->get_results( "SELECT source, target, code, regex, note FROM {$t['redirects']} ORDER BY id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
	}
	nocache_headers();
	header( 'Content-Type: application/json; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="seo-instellingen-' . sanitize_file_name( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) . '.json"' );
	echo wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download.
	exit;
}
add_action( 'admin_post_gh_seo_export_settings', 'goede_hosting_seo_export_settings' );

/**
 * Imports settings (and redirects) from a JSON export.
 */
function goede_hosting_seo_import_settings() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Je mag dit niet doen.', 'goede-hosting' ), 403 );
	}
	check_admin_referer( 'gh_seo_import_settings' );
	$json = (string) wp_unslash( $_POST['json'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- decoded and sanitised below.
	if ( ! empty( $_FILES['file']['tmp_name'] ) && is_uploaded_file( $_FILES['file']['tmp_name'] ) && (int) ( $_FILES['file']['size'] ?? 0 ) <= MB_IN_BYTES ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- a temp path from PHP.
		$json = (string) file_get_contents( $_FILES['file']['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- local uploaded temp file.
	}
	$data    = json_decode( $json, true );
	$message = __( 'Dit is geen export van Goede Hosting SEO.', 'goede-hosting' );
	$type    = 'error';
	if ( is_array( $data ) && 'goede-hosting-seo' === ( $data['plugin'] ?? '' ) && is_array( $data['settings'] ?? null ) ) {
		goede_hosting_seo_apply_settings( $data['settings'], true );
		$done = 0;
		if ( ! empty( $_POST['redirects'] ) && is_array( $data['redirects'] ?? null ) ) {
			foreach ( array_slice( $data['redirects'], 0, 5000 ) as $row ) {
				if ( is_array( $row ) && ! is_wp_error( goede_hosting_redirect_save( array_map( fn( $v ) => is_scalar( $v ) ? (string) $v : '', $row ) + array( 'origin' => 'import' ) ) ) ) {
					++$done;
				}
			}
		}
		/* translators: %d: number of redirects. */
		$message = __( 'Instellingen overgenomen. Afbeeldingen, logo en verificatiecodes horen bij elke site apart en zijn niet veranderd.', 'goede-hosting' ) . ( $done ? ' ' . sprintf( _n( '%d doorverwijzing geïmporteerd.', '%d doorverwijzingen geïmporteerd.', $done, 'goede-hosting' ), $done ) : '' );
		$type    = 'success';
	}
	set_transient(
		'gh_seo_settings_notice_' . get_current_user_id(),
		array(
			'message' => $message,
			'type'    => $type,
		),
		MINUTE_IN_SECONDS
	);
	wp_safe_redirect( admin_url( 'admin.php?page=goede-hosting-seo' ) );
	exit;
}
add_action( 'admin_post_gh_seo_import_settings', 'goede_hosting_seo_import_settings' );

/**
 * The export / import box under the settings form.
 */
function goede_hosting_seo_transfer_box() {
	echo '<hr><h2 id="overzetten">' . esc_html__( 'Instellingen overzetten naar een andere site', 'goede-hosting' ) . '</h2>';
	echo '<p>' . esc_html__( 'Download de instellingen van deze site en zet ze op een nieuwe site in één keer goed. Afbeeldingen, logo en verificatiecodes horen bij elke site apart en gaan niet mee.', 'goede-hosting' ) . '</p><p>';
	$base = add_query_arg( 'action', 'gh_seo_export_settings', admin_url( 'admin-post.php' ) );
	echo '<a class="button" href="' . esc_url( wp_nonce_url( $base, 'gh_seo_export_settings' ) ) . '">' . esc_html__( 'Instellingen downloaden', 'goede-hosting' ) . '</a> ';
	echo '<a class="button" href="' . esc_url( wp_nonce_url( add_query_arg( 'redirects', 1, $base ), 'gh_seo_export_settings' ) ) . '">' . esc_html__( 'Met doorverwijzingen', 'goede-hosting' ) . '</a></p>';
	echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="gh_seo_import_settings">';
	wp_nonce_field( 'gh_seo_import_settings' );
	echo '<p><input type="file" name="file" accept=".json,application/json"></p><p><textarea name="json" rows="3" class="large-text code" placeholder="' . esc_attr__( 'Of plak de inhoud van het bestand hier', 'goede-hosting' ) . '"></textarea></p>';
	echo '<p><label><input type="checkbox" name="redirects" value="1"> ' . esc_html__( 'Doorverwijzingen uit het bestand ook overnemen', 'goede-hosting' ) . '</label></p>';
	submit_button( __( 'Instellingen overnemen', 'goede-hosting' ), 'secondary', 'submit', false );
	echo '</form><p class="description">' . esc_html__( 'Voor nieuwe sites kan het ook in één keer: zet de instellingen in het inhoudspakket ("seo" in manifest.json) of geef ze mee met het filter goede_hosting_seo_defaults.', 'goede-hosting' ) . '</p>';
}

