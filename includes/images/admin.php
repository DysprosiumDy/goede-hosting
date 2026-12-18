<?php
/**
 * Module Afbeeldingen: the admin page (Goede Hosting > Afbeeldingen) and the line in an image's edit screen.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * The menu item.
 */
function goede_hosting_images_menu() {
	add_submenu_page( 'goede-hosting', __( 'Afbeeldingen', 'goede-hosting' ), __( 'Afbeeldingen', 'goede-hosting' ), 'manage_options', 'goede-hosting-images', 'goede_hosting_images_page' );
}
add_action( 'admin_menu', 'goede_hosting_images_menu', 21 );

/**
 * A number of bytes for people ("1,2 MB").
 *
 * @param int $bytes Bytes.
 * @return string
 */
function goede_hosting_images_bytes( $bytes ) {
	return (string) size_format( max( 0, (int) $bytes ), $bytes >= MB_IN_BYTES ? 1 : 0 );
}

/**
 * The page.
 */
function goede_hosting_images_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$settings = goede_hosting_images_settings();
	$status   = goede_hosting_images_status();
	$editor   = _wp_image_editor_choose( array( 'mime_type' => 'image/jpeg' ) );
	// Images waiting for new copies are in the queue and its cron job is planned (after the module was off, or a
	// queue entry was lost).
	if ( $status['stale'] && goede_hosting_images_supported() ) {
		foreach ( array_slice( $status['stale'], 0, 500 ) as $stale ) {
			goede_hosting_images_enqueue( $stale );
		}
	} elseif ( get_option( GOEDE_HOSTING_IMAGES_QUEUE ) && ! wp_next_scheduled( 'goede_hosting_images_drain' ) ) {
		wp_schedule_single_event( time() + 30, 'goede_hosting_images_drain' );
	}

	echo '<div class="wrap"><h1>' . esc_html__( 'Afbeeldingen', 'goede-hosting' ) . '</h1>';
	echo '<p>' . esc_html__( 'Afbeeldingen (JPG en PNG) in de mediabibliotheek krijgen een lichtere WebP-kopie van elk formaat. Bezoekers krijgen de WebP; het origineel blijft ongewijzigd staan en is op zijn oude adres bereikbaar. Zet je deze module uit, dan tonen de pagina\'s meteen weer de originelen.', 'goede-hosting' ) . '</p>';

	if ( isset( $_GET['opgeslagen'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only shows a notice.
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Instellingen opgeslagen.', 'goede-hosting' ) . '</p></div>';
	}
	if ( ! goede_hosting_images_supported() ) {
		echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Deze server kan geen WebP-bestanden maken: PHP heeft GD of Imagick nodig met ondersteuning voor WebP. Er worden geen kopieën gemaakt; de site werkt gewoon met de originelen.', 'goede-hosting' ) . '</p></div>';
	}

	// The numbers.
	echo '<h2>' . esc_html__( 'Stand van zaken', 'goede-hosting' ) . '</h2><table class="widefat striped" style="max-width:640px"><tbody>';
	$rows = array(
		__( 'Afbeeldingen (JPG en PNG)', 'goede-hosting' ) => number_format_i18n( $status['images'] ),
		__( 'Verwerkt', 'goede-hosting' )                  => number_format_i18n( $status['done'] ),
		__( 'Nog te doen', 'goede-hosting' )               => number_format_i18n( $status['todo'] ),
	);
	if ( $status['copies'] ) {
		$rows[ __( 'Bestanden met een WebP-kopie', 'goede-hosting' ) ] = sprintf(
			/* translators: 1: number of copies, 2: size of the originals, 3: size of the copies, 4: percentage saved. */
			__( '%1$s: %2$s → %3$s (%4$s%% lichter)', 'goede-hosting' ),
			number_format_i18n( $status['copies'] ),
			goede_hosting_images_bytes( $status['from'] ),
			goede_hosting_images_bytes( $status['to'] ),
			number_format_i18n( 100 * ( 1 - $status['to'] / max( 1, $status['from'] ) ) )
		);
	}
	if ( $status['skipped'] ) {
		$rows[ __( 'Zonder kopie', 'goede-hosting' ) ] = sprintf(
			/* translators: %s: number of files. */
			__( '%s (de WebP was niet lichter dan het origineel)', 'goede-hosting' ),
			number_format_i18n( $status['skipped'] )
		);
	}
	if ( $status['other_q'] ) {
		$rows[ __( 'Met een andere kwaliteit gemaakt', 'goede-hosting' ) ] = sprintf(
			/* translators: 1: number of images, 2: the quality setting now. */
			__( '%1$s (de instelling is nu %2$s; maak alles opnieuw om dat toe te passen)', 'goede-hosting' ),
			number_format_i18n( $status['other_q'] ),
			$settings['quality']
		);
	}
	if ( $status['waiting'] ) {
		$rows[ __( 'Wachten op nieuwe kopieën', 'goede-hosting' ) ] = sprintf(
			/* translators: %s: number of images. */
			__( '%s (gewijzigd; tot de nieuwe kopieën klaar zijn, zien bezoekers het origineel)', 'goede-hosting' ),
			number_format_i18n( $status['waiting'] )
		);
	}
	if ( $status['errors'] ) {
		$rows[ __( 'Met een fout', 'goede-hosting' ) ] = number_format_i18n( $status['errors'] );
	}
	$rows[ __( 'Beeldbewerking', 'goede-hosting' ) ] = $editor ? str_replace( 'WP_Image_Editor_', '', $editor ) : __( 'geen', 'goede-hosting' );
	foreach ( $rows as $label => $value ) {
		echo '<tr><th scope="row" style="width:45%">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
	}
	echo '</tbody></table>';

	// The batches.
	echo '<h2>' . esc_html__( 'Bestaande afbeeldingen', 'goede-hosting' ) . '</h2>';
	echo '<p>' . esc_html( $settings['auto'] ? __( 'Nieuwe uploads krijgen hun kopieën vanzelf, binnen een paar minuten na het uploaden.', 'goede-hosting' ) : __( 'Nieuwe uploads krijgen nu geen kopie (zie Instellingen).', 'goede-hosting' ) ) . ' ';
	echo esc_html__( 'De eerste knop maakt kopieën van de afbeeldingen die nog geen kopie hebben, in kleine porties, zodat de server niet zwaar belast wordt. Alles opnieuw maken doet dat voor alle afbeeldingen, bijvoorbeeld na een andere kwaliteit of na een verhuizing waarbij de WebP-bestanden niet zijn meegekomen. Laat deze pagina open tot het klaar is.', 'goede-hosting' ) . '</p>';
	echo '<p><button type="button" class="button button-primary" data-gh-images="convert"' . disabled( ! goede_hosting_images_supported() || ! $status['todo'], true, false ) . '>' . esc_html__( 'Bestaande afbeeldingen lichter maken', 'goede-hosting' ) . '</button> ';
	if ( $status['errors'] ) {
		echo '<button type="button" class="button" data-gh-images="retry"' . disabled( ! goede_hosting_images_supported(), true, false ) . '>' . esc_html__( 'Mislukte afbeeldingen opnieuw proberen', 'goede-hosting' ) . '</button> ';
	}
	echo '<button type="button" class="button" data-gh-images="redo"' . disabled( ! goede_hosting_images_supported() || ! $status['done'], true, false ) . '>' . esc_html__( 'Alles opnieuw maken', 'goede-hosting' ) . '</button> ';
	echo '<button type="button" class="button" data-gh-images="remove"' . disabled( ! $status['done'], true, false ) . '>' . esc_html__( 'Alle WebP-kopieën verwijderen', 'goede-hosting' ) . '</button></p>';
	echo '<p id="gh-images-progress" aria-live="polite"></p>';

	// Settings.
	echo '<h2>' . esc_html__( 'Instellingen', 'goede-hosting' ) . '</h2>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'gh_images_save' );
	echo '<input type="hidden" name="action" value="gh_images_save"><table class="form-table" role="presentation"><tbody>';
	echo '<tr><th scope="row"><label for="gh-images-quality">' . esc_html__( 'Kwaliteit', 'goede-hosting' ) . '</label></th><td>';
	echo '<input type="number" id="gh-images-quality" name="quality" min="50" max="95" step="1" class="small-text" value="' . esc_attr( $settings['quality'] ) . '">';
	echo '<p class="description">' . esc_html__( 'Van 50 tot 95; 80 is scherp en licht. Hoger geeft zwaardere bestanden. Geldt voor foto\'s (JPG); PNG-afbeeldingen (logo\'s, schermafbeeldingen) worden zonder kwaliteitsverlies omgezet. Een nieuwe kwaliteit geldt voor kopieën die vanaf nu gemaakt worden; met Alles opnieuw maken pas je hem op alle afbeeldingen toe.', 'goede-hosting' ) . '</p></td></tr>';
	echo '<tr><th scope="row">' . esc_html__( 'Nieuwe uploads', 'goede-hosting' ) . '</th><td><label><input type="checkbox" name="auto" value="1"' . checked( $settings['auto'], true, false ) . '> ';
	echo esc_html__( 'Nieuwe afbeeldingen meteen een WebP-kopie geven', 'goede-hosting' ) . '</label></td></tr>';
	echo '</tbody></table>';
	submit_button( __( 'Opslaan', 'goede-hosting' ) );
	echo '</form></div>';
}

/**
 * Saves the settings.
 */
function goede_hosting_images_handle_save() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Je hebt geen toegang tot deze pagina.', 'goede-hosting' ), 403 );
	}
	check_admin_referer( 'gh_images_save' );
	update_option(
		GOEDE_HOSTING_IMAGES_OPTION,
		array(
			'quality' => max( 50, min( 95, absint( $_POST['quality'] ?? 80 ) ) ),
			'auto'    => ! empty( $_POST['auto'] ),
		)
	);
	wp_safe_redirect( admin_url( 'admin.php?page=goede-hosting-images&opgeslagen=1' ) );
	exit;
}
add_action( 'admin_post_gh_images_save', 'goede_hosting_images_handle_save' );

/**
 * The page's script (the batches).
 *
 * @param string $hook The admin page.
 */
function goede_hosting_images_assets( $hook ) {
	if ( 'goede-hosting_page_goede-hosting-images' !== $hook ) {
		return;
	}
	wp_enqueue_script( 'goede-hosting-images', GOEDE_HOSTING_URL . 'assets/js/images.js', array( 'wp-api-fetch' ), GOEDE_HOSTING_VERSION, true );
	wp_add_inline_script(
		'goede-hosting-images',
		'window.goedeHostingImages = ' . wp_json_encode(
			array(
				'confirmRemove' => __( 'Alle WebP-kopieën verwijderen? De site toont dan weer de originelen. Je kunt ze later opnieuw maken.', 'goede-hosting' ),
				'confirmRedo'   => __( 'Alle WebP-kopieën opnieuw maken met de huidige instellingen? Dit kan bij veel afbeeldingen een tijd duren; laat de pagina open.', 'goede-hosting' ),
				'stuck'         => __( 'Klik nog eens om verder te gaan waar het stopte. Een afbeelding die het omzetten steeds laat vastlopen, wordt na twee pogingen overgeslagen en staat dan bij de mislukte afbeeldingen.', 'goede-hosting' ),
				/* translators: %d: number of images still to do. */
				'busy'          => __( 'Bezig… nog %d te gaan.', 'goede-hosting' ),
				'done'          => __( 'Klaar.', 'goede-hosting' ),
				'failed'        => __( 'Gestopt door een fout:', 'goede-hosting' ),
				'withErrors'    => __( 'Klaar, maar niet alles lukte. Ververs de pagina voor de nieuwe cijfers.', 'goede-hosting' ),
			)
		) . ';',
		'before'
	);
}
add_action( 'admin_enqueue_scripts', 'goede_hosting_images_assets' );

/**
 * An image's edit screen: the size of its WebP copy.
 *
 * @param WP_Post $post The attachment.
 */
function goede_hosting_images_submitbox( $post ) {
	$record = goede_hosting_images_record( $post->ID );
	if ( ! $record || ! goede_hosting_images_mime_ok( $post->post_mime_type ) ) {
		return;
	}
	$file  = wp_basename( (string) get_attached_file( $post->ID ) );
	$sizes = $record['files'][ $file ] ?? null;
	if ( goede_hosting_images_stalled( $record ) ) {
		$text = __( 'WebP-kopie: fout (afgebroken; probeer het opnieuw op Goede Hosting > Afbeeldingen)', 'goede-hosting' );
	} elseif ( ! empty( $record['busy'] ) ) {
		$text = __( 'WebP-kopie: wordt gemaakt…', 'goede-hosting' );
	} elseif ( '' !== ( $record['error'] ?? '' ) ) {
		/* translators: %s: error message. */
		$text = sprintf( __( 'WebP-kopie: fout (%s)', 'goede-hosting' ), $record['error'] );
	} elseif ( ! empty( $sizes[1] ) ) {
		/* translators: 1: size of the original, 2: size of the copy. */
		$text = sprintf( __( 'WebP-kopie: %1$s → %2$s', 'goede-hosting' ), goede_hosting_images_bytes( $sizes[0] ), goede_hosting_images_bytes( $sizes[1] ) );
	} elseif ( null === $sizes ) {
		$text = __( 'WebP-kopie: nog niet gemaakt', 'goede-hosting' );
	} else {
		$text = __( 'WebP-kopie: niet gemaakt (niet lichter dan het origineel)', 'goede-hosting' );
	}
	echo '<div class="misc-pub-section">' . esc_html( $text ) . '</div>';
}
add_action( 'attachment_submitbox_misc_actions', 'goede_hosting_images_submitbox', 20 );
