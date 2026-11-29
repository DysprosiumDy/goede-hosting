<?php
/**
 * Search Console: the page Goede Hosting > Search Console, the column in the
 * SEO-overzicht and the panel in the editor.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Menu item.
 */
function goede_hosting_gsc_menu() {
	add_submenu_page( 'goede-hosting', __( 'Search Console', 'goede-hosting' ), __( 'Search Console', 'goede-hosting' ), 'manage_options', 'goede-hosting-search-console', 'goede_hosting_gsc_page' );
}
add_action( 'admin_menu', 'goede_hosting_gsc_menu', 30 );

/**
 * Saves the key, the property, or syncs / disconnects (admin-post).
 */
function goede_hosting_gsc_save() {
	goede_hosting_seo_admin_guard( 'goede_hosting_gsc' );
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked by the guard above.
	$do     = isset( $_POST['gh_gsc_do'] ) ? sanitize_key( wp_unslash( $_POST['gh_gsc_do'] ) ) : '';
	$notice = 'opgeslagen';
	if ( 'key' === $do && 'file' !== goede_hosting_gsc_key_source() ) {
		// The key is JSON with a PEM key in it: only checked, never changed or shown.
		$json = isset( $_POST['gh_gsc_key'] ) ? trim( (string) wp_unslash( $_POST['gh_gsc_key'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated by goede_hosting_gsc_parse_key().
		$key  = goede_hosting_gsc_parse_key( $json );
		if ( is_wp_error( $key ) ) {
			update_option( GOEDE_HOSTING_GSC_ERROR_OPTION, $key->get_error_message(), false );
			$notice = 'fout';
		} else {
			update_option( GOEDE_HOSTING_GSC_KEY_OPTION, $json, false );
			delete_option( GOEDE_HOSTING_GSC_PROPERTY_OPTION );
			delete_transient( 'goede_hosting_gsc_token' );
			delete_transient( 'goede_hosting_gsc_sites' );
			$notice = true === goede_hosting_gsc_sync() ? 'bijgewerkt' : 'fout';
		}
	} elseif ( 'property' === $do ) {
		$chosen = isset( $_POST['gh_gsc_property'] ) ? sanitize_text_field( wp_unslash( $_POST['gh_gsc_property'] ) ) : '';
		$sites  = goede_hosting_gsc_properties();
		if ( ! is_wp_error( $sites ) && in_array( $chosen, $sites, true ) ) {
			update_option( GOEDE_HOSTING_GSC_PROPERTY_OPTION, $chosen, false );
			$notice = true === goede_hosting_gsc_sync() ? 'bijgewerkt' : 'fout';
		}
	} elseif ( 'sync' === $do ) {
		$notice = true === goede_hosting_gsc_sync() ? 'bijgewerkt' : 'fout';
	} elseif ( 'disconnect' === $do ) {
		foreach ( array( GOEDE_HOSTING_GSC_KEY_OPTION, GOEDE_HOSTING_GSC_PROPERTY_OPTION, GOEDE_HOSTING_GSC_DATA_OPTION, GOEDE_HOSTING_GSC_ERROR_OPTION ) as $option ) {
			delete_option( $option );
		}
		delete_transient( 'goede_hosting_gsc_token' );
		delete_transient( 'goede_hosting_gsc_sites' );
		wp_clear_scheduled_hook( 'goede_hosting_gsc_sync' );
		$notice = 'ontkoppeld';
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing
	wp_safe_redirect( add_query_arg( 'gh-gsc', $notice, admin_url( 'admin.php?page=goede-hosting-search-console' ) ) );
	exit;
}
add_action( 'admin_post_goede_hosting_gsc', 'goede_hosting_gsc_save' );

/**
 * Number in Dutch notation.
 *
 * @param float $n        Number.
 * @param int   $decimals Decimals.
 * @return string
 */
function goede_hosting_gsc_nr( $n, $decimals = 0 ) {
	return number_format( (float) $n, $decimals, ',', '.' );
}

/**
 * A table of search queries or pages.
 *
 * @param array  $rows  Rows: array( label, clicks, impressions, ctr, position ).
 * @param string $first Header of the first column.
 * @param bool   $links Whether the first column is a path on this site.
 */
function goede_hosting_gsc_table( $rows, $first, $links = false ) {
	echo '<table class="widefat striped"><thead><tr><th>' . esc_html( $first ) . '</th><th style="width:12%">' . esc_html__( 'Klikken', 'goede-hosting' ) . '</th><th style="width:14%">' . esc_html__( 'Vertoningen', 'goede-hosting' ) . '</th><th style="width:10%">CTR</th><th style="width:10%">' . esc_html__( 'Positie', 'goede-hosting' ) . '</th></tr></thead><tbody>';
	if ( ! $rows ) {
		echo '<tr><td colspan="5">' . esc_html__( 'Nog geen gegevens.', 'goede-hosting' ) . '</td></tr>';
	}
	foreach ( $rows as $row ) {
		$label = $links ? '<a href="' . esc_url( home_url( $row[0] ) ) . '" target="_blank" rel="noopener">' . esc_html( $row[0] ) . '</a>' : esc_html( $row[0] );
		printf(
			'<tr><td>%1$s</td><td>%2$s</td><td>%3$s</td><td>%4$s%%</td><td>%5$s</td></tr>',
			$label, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			esc_html( goede_hosting_gsc_nr( $row[1] ) ),
			esc_html( goede_hosting_gsc_nr( $row[2] ) ),
			esc_html( goede_hosting_gsc_nr( $row[3], 1 ) ),
			esc_html( goede_hosting_gsc_nr( $row[4], 1 ) )
		);
	}
	echo '</tbody></table>';
}

/**
 * Search queries close to page 1: position 8-20 with enough impressions.
 *
 * @param array $data Synced data.
 * @return array Rows: array( query, clicks, impressions, ctr, position, path ).
 */
function goede_hosting_gsc_chances( $data ) {
	$out = array();
	foreach ( $data['by_page'] as $path => $rows ) {
		foreach ( $rows as $row ) {
			if ( $row[4] >= 8 && $row[4] <= 20 && $row[2] >= 20 ) {
				$out[] = array_merge( $row, array( $path ) );
			}
		}
	}
	usort(
		$out,
		function ( $a, $b ) {
			return $b[2] <=> $a[2];
		}
	);
	return array_slice( $out, 0, 15 );
}

/**
 * The page.
 */
function goede_hosting_gsc_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$source = goede_hosting_gsc_key_source();
	$key    = '' !== $source ? goede_hosting_gsc_key() : null;
	$data   = goede_hosting_gsc_data();
	$error  = (string) get_option( GOEDE_HOSTING_GSC_ERROR_OPTION, '' );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks a notice.
	$notice = isset( $_GET['gh-gsc'] ) ? sanitize_key( wp_unslash( $_GET['gh-gsc'] ) ) : '';
	$form   = function ( $task, $inner, $button, $css_class = 'button' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:0 8px 8px 0">';
		wp_nonce_field( 'goede_hosting_gsc' );
		echo '<input type="hidden" name="action" value="goede_hosting_gsc"><input type="hidden" name="gh_gsc_do" value="' . esc_attr( $task ) . '">';
		echo $inner; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts by the callers.
		submit_button( $button, $css_class, 'submit', false );
		echo '</form>';
	};

	echo '<div class="wrap"><h1>' . esc_html__( 'Search Console', 'goede-hosting' ) . '</h1>';
	echo '<p>' . esc_html__( 'Hoe vaak je pagina\'s in Google verschijnen en worden aangeklikt, en op welke zoekwoorden. Elke dag bijgewerkt, over de laatste 28 dagen met gegevens. Ook te zien in het SEO-overzicht en in de editor.', 'goede-hosting' ) . '</p>';
	if ( 'bijgewerkt' === $notice ) {
		echo '<div class="notice notice-success"><p>' . esc_html__( 'Bijgewerkt.', 'goede-hosting' ) . '</p></div>';
	} elseif ( 'ontkoppeld' === $notice ) {
		echo '<div class="notice notice-success"><p>' . esc_html__( 'Ontkoppeld: sleutel en gegevens zijn verwijderd.', 'goede-hosting' ) . '</p></div>';
	}
	if ( '' !== $error ) {
		echo '<div class="notice notice-error"><p>' . esc_html( $error ) . '</p></div>';
	}

	echo '<h2>' . esc_html__( 'Koppeling', 'goede-hosting' ) . '</h2>';
	if ( $key && ! is_wp_error( $key ) ) {
		/* translators: %s: e-mail address of the service account. */
		echo '<p>' . sprintf( esc_html__( 'Gekoppeld met serviceaccount %s', 'goede-hosting' ), '<code>' . esc_html( $key['client_email'] ) . '</code>' ) . ( 'file' === $source ? ' ' . esc_html__( '(sleutelbestand uit wp-config.php)', 'goede-hosting' ) : '' ) . '</p>';
		$property = (string) get_option( GOEDE_HOSTING_GSC_PROPERTY_OPTION, '' );
		// Only once the connection works (else every visit would ask Google again).
		$sites    = $data ? goede_hosting_gsc_properties() : array();
		if ( ! is_wp_error( $sites ) && count( $sites ) > 1 ) {
			$options = '';
			foreach ( $sites as $site ) {
				$options .= '<option value="' . esc_attr( $site ) . '"' . selected( $site, $property, false ) . '>' . esc_html( $site ) . '</option>';
			}
			$form( 'property', '<label>' . esc_html__( 'Property', 'goede-hosting' ) . ' <select name="gh_gsc_property">' . $options . '</select></label> ', __( 'Kiezen', 'goede-hosting' ) );
		} elseif ( '' !== $property ) {
			/* translators: %s: Search Console property. */
			echo '<p>' . sprintf( esc_html__( 'Property: %s', 'goede-hosting' ), '<code>' . esc_html( $property ) . '</code>' ) . '</p>';
		}
		$form( 'sync', '', __( 'Nu bijwerken', 'goede-hosting' ), 'primary' );
		if ( 'option' === $source ) {
			$form( 'disconnect', '', __( 'Ontkoppelen', 'goede-hosting' ), 'delete' );
		}
	} else {
		if ( $key && is_wp_error( $key ) && 'file' === $source ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $key->get_error_message() ) . '</p></div>';
		}
		echo '<ol>';
		echo '<li>' . esc_html__( 'Maak in Google Cloud Console (gratis) een project en zet de "Google Search Console API" aan.', 'goede-hosting' ) . '</li>';
		echo '<li>' . esc_html__( 'Maak onder IAM > Serviceaccounts een serviceaccount (zonder rollen) en daarbij een sleutel van het type JSON.', 'goede-hosting' ) . '</li>';
		echo '<li>' . esc_html__( 'Voeg in Search Console het e-mailadres van het serviceaccount toe als gebruiker van deze site, met rechten "Beperkt".', 'goede-hosting' ) . '</li>';
		echo '<li>' . esc_html__( 'Plak de inhoud van het JSON-bestand hieronder. Het beste: één serviceaccount per site; dan geeft een gelekte sleutel alleen toegang tot de cijfers van deze site.', 'goede-hosting' ) . '</li>';
		echo '</ol>';
		if ( 'file' !== $source ) {
			$form( 'key', '<p><textarea name="gh_gsc_key" rows="6" class="large-text code" autocomplete="off" spellcheck="false" placeholder="{ &quot;type&quot;: &quot;service_account&quot;, … }" aria-label="' . esc_attr__( 'JSON-sleutel', 'goede-hosting' ) . '"></textarea></p><p class="description">' . esc_html__( 'De sleutel wordt alleen bewaard, nooit meer getoond. Beter nog: zet hem in een bestand buiten de webmap en noem dat in wp-config.php met define( \'GOEDE_HOSTING_GSC_KEY_FILE\', \'/pad/naar/sleutel.json\' );', 'goede-hosting' ) . '</p>', __( 'Koppelen', 'goede-hosting' ), 'primary' );
		}
	}

	if ( $data ) {
		/* translators: 1: first day, 2: last day, 3: date and time of the last update. */
		echo '<h2>' . esc_html__( 'Laatste 28 dagen', 'goede-hosting' ) . '</h2><p class="description">' . esc_html( sprintf( __( '%1$s t/m %2$s, bijgewerkt %3$s.', 'goede-hosting' ), wp_date( 'j M Y', strtotime( $data['range'][0] ) ), wp_date( 'j M Y', strtotime( $data['range'][1] ) ), wp_date( 'j M Y H:i', (int) $data['synced'] ) ) ) . '</p>';
		$t = $data['totals'];
		echo '<p style="font-size:15px"><strong>' . esc_html( goede_hosting_gsc_nr( $t[0] ) ) . '</strong> ' . esc_html__( 'klikken', 'goede-hosting' ) . ' · <strong>' . esc_html( goede_hosting_gsc_nr( $t[1] ) ) . '</strong> ' . esc_html__( 'vertoningen', 'goede-hosting' ) . ' · CTR <strong>' . esc_html( goede_hosting_gsc_nr( $t[2], 1 ) ) . '%</strong> · ' . esc_html__( 'gemiddelde positie', 'goede-hosting' ) . ' <strong>' . esc_html( goede_hosting_gsc_nr( $t[3], 1 ) ) . '</strong></p>';

		$chances = goede_hosting_gsc_chances( $data );
		if ( $chances ) {
			echo '<h3>' . esc_html__( 'Bijna op pagina 1', 'goede-hosting' ) . '</h3><p class="description">' . esc_html__( 'Zoekwoorden op positie 8 tot 20 met vertoningen: hier levert een betere titel, een alinea extra of een interne link het meest op.', 'goede-hosting' ) . '</p>';
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Zoekwoord', 'goede-hosting' ) . '</th><th>' . esc_html__( 'Pagina', 'goede-hosting' ) . '</th><th style="width:14%">' . esc_html__( 'Vertoningen', 'goede-hosting' ) . '</th><th style="width:10%">' . esc_html__( 'Positie', 'goede-hosting' ) . '</th></tr></thead><tbody>';
			foreach ( $chances as $row ) {
				$post_id = url_to_postid( home_url( $row[5] ) );
				$page    = $post_id && current_user_can( 'edit_post', $post_id ) ? '<a href="' . esc_url( (string) get_edit_post_link( $post_id ) ) . '">' . esc_html( $row[5] ) . '</a>' : esc_html( $row[5] );
				printf( '<tr><td>%1$s</td><td>%2$s</td><td>%3$s</td><td>%4$s</td></tr>', esc_html( $row[0] ), $page, esc_html( goede_hosting_gsc_nr( $row[2] ) ), esc_html( goede_hosting_gsc_nr( $row[4], 1 ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $page is escaped above.
			}
			echo '</tbody></table>';
		}

		echo '<h3>' . esc_html__( 'Zoekwoorden', 'goede-hosting' ) . '</h3>';
		goede_hosting_gsc_table( array_slice( $data['queries'], 0, 25 ), __( 'Zoekwoord', 'goede-hosting' ) );
		echo '<h3>' . esc_html__( 'Pagina\'s', 'goede-hosting' ) . '</h3>';
		$pages = array();
		foreach ( array_slice( $data['pages'], 0, 25, true ) as $path => $numbers ) {
			$pages[] = array_merge( array( (string) $path ), $numbers );
		}
		goede_hosting_gsc_table( $pages, __( 'Pagina', 'goede-hosting' ), true );
	}
	echo '</div>';
}

/**
 * Short numbers of a post for the SEO-overzicht ('' without data).
 *
 * @param WP_Post $post Post.
 * @return string HTML.
 */
function goede_hosting_gsc_overview_cell( $post ) {
	$found = goede_hosting_gsc_post_stats( $post );
	if ( null === $found ) {
		return '';
	}
	if ( ! $found['stats'] ) {
		return '<span class="description">' . esc_html__( 'Geen vertoningen', 'goede-hosting' ) . '</span>';
	}
	$s   = $found['stats'];
	$top = $found['queries'][0][0] ?? '';
	return sprintf(
		/* translators: 1: clicks, 2: impressions, 3: average position. */
		esc_html__( '%1$s klikken · %2$s× · pos. %3$s', 'goede-hosting' ),
		esc_html( goede_hosting_gsc_nr( $s[0] ) ),
		esc_html( goede_hosting_gsc_nr( $s[1] ) ),
		esc_html( goede_hosting_gsc_nr( $s[3], 1 ) )
	) . ( '' !== $top ? '<br><span class="description">' . esc_html( $top ) . '</span>' : '' );
}

/**
 * REST route for the editor panel: the numbers of one post.
 */
function goede_hosting_gsc_routes() {
	register_rest_route(
		'goede-hosting/v1',
		'/seo/search-console/(?P<id>\d+)',
		array(
			'methods'             => 'GET',
			'permission_callback' => function ( $request ) {
				return current_user_can( 'edit_post', (int) $request['id'] );
			},
			'callback'            => function ( $request ) {
				$data  = goede_hosting_gsc_data();
				$found = goede_hosting_gsc_post_stats( (int) $request['id'] );
				return rest_ensure_response(
					array(
						'connected' => null !== $data,
						'range'     => $data ? $data['range'] : null,
						'stats'     => $found['stats'] ?? null,
						'queries'   => $found['queries'] ?? array(),
					)
				);
			},
		)
	);
}
add_action( 'rest_api_init', 'goede_hosting_gsc_routes' );

/**
 * The editor panel (only for post types with the SEO panel).
 */
function goede_hosting_gsc_editor_assets() {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || ! in_array( $screen->post_type, goede_hosting_seo_post_types(), true ) ) {
		return;
	}
	wp_enqueue_script( 'goede-hosting-seo-search-console', GOEDE_HOSTING_URL . 'assets/js/seo-search-console.js', array( 'wp-plugins', 'wp-element', 'wp-components', 'wp-data', 'wp-api-fetch', 'wp-editor' ), GOEDE_HOSTING_VERSION, true );
	wp_add_inline_script( 'goede-hosting-seo-search-console', 'window.goedeHostingGsc = ' . wp_json_encode( array( 'pageUrl' => current_user_can( 'manage_options' ) ? admin_url( 'admin.php?page=goede-hosting-search-console' ) : '' ) ) . ';', 'before' );
}
add_action( 'enqueue_block_editor_assets', 'goede_hosting_gsc_editor_assets' );
