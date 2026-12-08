<?php
/**
 * SEO module: Goede Hosting > SEO (everyone with goede_hosting_seo_capability(),
 * by default Editors and Administrators). One page, sensible defaults already
 * filled in; everything is optional. Administrators only: the Search Console and
 * Bing verification codes (they prove ownership of the site to those services)
 * and moving settings between sites (that also brings redirects).
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Menu item.
 */
function goede_hosting_seo_menu() {
	add_submenu_page( 'goede-hosting', __( 'SEO', 'goede-hosting' ), __( 'SEO', 'goede-hosting' ), goede_hosting_seo_capability(), 'goede-hosting-seo', 'goede_hosting_seo_page' );
}
add_action( 'admin_menu', 'goede_hosting_seo_menu', 20 );

/**
 * Lets options.php save the SEO settings with the SEO capability (it asks for
 * manage_options otherwise).
 *
 * @return string
 */
function goede_hosting_seo_option_page_capability() {
	return goede_hosting_seo_capability();
}
add_filter( 'option_page_capability_goede_hosting_seo', 'goede_hosting_seo_option_page_capability' );

/**
 * Whether the current user may change the parts of the SEO settings that stay
 * for administrators (verification codes, moving settings between sites).
 *
 * @return bool
 */
function goede_hosting_seo_can_admin() {
	return current_user_can( 'manage_options' );
}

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
 * Badge "Automatisch" / "Zelf ingevuld" with a way back to automatic.
 *
 * @param string|string[] $path    Setting path.
 * @param string          $target  ID of the field.
 * @param string          $fallback Default value (what "automatic" puts back).
 * @return string HTML.
 */
function goede_hosting_seo_setting_badge( $path, $target, $fallback = '' ) {
	if ( ! goede_hosting_seo_setting_is_own( $path ) ) {
		return ' <span class="gh-seo-badge gh-seo-badge--auto">' . esc_html__( 'Automatisch', 'goede-hosting' ) . '</span>';
	}
	return ' <span class="gh-seo-badge gh-seo-badge--own">' . esc_html__( 'Zelf ingevuld', 'goede-hosting' ) . '</span> <button type="button" class="button-link gh-seo-reset" data-target="' . esc_attr( $target ) . '" data-default="' . esc_attr( $fallback ) . '">' . esc_html__( 'Terug naar automatisch', 'goede-hosting' ) . '</button>';
}

/**
 * The settings page.
 */
function goede_hosting_seo_page() {
	if ( ! current_user_can( goede_hosting_seo_capability() ) ) {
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
	goede_hosting_seo_flash_render( 'seo' );
	goede_hosting_seo_golive_box();
	echo '<form method="post" action="options.php">';
	settings_fields( 'goede_hosting_seo' );
	echo '<input type="hidden" name="' . esc_attr( $field( '_form' ) ) . '" value="1">';

	goede_hosting_seo_section_titles( $s, $field );
	goede_hosting_seo_section_indexing( $s, $field );
	goede_hosting_seo_section_social( $s, $field );
	if ( function_exists( 'goede_hosting_seo_org_types' ) ) {
		goede_hosting_seo_section_schema( $s, $field );
	}
	if ( function_exists( 'goede_hosting_redirect_tables' ) || function_exists( 'goede_hosting_indexnow_key' ) ) {
		goede_hosting_seo_section_redirects( $s, $field );
	}
	goede_hosting_seo_section_files( $s, $field );

	submit_button();
	echo '</form>';
	if ( goede_hosting_seo_can_admin() ) {
		goede_hosting_seo_transfer_box();
	}
	echo '</div>';
	?>
	<style>
	.gh-seo-badge { display: inline-block; margin-left: 6px; padding: 0 6px; border-radius: 8px; font-size: 11px; font-weight: 400; line-height: 18px; vertical-align: middle; }
	.gh-seo-badge--auto { background: #f0f0f1; color: #50575e; }
	.gh-seo-badge--own { background: #e5f0fa; color: #135e96; }
	.gh-seo-badge--import { background: #f1e9fb; color: #6b3fa0; }
	.gh-seo-reset { display: block; margin-top: 2px; font-size: 11px; }
	</style>
	<script>
	document.querySelectorAll( '.gh-seo-reset' ).forEach( function ( button ) {
		button.addEventListener( 'click', function () {
			var field = document.getElementById( button.getAttribute( 'data-target' ) );
			if ( field ) {
				field.value = button.getAttribute( 'data-default' );
				field.focus();
			}
			var badge = button.previousElementSibling;
			if ( badge ) {
				badge.textContent = <?php echo wp_json_encode( __( 'Automatisch na opslaan', 'goede-hosting' ) ); ?>;
				badge.className = 'gh-seo-badge gh-seo-badge--auto';
			}
			button.remove();
		} );
	} );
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
	$admin  = goede_hosting_seo_can_admin();
	$add    = function ( $ok, $good, $bad, $link = '', $label = '' ) use ( &$checks, $admin ) {
		// Links to WordPress' own settings screens only for those who may open them.
		if ( ! $admin && 0 === strpos( $link, admin_url( 'options-' ) ) ) {
			$link = '';
		}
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
	// Most sites verify through DNS: no code here is fine, so this never counts as open.
	$add( true, '' !== (string) $s['verify']['google'] ? __( 'Google Search Console-code staat erin.', 'goede-hosting' ) : __( 'Search Console: geen code ingevuld (niet nodig bij verificatie via DNS).', 'goede-hosting' ), '' );
	$own_desc = '' !== trim( (string) $s['home_desc'] ) || ( $front && '' !== (string) get_post_meta( $front, '_gh_seo_desc', true ) );
	// An automatic description is fine; only a home page without any text needs one.
	$has_desc = $own_desc || ( $front && '' !== goede_hosting_seo_post_auto( get_post( $front ) ) );
	$add( $has_desc, $own_desc ? __( 'De homepage heeft een eigen beschrijving.', 'goede-hosting' ) : __( 'De homepage krijgt een automatische beschrijving uit de inhoud (een eigen tekst kan in de pagina, paneel SEO).', 'goede-hosting' ), __( 'De homepage heeft geen tekst voor een beschrijving: schrijf er een.', 'goede-hosting' ), $front ? (string) get_edit_post_link( $front, 'raw' ) : '#gh-seo-home-desc', __( 'Schrijven', 'goede-hosting' ) );
	$add( (bool) goede_hosting_seo_image( (int) $s['image'] ), __( 'Er is een afbeelding voor delen op sociale media.', 'goede-hosting' ), __( 'Geen afbeelding voor delen op sociale media (ook geen logo).', 'goede-hosting' ), '#social', __( 'Kiezen', 'goede-hosting' ) );
	$add( (bool) get_option( 'site_icon' ), __( 'Er is een site-icoon (staat naast de site in Google).', 'goede-hosting' ), __( 'Geen site-icoon: Google toont dan een leeg wereldbolletje.', 'goede-hosting' ), admin_url( 'options-general.php' ), __( 'Instellen', 'goede-hosting' ) );
	$privacy = (int) get_option( 'wp_page_for_privacy_policy' );
	$add( $privacy && 'publish' === get_post_status( $privacy ), __( 'De privacyverklaring is gepubliceerd.', 'goede-hosting' ), __( 'Geen gepubliceerde privacyverklaring ingesteld.', 'goede-hosting' ), admin_url( 'options-privacy.php' ), __( 'Instellen', 'goede-hosting' ) );
	$schema = function_exists( 'goede_hosting_seo_schema_checks' ) ? array_filter( goede_hosting_seo_schema_checks(), fn( $c ) => ! $c['ok'] ) : array();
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
 * Downloads the settings (and optionally the redirects) as JSON.
 */
function goede_hosting_seo_export_settings() {
	goede_hosting_seo_admin_guard( 'gh_seo_export_settings' );
	// phpcs:disable WordPress.Security.NonceVerification -- checked in goede_hosting_seo_admin_guard().
	$settings = goede_hosting_seo_settings_export_data();
	$data     = array(
		'plugin'   => 'goede-hosting-seo',
		'version'  => GOEDE_HOSTING_VERSION,
		'site'     => home_url( '/' ),
		'settings' => $settings,
	);
	if ( ! empty( $_GET['redirects'] ) && function_exists( 'goede_hosting_redirect_tables' ) ) {
		global $wpdb;
		$t                 = goede_hosting_redirect_tables();
		$data['redirects'] = (array) $wpdb->get_results( "SELECT source, target, code, regex, note FROM {$t['redirects']} ORDER BY id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
	}
	nocache_headers();
	header( 'Content-Type: application/json; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="seo-instellingen-' . sanitize_file_name( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) . '.json"' );
	echo wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download.
	exit;
	// phpcs:enable
}
add_action( 'admin_post_gh_seo_export_settings', 'goede_hosting_seo_export_settings' );

/**
 * Imports settings (and redirects) from a JSON export.
 */
function goede_hosting_seo_import_settings() {
	goede_hosting_seo_admin_guard( 'gh_seo_import_settings' );
	// phpcs:disable WordPress.Security.NonceVerification -- checked in goede_hosting_seo_admin_guard().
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
		if ( ! empty( $_POST['redirects'] ) && is_array( $data['redirects'] ?? null ) && function_exists( 'goede_hosting_redirect_save' ) ) {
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
	goede_hosting_seo_flash( 'seo', $message, $type );
	wp_safe_redirect( admin_url( 'admin.php?page=goede-hosting-seo' ) );
	exit;
	// phpcs:enable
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

/**
 * Marks a group as shown on the form: only then do its unticked boxes mean "off"
 * (a group of a switched-off sub-module keeps what it had).
 *
 * @param callable $field Field name builder.
 * @param string   $group Settings group.
 */
function goede_hosting_seo_section_shown( $field, $group ) {
	echo '<input type="hidden" name="' . esc_attr( $field( '_shown' ) ) . '[]" value="' . esc_attr( $group ) . '">';
}

/**
 * Settings page section: Titles and descriptions.
 *
 * @param array    $s     Settings.
 * @param callable $field Field name builder.
 */
function goede_hosting_seo_section_titles( $s, $field ) {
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
			'<tr><th scope="row"><label for="gh-seo-t-%1$s">%2$s</label>%5$s</th><td><input type="text" class="large-text" id="gh-seo-t-%1$s" name="%3$s" value="%4$s"></td></tr>',
			esc_attr( $key ),
			esc_html( $label ),
			esc_attr( $field( array( 'titles', $key ) ) ),
			esc_attr( $s['titles'][ $key ] ),
			goede_hosting_seo_setting_badge( array( 'titles', $key ), 'gh-seo-t-' . $key, goede_hosting_seo_defaults()['titles'][ $key ] ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the function.
		);
	}
	$front = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
	if ( $front && '' === trim( (string) $s['home_desc'] ) ) {
		// One place for it: the front page's own SEO panel (no second field here).
		printf(
			'<tr><th scope="row">%1$s</th><td><p>%2$s <a href="%3$s">%4$s</a></p><input type="hidden" name="%5$s" value=""></td></tr>',
			esc_html__( 'Beschrijving homepage', 'goede-hosting' ),
			esc_html__( 'De homepage is een pagina: titel en beschrijving staan in die pagina, paneel SEO. Leeg is automatisch uit de inhoud.', 'goede-hosting' ),
			esc_url( (string) get_edit_post_link( $front ) ),
			esc_html__( 'Homepage bewerken', 'goede-hosting' ),
			esc_attr( $field( 'home_desc' ) )
		);
	} else {
		printf(
			'<tr><th scope="row"><label for="gh-seo-home-desc">%1$s</label>%5$s</th><td><textarea class="large-text" rows="2" id="gh-seo-home-desc" name="%2$s" maxlength="400">%3$s</textarea><p class="description">%4$s</p></td></tr>',
			esc_html__( 'Beschrijving homepage', 'goede-hosting' ),
			esc_attr( $field( 'home_desc' ) ),
			esc_textarea( $s['home_desc'] ),
			esc_html__( 'Leeg: automatisch uit de inhoud van de homepage. Andere pagina\'s krijgen automatisch een beschrijving uit hun samenvatting of eerste alinea\'s.', 'goede-hosting' ),
			goede_hosting_seo_setting_badge( 'home_desc', 'gh-seo-home-desc' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the function.
		);
	}
	$vars = array();
	foreach ( goede_hosting_seo_variables() as $var => $help ) {
		$vars[] = '<code>' . esc_html( $var ) . '</code> ' . esc_html( $help );
	}
	echo '<tr><th scope="row">' . esc_html__( 'Variabelen', 'goede-hosting' ) . '</th><td><p class="description">' . implode( '<br>', $vars ) . '</p></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
	echo '</tbody></table>';
}

/**
 * Settings page section: Search engines and sitemap.
 *
 * @param array    $s     Settings.
 * @param callable $field Field name builder.
 */
function goede_hosting_seo_section_indexing( $s, $field ) {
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
}

/**
 * Settings page section: Sharing on social media.
 *
 * @param array    $s     Settings.
 * @param callable $field Field name builder.
 */
function goede_hosting_seo_section_social( $s, $field ) {
	echo '<h2 id="social">' . esc_html__( 'Delen op sociale media', 'goede-hosting' ) . '</h2><table class="form-table" role="presentation"><tbody>';
	goede_hosting_seo_image_row( __( 'Standaardafbeelding', 'goede-hosting' ), $field( 'image' ), (int) $s['image'], __( 'Voor pagina\'s zonder eigen afbeelding of uitgelichte afbeelding. Liefst 1200 × 630 pixels. Leeg: het logo of het site-icoon.', 'goede-hosting' ) );
	printf(
		'<tr><th scope="row"><label for="gh-seo-x">%1$s</label>%5$s</th><td><input type="text" class="regular-text" id="gh-seo-x" name="%2$s" value="%3$s" placeholder="%4$s"><p class="description">%6$s</p></td></tr>',
		esc_html__( 'X-account', 'goede-hosting' ),
		esc_attr( $field( 'twitter' ) ),
		esc_attr( $s['twitter'] ),
		esc_attr( '' !== goede_hosting_seo_twitter_handle() ? '@' . goede_hosting_seo_twitter_handle() : '@jouwbedrijf' ),
		goede_hosting_seo_setting_badge( 'twitter', 'gh-seo-x' ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the function.
		esc_html__( 'Leeg: uit een x.com- of twitter.com-adres bij Profielen.', 'goede-hosting' )
	);
	echo '</tbody></table>';
}

/**
 * Settings page section: The organisation for search results (sub-module seo-schema).
 *
 * @param array    $s     Settings.
 * @param callable $field Field name builder.
 */
function goede_hosting_seo_section_schema( $s, $field ) {
	goede_hosting_seo_section_shown( $field, 'schema' );
	$sc = $s['schema'];
	echo '<h2 id="schema">' . esc_html__( 'Bedrijf in zoekresultaten (schema)', 'goede-hosting' ) . '</h2>';
	echo '<p>' . esc_html__( 'Google leest deze gegevens voor het kennispaneel, Google Maps en rijkere zoekresultaten. Adres, telefoon, e-mail en KvK-nummer komen uit Bedrijfsgegevens.', 'goede-hosting' ) . '</p><ul class="gh-seo-checks">';
	foreach ( function_exists( 'goede_hosting_seo_schema_checks' ) ? goede_hosting_seo_schema_checks() : array() as $check ) {
		printf(
			'<li><span class="dashicons %1$s" style="color:%2$s" aria-hidden="true"></span> %3$s</li>',
			$check['ok'] ? 'dashicons-yes-alt' : 'dashicons-warning',
			$check['ok'] ? '#00a32a' : '#dba617',
			esc_html( $check['text'] )
		);
	}
	echo '</ul><table class="form-table" role="presentation"><tbody>';
	echo '<tr><th scope="row"><label for="gh-seo-org-type">' . esc_html__( 'Soort bedrijf', 'goede-hosting' ) . '</label></th><td><select id="gh-seo-org-type" name="' . esc_attr( $field( array( 'schema', 'type' ) ) ) . '">';
	$types = goede_hosting_seo_org_types();
	/* translators: %s: the type that is used now. */
	echo '<option value=""' . selected( $sc['type'], '', false ) . '>' . esc_html( sprintf( __( 'Automatisch (%s)', 'goede-hosting' ), $types[ goede_hosting_seo_org_type_auto() ] ?? '' ) ) . '</option>';
	foreach ( $types as $type => $label ) {
		echo '<option value="' . esc_attr( $type ) . '"' . selected( $sc['type'], $type, false ) . '>' . esc_html( $label ) . '</option>';
	}
	echo '</select><p class="description">' . esc_html__( 'Heeft het bedrijf een adres waar klanten komen? Kies dan geen "Organisatie".', 'goede-hosting' ) . '</p></td></tr>';
	$text_row = function ( $id, $label, $path, $value, $help = '', $placeholder = '', $css_class = 'regular-text' ) use ( $field ) {
		printf(
			'<tr><th scope="row"><label for="%1$s">%2$s</label>%8$s</th><td><input type="text" class="%7$s" id="%1$s" name="%3$s" value="%4$s" placeholder="%5$s">%6$s</td></tr>',
			esc_attr( $id ),
			esc_html( $label ),
			esc_attr( $field( $path ) ),
			esc_attr( $value ),
			esc_attr( $placeholder ),
			'' !== $help ? '<p class="description">' . esc_html( $help ) . '</p>' : '', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped here.
			esc_attr( $css_class ),
			goede_hosting_seo_setting_badge( $path, $id, (string) ( goede_hosting_seo_defaults()[ $path[0] ][ $path[1] ] ?? '' ) ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the function.
		);
	};
	$text_row( 'gh-seo-org-name', __( 'Bedrijfsnaam', 'goede-hosting' ), array( 'schema', 'name' ), $sc['name'], __( 'Leeg: de naam van de site.', 'goede-hosting' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
	goede_hosting_seo_image_row( __( 'Logo', 'goede-hosting' ), $field( array( 'schema', 'logo' ) ), (int) $sc['logo'], __( 'Leeg: het logo van het thema of het site-icoon. Liefst PNG of JPG (Google leest geen SVG).', 'goede-hosting' ) );
	printf(
		'<tr><th scope="row"><label for="gh-seo-same-as">%1$s</label>%5$s</th><td><textarea class="large-text code" rows="3" id="gh-seo-same-as" name="%2$s" placeholder="%6$s">%3$s</textarea><p class="description">%4$s</p></td></tr>',
		esc_html__( 'Profielen', 'goede-hosting' ),
		esc_attr( $field( array( 'schema', 'same_as' ) ) ),
		esc_textarea( $sc['same_as'] ),
		esc_html__( 'Eén adres per regel: LinkedIn, Facebook, Instagram, Google Bedrijfsprofiel … Leeg: de sociale links uit de footer van de site.', 'goede-hosting' ),
		goede_hosting_seo_setting_badge( array( 'schema', 'same_as' ), 'gh-seo-same-as' ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the function.
		esc_attr( goede_hosting_seo_site_profiles() ? implode( "\n", goede_hosting_seo_site_profiles() ) : 'https://www.linkedin.com/company/…' )
	);
	printf(
		'<tr><th scope="row"><label for="gh-seo-hours">%1$s</label></th><td><textarea class="regular-text code" rows="3" id="gh-seo-hours" name="%2$s" placeholder="ma-vr 09:00-17:00&#10;za 10:00-14:00">%3$s</textarea><p class="description">%4$s</p></td></tr>',
		esc_html__( 'Openingstijden', 'goede-hosting' ),
		esc_attr( $field( array( 'schema', 'hours' ) ) ),
		esc_textarea( $sc['hours'] ),
		esc_html__( 'Eén regel per blok, bijvoorbeeld "ma-vr 09:00-17:00", "di, do 13:00-21:00" of "wo gesloten". Alleen voor bedrijven met een adres.', 'goede-hosting' )
	);
	printf(
		'<tr><th scope="row"><label for="gh-seo-special">%1$s</label></th><td><textarea class="regular-text code" rows="3" id="gh-seo-special" name="%2$s" placeholder="25-12 t/m 26-12 gesloten&#10;31-12 09:00-14:00">%3$s</textarea><p class="description">%4$s</p></td></tr>',
		esc_html__( 'Afwijkende openingstijden', 'goede-hosting' ),
		esc_attr( $field( array( 'schema', 'special' ) ) ),
		esc_textarea( $sc['special'] ),
		esc_html__( 'Feestdagen en vakanties, één dag of periode per regel: "25-12 gesloten", "24-12 09:00-14:00", "27-12 t/m 02-01 gesloten". Zonder jaar: de eerstvolgende keer, dus elk jaar opnieuw. Voorbije data vallen vanzelf weg.', 'goede-hosting' )
	);
	$map_auto = goede_hosting_seo_map_url( true );
	$text_row( 'gh-seo-map', __( 'Kaartlink', 'goede-hosting' ), array( 'schema', 'map' ), $sc['map'], __( 'De link naar je Google Bedrijfsprofiel of Google Maps (in Maps: Delen > Link kopiëren). Leeg: zo’n link uit de profielen of de footer.', 'goede-hosting' ), '' !== $map_auto ? $map_auto : 'https://maps.app.goo.gl/…' );
	$text_row( 'gh-seo-price', __( 'Prijsniveau', 'goede-hosting' ), array( 'schema', 'price_range' ), $sc['price_range'], __( 'Bijvoorbeeld "€€" of "€10 - €100". Mag leeg.', 'goede-hosting' ), '', 'small-text' );
	$text_row( 'gh-seo-country', __( 'Land', 'goede-hosting' ), array( 'schema', 'country' ), $sc['country'], __( 'Tweeletterige landcode. Leeg: uit de postcode of de taal van de site.', 'goede-hosting' ), goede_hosting_seo_country(), 'small-text' );
	$text_row( 'gh-seo-crumb-home', __( 'Kruimelpad: eerste stap', 'goede-hosting' ), array( 'schema', 'crumb_home' ), $sc['crumb_home'], __( 'Het blok "Kruimelpad" toont het pad op de site; zoekmachines krijgen het altijd.', 'goede-hosting' ), 'Home' );
	echo '</tbody></table>';
}

/**
 * Settings page section: Redirects and IndexNow (sub-modules seo-redirects, seo-indexnow).
 *
 * @param array    $s     Settings.
 * @param callable $field Field name builder.
 */
function goede_hosting_seo_section_redirects( $s, $field ) {
	echo '<h2>' . esc_html__( 'Doorverwijzingen en snel indexeren', 'goede-hosting' ) . '</h2><table class="form-table" role="presentation"><tbody>';
	if ( function_exists( 'goede_hosting_redirect_tables' ) ) {
		goede_hosting_seo_section_shown( $field, 'redirects' );
		// Doorverwijzingen is an administrator screen: the link only for those who may open it.
		$link = goede_hosting_seo_can_admin() ? '<p class="description"><a href="' . esc_url( admin_url( 'admin.php?page=goede-hosting-redirects' ) ) . '">' . esc_html__( 'Naar Doorverwijzingen', 'goede-hosting' ) . '</a></p>' : '';
		printf(
			'<tr><th scope="row">%1$s</th><td><fieldset><label><input type="checkbox" name="%2$s" value="1"%3$s> %4$s</label><br><label><input type="checkbox" name="%5$s" value="1"%6$s> %7$s</label>%8$s</fieldset></td></tr>',
			esc_html__( 'Doorverwijzingen', 'goede-hosting' ),
			esc_attr( $field( array( 'redirects', 'auto' ) ) ),
			checked( ! empty( $s['redirects']['auto'] ), true, false ),
			esc_html__( 'Automatisch doorverwijzen als het adres van een pagina verandert', 'goede-hosting' ),
			esc_attr( $field( array( 'redirects', 'log_404' ) ) ),
			checked( ! empty( $s['redirects']['log_404'] ), true, false ),
			esc_html__( 'Bijhouden welke adressen "niet gevonden" geven (zonder IP-adressen)', 'goede-hosting' ),
			$link // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		);
	}
	if ( ! function_exists( 'goede_hosting_indexnow_key' ) ) {
		echo '</tbody></table>';
		return;
	}
	goede_hosting_seo_section_shown( $field, 'indexnow' );
	printf(
		'<tr><th scope="row">IndexNow</th><td><label><input type="checkbox" name="%1$s" value="1"%2$s> %3$s</label><p class="description">%4$s</p></td></tr>',
		esc_attr( $field( array( 'indexnow', 'on' ) ) ),
		checked( ! empty( $s['indexnow']['on'] ), true, false ),
		esc_html__( 'Bing, Yandex, Seznam en Naver direct laten weten dat een pagina nieuw of veranderd is', 'goede-hosting' ),
		esc_html( trim( __( 'Google doet (nog) niet mee; die leest de sitemap. De sleutel wordt automatisch gemaakt.', 'goede-hosting' ) . ' ' . ( function_exists( 'goede_hosting_indexnow_status' ) ? goede_hosting_indexnow_status() : '' ) ) )
	);
	echo '</tbody></table>';
}

/**
 * Settings page section: Verification, robots.txt and llms.txt.
 *
 * @param array    $s     Settings.
 * @param callable $field Field name builder.
 */
function goede_hosting_seo_section_files( $s, $field ) {
	echo '<h2>' . esc_html__( 'Verificatie en bestanden', 'goede-hosting' ) . '</h2><table class="form-table" role="presentation"><tbody>';
	// A verification code proves ownership of the site to Google or Bing: administrators only.
	$admin = goede_hosting_seo_can_admin();
	foreach ( array(
		'google' => 'Google Search Console',
		'bing'   => 'Bing Webmaster Tools',
	) as $key => $label ) {
		printf(
			'<tr><th scope="row"><label for="gh-seo-v-%1$s">%2$s</label></th><td><input type="text" class="regular-text code" id="gh-seo-v-%1$s" name="%3$s" value="%4$s"%6$s><p class="description">%5$s</p></td></tr>',
			esc_attr( $key ),
			esc_html( $label ),
			esc_attr( $field( array( 'verify', $key ) ) ),
			esc_attr( $s['verify'][ $key ] ),
			esc_html( $admin ? __( 'De code uit de HTML-tag (de hele tag plakken mag ook).', 'goede-hosting' ) : __( 'Alleen een beheerder kan deze code aanpassen.', 'goede-hosting' ) ),
			$admin ? '' : ' readonly disabled'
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
}
