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
	$input    = is_array( $input ) ? $input : array();
	$defaults = goede_hosting_seo_defaults();
	$out      = array(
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
	);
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
	$image = $s['image'] ? wp_get_attachment_image_url( (int) $s['image'], 'medium' ) : '';
	echo '<h2>' . esc_html__( 'Delen op sociale media', 'goede-hosting' ) . '</h2><table class="form-table" role="presentation"><tbody>';
	printf(
		'<tr><th scope="row">%1$s</th><td><input type="hidden" id="gh-seo-image" name="%2$s" value="%3$s"><img id="gh-seo-image-preview" src="%4$s" alt="" style="max-width:300px;height:auto;display:%5$s;margin-bottom:8px;border:1px solid #dcdcde"><br><button type="button" class="button" id="gh-seo-image-pick">%6$s</button> <button type="button" class="button-link" id="gh-seo-image-clear">%7$s</button><p class="description">%8$s</p></td></tr>',
		esc_html__( 'Standaardafbeelding', 'goede-hosting' ),
		esc_attr( $field( 'image' ) ),
		esc_attr( (string) (int) $s['image'] ),
		esc_url( (string) $image ),
		$image ? 'block' : 'none',
		esc_html__( 'Afbeelding kiezen', 'goede-hosting' ),
		esc_html__( 'Weghalen', 'goede-hosting' ),
		esc_html__( 'Voor pagina\'s zonder eigen afbeelding of uitgelichte afbeelding. Liefst 1200 × 630 pixels. Leeg: het logo of het site-icoon.', 'goede-hosting' )
	);
	printf(
		'<tr><th scope="row"><label for="gh-seo-x">%1$s</label></th><td><input type="text" class="regular-text" id="gh-seo-x" name="%2$s" value="%3$s" placeholder="@jouwbedrijf"></td></tr>',
		esc_html__( 'X-account', 'goede-hosting' ),
		esc_attr( $field( 'twitter' ) ),
		esc_attr( $s['twitter'] )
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
	echo '</form></div>';
	?>
	<script>
	( function () {
		var pick = document.getElementById( 'gh-seo-image-pick' );
		if ( ! pick || ! window.wp || ! wp.media ) { return; }
		var input = document.getElementById( 'gh-seo-image' ), img = document.getElementById( 'gh-seo-image-preview' ), frame;
		pick.addEventListener( 'click', function () {
			frame = frame || wp.media( { library: { type: 'image' }, multiple: false } );
			frame.off( 'select' ).on( 'select', function () {
				var a = frame.state().get( 'selection' ).first().toJSON();
				input.value = a.id;
				img.src = ( a.sizes && a.sizes.medium ? a.sizes.medium.url : a.url );
				img.style.display = 'block';
			} );
			frame.open();
		} );
		document.getElementById( 'gh-seo-image-clear' ).addEventListener( 'click', function () { input.value = 0; img.style.display = 'none'; } );
	} )();
	</script>
	<?php
}
