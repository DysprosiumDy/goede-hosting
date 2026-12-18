<?php
/**
 * SEO module: the screen for importing an SEO change file (tab "Wijzigingen
 * importeren" in SEO-overzicht, administrators only). Logic in changes.php.
 *
 * Flow: upload the file -> preview with a status per change (tick what to apply)
 * -> apply -> result in the log, where an import can be undone.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/** Largest change file accepted (bytes). */
const GOEDE_HOSTING_SEO_CHANGES_MAX = 5242880;

/**
 * Whether the current user may import change files.
 *
 * @return bool
 */
function goede_hosting_seo_changes_allowed() {
	return current_user_can( 'manage_options' );
}

/**
 * Address of the tab.
 *
 * @param array $args Extra query arguments.
 * @return string
 */
function goede_hosting_seo_changes_url( $args = array() ) {
	return add_query_arg( array_merge( array( 'tab' => 'changes' ), $args ), admin_url( 'admin.php?page=goede-hosting-seo-overview' ) );
}

/**
 * Transient key for the uploaded file of the current user.
 *
 * @return string
 */
function goede_hosting_seo_changes_key() {
	return 'gh_seo_changes_' . get_current_user_id();
}

/**
 * Upload: reads the file and keeps it for the preview.
 */
function goede_hosting_seo_changes_handle_upload() {
	goede_hosting_seo_admin_guard( 'gh_seo_changes_upload' );
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in goede_hosting_seo_admin_guard().
	$upload = isset( $_FILES['changes'] ) && is_array( $_FILES['changes'] ) ? $_FILES['changes'] : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the file is read and parsed as JSON below.
	// phpcs:enable
	$tmp = isset( $upload['tmp_name'] ) ? (string) $upload['tmp_name'] : '';
	if ( '' === $tmp || ! is_uploaded_file( $tmp ) || UPLOAD_ERR_OK !== (int) ( $upload['error'] ?? 1 ) ) {
		goede_hosting_seo_flash( 'overview', __( 'Kies een wijzigingenbestand (.json).', 'goede-hosting' ), 'error' );
	} elseif ( (int) ( $upload['size'] ?? 0 ) > GOEDE_HOSTING_SEO_CHANGES_MAX ) {
		goede_hosting_seo_flash( 'overview', __( 'Het bestand is te groot (meer dan 5 MB).', 'goede-hosting' ), 'error' );
	} else {
		$file = goede_hosting_seo_changes_parse( (string) file_get_contents( $tmp ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- uploaded temp file.
		if ( is_wp_error( $file ) ) {
			goede_hosting_seo_flash( 'overview', $file->get_error_message(), 'error' );
		} elseif ( ! set_transient( goede_hosting_seo_changes_key(), $file, 3 * HOUR_IN_SECONDS ) ) {
				goede_hosting_seo_flash( 'overview', __( 'Het bestand kon niet worden bewaard voor de voorvertoning (te groot voor de cache van deze site?).', 'goede-hosting' ), 'error' );
		}
	}
	wp_safe_redirect( goede_hosting_seo_changes_url() );
	exit;
}
add_action( 'admin_post_gh_seo_changes_upload', 'goede_hosting_seo_changes_handle_upload' );

/**
 * Apply (or cancel) the previewed file.
 */
function goede_hosting_seo_changes_handle_apply() {
	goede_hosting_seo_admin_guard( 'gh_seo_changes_apply' );
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in goede_hosting_seo_admin_guard().
	$file = get_transient( goede_hosting_seo_changes_key() );
	if ( isset( $_POST['cancel'] ) || ! is_array( $file ) ) {
		delete_transient( goede_hosting_seo_changes_key() );
		if ( isset( $_POST['cancel'] ) ) {
			wp_safe_redirect( goede_hosting_seo_changes_url() );
			exit;
		}
		if ( get_transient( goede_hosting_seo_changes_key() . '_result' ) ) {
			// A second click on Toepassen: the first one applied the file and its result waits to be shown.
			wp_safe_redirect( goede_hosting_seo_changes_url( array( 'result' => 1 ) ) );
			exit;
		}
		goede_hosting_seo_flash( 'overview', __( 'Er is geen voorvertoning (meer): ze verloopt na drie uur, en verdwijnt zodra het bestand is toegepast. Kijk bij Eerdere imports of het al is toegepast; kies anders het bestand opnieuw.', 'goede-hosting' ), 'error' );
		wp_safe_redirect( goede_hosting_seo_changes_url() );
		exit;
	}
	$other = goede_hosting_seo_changes_host( $file['site'] ) !== goede_hosting_seo_changes_host( home_url() );
	if ( $other && empty( $_POST['other_site'] ) ) {
		goede_hosting_seo_flash( 'overview', __( 'Dit bestand is voor een andere site. Vink aan dat je het toch hier wilt toepassen.', 'goede-hosting' ), 'error' );
		wp_safe_redirect( goede_hosting_seo_changes_url() );
		exit;
	}
	$chosen = array_map( 'strval', array_filter( (array) wp_unslash( $_POST['apply'] ?? array() ), 'is_scalar' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only compared with the IDs in the file.
	$seen   = array_map( 'strval', array_filter( (array) wp_unslash( $_POST['seen'] ?? array() ), 'is_scalar' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only compared with status names.
	// phpcs:enable
	$result = goede_hosting_seo_changes_apply( $file, $chosen, $seen );
	if ( is_wp_error( $result ) ) {
		goede_hosting_seo_flash( 'overview', $result->get_error_message(), 'error' );
		wp_safe_redirect( goede_hosting_seo_changes_url() );
		exit;
	}
	delete_transient( goede_hosting_seo_changes_key() );
	set_transient( goede_hosting_seo_changes_key() . '_result', $result, HOUR_IN_SECONDS );
	wp_safe_redirect( goede_hosting_seo_changes_url( array( 'result' => 1 ) ) );
	exit;
}
add_action( 'admin_post_gh_seo_changes_apply', 'goede_hosting_seo_changes_handle_apply' );

/**
 * Undo the chosen items of a logged import.
 */
function goede_hosting_seo_changes_handle_undo() {
	goede_hosting_seo_admin_guard( 'gh_seo_changes_undo' );
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in goede_hosting_seo_admin_guard().
	$log_id = sanitize_text_field( wp_unslash( $_POST['log'] ?? '' ) );
	$chosen = array_map( 'strval', array_filter( (array) wp_unslash( $_POST['undo'] ?? array() ), 'is_scalar' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only compared with the IDs in the log.
	$seen   = array_map( 'strval', array_filter( (array) wp_unslash( $_POST['seen'] ?? array() ), 'is_scalar' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only compared with status names.
	// phpcs:enable
	$result = goede_hosting_seo_changes_undo( $log_id, $chosen, $seen );
	if ( is_wp_error( $result ) ) {
		goede_hosting_seo_flash( 'overview', $result->get_error_message(), 'error' );
	} else {
		$message = sprintf(
			/* translators: %d: number of changes. */
			_n( '%d wijziging teruggedraaid.', '%d wijzigingen teruggedraaid.', count( $result['undone'] ), 'goede-hosting' ),
			count( $result['undone'] )
		);
		foreach ( $result['skipped'] as $id => $why ) {
			/* translators: 1: change id, 2: why it was not undone. */
			$message .= ' ' . sprintf( __( 'Niet teruggedraaid: %1$s (%2$s)', 'goede-hosting' ), $id, $why );
		}
		goede_hosting_seo_flash( 'overview', $message, $result['skipped'] ? 'warning' : 'success' );
	}
	wp_safe_redirect( goede_hosting_seo_changes_url() );
	exit;
}
add_action( 'admin_post_gh_seo_changes_undo', 'goede_hosting_seo_changes_handle_undo' );

/**
 * Status labels.
 *
 * @return array<string, array{0: string, 1: string}> status => label, colour.
 */
function goede_hosting_seo_changes_status_labels() {
	return array(
		'ready'    => array( __( 'Klaar', 'goede-hosting' ), '#00a32a' ),
		'done'     => array( __( 'Al gedaan', 'goede-hosting' ), '#50575e' ),
		'conflict' => array( __( 'Gewijzigd', 'goede-hosting' ), '#b26200' ),
		'blocked'  => array( __( 'Kan niet', 'goede-hosting' ), '#d63638' ),
		'task'     => array( __( 'Taak', 'goede-hosting' ), '#2271b1' ),
	);
}

/**
 * A value for the preview: text, shortened.
 *
 * @param mixed $value Value.
 * @param int   $max   Most characters shown.
 * @return string HTML.
 */
function goede_hosting_seo_changes_show( $value, $max = 300 ) {
	if ( is_bool( $value ) ) {
		return esc_html( $value ? __( 'ja', 'goede-hosting' ) : __( 'nee', 'goede-hosting' ) );
	}
	$value = (string) $value;
	if ( '' === $value ) {
		return '<em style="color:#50575e">' . esc_html__( '(leeg)', 'goede-hosting' ) . '</em>';
	}
	$short = mb_strlen( $value ) > $max ? mb_substr( $value, 0, $max ) . '…' : $value;
	return esc_html( $short );
}

/**
 * Markup as stored inside block attributes (\u003c …) made readable for the preview.
 *
 * @param string $text Text.
 * @return string
 */
function goede_hosting_seo_changes_readable( $text ) {
	if ( false === strpos( (string) $text, '\\u' ) ) {
		return (string) $text;
	}
	$decoded = json_decode( '"' . str_replace( '"', '\\"', (string) $text ) . '"' );
	return is_string( $decoded ) ? $decoded : (string) $text;
}

/**
 * The "now" and "new" cells of a checked change.
 *
 * @param array $change Checked change.
 * @return array{0: string, 1: string} HTML.
 */
function goede_hosting_seo_changes_cells( $change ) {
	switch ( $change['type'] ) {
		case 'replace':
			return array( '<code style="white-space:pre-wrap">' . goede_hosting_seo_changes_show( goede_hosting_seo_changes_readable( $change['old'] ) ) . '</code>', '<code style="white-space:pre-wrap">' . goede_hosting_seo_changes_show( goede_hosting_seo_changes_readable( $change['new'] ) ) . '</code>' );
		case 'content':
			$words = goede_hosting_seo_word_count( $change['new'] );
			/* translators: %d: number of words. */
			return array( esc_html__( 'Huidige inhoud', 'goede-hosting' ), esc_html( sprintf( __( 'Nieuwe inhoud (%d woorden)', 'goede-hosting' ), $words ) ) . '<details><summary>' . esc_html__( 'Tekst', 'goede-hosting' ) . '</summary>' . goede_hosting_seo_changes_show( wp_strip_all_tags( $change['new'] ), 2000 ) . '</details>' );
		case 'new_page':
			$text = esc_html( $change['title'] ) . ' <span style="color:#50575e">(' . esc_html( 'publish' === $change['post_status'] ? __( 'gepubliceerd', 'goede-hosting' ) : __( 'concept', 'goede-hosting' ) ) . ')</span>';
			return array( '', $text . '<details><summary>' . esc_html__( 'Tekst', 'goede-hosting' ) . '</summary>' . goede_hosting_seo_changes_show( wp_strip_all_tags( $change['content'] ), 2000 ) . '</details>' );
		case 'redirect':
			/* translators: %d: HTTP status code. */
			return array( goede_hosting_seo_changes_show( $change['current'] ), esc_html( $change['to'] ) . ' <span style="color:#50575e">(' . esc_html( sprintf( __( 'code %d', 'goede-hosting' ), $change['code'] ) ) . ')</span>' );
		default:
			return array( goede_hosting_seo_changes_show( $change['current'] ), goede_hosting_seo_changes_show( $change['new'] ) );
	}
}

/**
 * The tab.
 */
function goede_hosting_seo_changes_tab() {
	if ( ! goede_hosting_seo_changes_allowed() ) {
		echo '<p>' . esc_html__( 'Alleen een beheerder kan SEO-wijzigingen importeren.', 'goede-hosting' ) . '</p>';
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view parameters.
	$undo = sanitize_text_field( wp_unslash( $_GET['undo'] ?? '' ) );
	if ( '' !== $undo ) {
		goede_hosting_seo_changes_render_undo( $undo );
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view parameters.
	if ( ! empty( $_GET['result'] ) ) {
		goede_hosting_seo_changes_render_result();
	}
	$file = get_transient( goede_hosting_seo_changes_key() );
	if ( is_array( $file ) ) {
		goede_hosting_seo_changes_render_preview( $file );
		return;
	}
	echo '<p style="max-width:760px">' . esc_html__( 'Voer hier de SEO-wijzigingen door die na de SEO-analyse zijn afgesproken. Je ziet eerst per wijziging wat er verandert en of de site nog zo is als bij de analyse; daarna kies je wat je toepast. Elke import kun je later terugdraaien.', 'goede-hosting' ) . '</p>';
	echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="gh_seo_changes_upload">';
	wp_nonce_field( 'gh_seo_changes_upload' );
	echo '<p><input type="file" name="changes" accept=".json,application/json" required> ';
	submit_button( __( 'Bekijken', 'goede-hosting' ), 'primary', 'submit', false );
	echo '</p></form>';
	goede_hosting_seo_changes_render_log();
}

/**
 * The preview of an uploaded file.
 *
 * @param array $file Parsed file.
 */
function goede_hosting_seo_changes_render_preview( $file ) {
	$checked = goede_hosting_seo_changes_check( $file );
	$labels  = goede_hosting_seo_changes_status_labels();
	$types   = goede_hosting_seo_changes_types();
	$counts  = array_count_values( array_column( $checked, 'status' ) );
	echo '<h2>' . esc_html( $file['title'] ) . '</h2>';
	$meta = array();
	if ( '' !== $file['analysis'] ) {
		/* translators: %s: date. */
		$meta[] = sprintf( __( 'Analyse van %s', 'goede-hosting' ), $file['analysis'] );
	}
	if ( '' !== $file['created'] ) {
		/* translators: %s: date. */
		$meta[] = sprintf( __( 'bestand van %s', 'goede-hosting' ), $file['created'] );
	}
	$summary = array();
	foreach ( $labels as $status => $label ) {
		if ( ! empty( $counts[ $status ] ) ) {
			$summary[] = $counts[ $status ] . ' ' . mb_strtolower( $label[0] );
		}
	}
	echo '<p>' . esc_html( implode( ', ', $meta ) ) . ( $meta ? '. ' : '' ) . esc_html( implode( ', ', $summary ) ) . '.</p>';

	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="gh_seo_changes_apply">';
	wp_nonce_field( 'gh_seo_changes_apply' );
	if ( goede_hosting_seo_changes_host( $file['site'] ) !== goede_hosting_seo_changes_host( home_url() ) ) {
		echo '<div class="notice notice-warning inline"><p>';
		/* translators: %s: the address in the file. */
		echo esc_html( sprintf( __( 'Dit bestand is gemaakt voor %s, niet voor deze site.', 'goede-hosting' ), '' !== $file['site'] ? $file['site'] : __( '(geen adres)', 'goede-hosting' ) ) );
		echo '<br><label><input type="checkbox" name="other_site" value="1"> ' . esc_html__( 'Dit is een kopie of testsite van die site: toch hier toepassen.', 'goede-hosting' ) . '</label></p></div>';
	}

	echo '<table class="widefat striped" style="margin-top:12px"><thead><tr><td class="check-column"></td><th style="width:12%">' . esc_html__( 'Wijziging', 'goede-hosting' ) . '</th><th style="width:16%">' . esc_html__( 'Waar', 'goede-hosting' ) . '</th><th>' . esc_html__( 'Nu', 'goede-hosting' ) . '</th><th>' . esc_html__( 'Wordt', 'goede-hosting' ) . '</th><th style="width:20%">' . esc_html__( 'Status', 'goede-hosting' ) . '</th></tr></thead><tbody>';
	$tasks = array();
	foreach ( $checked as $change ) {
		if ( 'task' === $change['status'] ) {
			$tasks[] = $change;
			continue;
		}
		list( $now, $new ) = goede_hosting_seo_changes_cells( $change );
		$label             = $labels[ $change['status'] ];
		$id                = esc_attr( $change['id'] );
		echo '<tr><th scope="row" class="check-column">';
		if ( 'ready' === $change['status'] ) {
			echo '<input type="checkbox" name="apply[]" value="' . $id . '" checked aria-label="' . esc_attr__( 'Toepassen', 'goede-hosting' ) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		} elseif ( 'conflict' === $change['status'] ) {
			echo '<input type="checkbox" name="apply[]" value="' . $id . '" aria-label="' . esc_attr__( 'Toepassen', 'goede-hosting' ) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			echo '<input type="hidden" name="seen[' . $id . ']" value="conflict">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		}
		echo '</th><td>' . esc_html( $types[ $change['type'] ] ?? $change['type'] );
		if ( '' !== $change['note'] ) {
			echo '<br><span class="description">' . esc_html( $change['note'] ) . '</span>';
		}
		echo '</td><td>' . goede_hosting_seo_changes_where( $change ) . '</td><td>' . $now . '</td><td>' . $new . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
		echo '<td><strong style="color:' . esc_attr( $label[1] ) . '">' . esc_html( $label[0] ) . '</strong>';
		if ( 'conflict' === $change['status'] && '' === $change['reason'] ) {
			$change['reason'] = __( 'Gewijzigd sinds de analyse. Aanvinken om toch toe te passen.', 'goede-hosting' );
		}
		if ( '' !== $change['reason'] ) {
			echo '<br><span class="description">' . esc_html( $change['reason'] ) . '</span>';
		}
		echo '</td></tr>';
	}
	echo '</tbody></table>';
	if ( $tasks ) {
		echo '<h3>' . esc_html__( 'Met de hand', 'goede-hosting' ) . '</h3><ul style="list-style:disc;padding-left:20px">';
		foreach ( $tasks as $task ) {
			echo '<li><strong>' . esc_html( $task['title'] ) . '</strong>' . ( '' !== $task['who'] ? ' <span class="description">(' . esc_html( $task['who'] ) . ')</span>' : '' ) . ( '' !== $task['text'] ? '<br>' . esc_html( $task['text'] ) : '' ) . '</li>';
		}
		echo '</ul>';
	}
	echo '<p class="description">' . esc_html__( 'Pagina-inhoud: de versie van vóór de import blijft bewaard als revisie (als revisies aan staan); terugdraaien kan via Eerdere imports. Nieuwe pagina\'s worden als concept aangemaakt, tenzij het bestand anders zegt.', 'goede-hosting' ) . '</p>';
	echo '<p>';
	submit_button( __( 'Aangevinkte wijzigingen toepassen', 'goede-hosting' ), 'primary', 'submit', false );
	echo ' ';
	submit_button( __( 'Annuleren', 'goede-hosting' ), 'secondary', 'cancel', false );
	echo '</p></form>';
	goede_hosting_seo_changes_toggle_script( 'apply[]' );
}

/**
 * Where a change applies, as HTML (a link to the page or image when known).
 *
 * @param array $change Checked change.
 * @return string
 */
function goede_hosting_seo_changes_where( $change ) {
	$subject = esc_html( goede_hosting_seo_changes_subject( $change ) );
	if ( is_int( $change['target'] ) && $change['target'] > 0 ) {
		$link = get_edit_post_link( $change['target'], 'raw' );
		if ( $link ) {
			return '<a href="' . esc_url( $link ) . '">' . $subject . '</a>';
		}
	}
	return $subject;
}

/**
 * The result of the last apply.
 */
function goede_hosting_seo_changes_render_result() {
	$key    = goede_hosting_seo_changes_key() . '_result';
	$result = get_transient( $key );
	if ( ! is_array( $result ) ) {
		return;
	}
	delete_transient( $key );
	$applied = count( $result['applied'] );
	$type    = $result['failed'] ? 'error' : ( $result['skipped'] ? 'warning' : 'success' );
	echo '<div class="notice notice-' . esc_attr( $type ) . '"><p>';
	/* translators: %d: number of changes. */
	echo esc_html( sprintf( _n( '%d wijziging toegepast.', '%d wijzigingen toegepast.', $applied, 'goede-hosting' ), $applied ) );
	foreach ( array( $result['skipped'], $result['failed'] ) as $list ) {
		foreach ( $list as $id => $why ) {
			echo '<br>' . esc_html( $id . ': ' . $why );
		}
	}
	echo '</p></div>';
	if ( ! empty( $result['dropped'] ) ) {
		/* translators: %s: imports with their date. */
		echo '<div class="notice notice-warning"><p>' . esc_html( sprintf( __( 'Het logboek werd te groot. Deze oudere imports zijn eruit gehaald en kunnen niet meer worden teruggedraaid (de revisies van de pagina\'s blijven): %s.', 'goede-hosting' ), implode( ', ', $result['dropped'] ) ) ) . '</p></div>';
	}
}

/**
 * The log of applied imports.
 */
function goede_hosting_seo_changes_render_log() {
	$log = goede_hosting_seo_changes_log();
	if ( ! $log ) {
		return;
	}
	echo '<h2>' . esc_html__( 'Eerdere imports', 'goede-hosting' ) . '</h2><table class="widefat striped" style="max-width:900px"><thead><tr><th>' . esc_html__( 'Datum', 'goede-hosting' ) . '</th><th>' . esc_html__( 'Bestand', 'goede-hosting' ) . '</th><th>' . esc_html__( 'Wijzigingen', 'goede-hosting' ) . '</th><th>' . esc_html__( 'Door', 'goede-hosting' ) . '</th><th></th></tr></thead><tbody>';
	foreach ( $log as $entry ) {
		$undone = count( array_filter( array_column( $entry['items'], 'undone' ) ) );
		$count  = count( $entry['items'] );
		echo '<tr><td>' . esc_html( wp_date( 'j F Y H:i', strtotime( $entry['date'] ) ) ) . '</td><td>' . esc_html( $entry['title'] ) . '</td><td>' . (int) $count;
		if ( $undone ) {
			/* translators: %d: number of changes. */
			echo ' <span class="description">(' . esc_html( sprintf( __( '%d teruggedraaid', 'goede-hosting' ), $undone ) ) . ')</span>';
		}
		echo '</td><td>' . esc_html( $entry['user'] ) . '</td><td>';
		if ( $undone < $count ) {
			echo '<a class="button" href="' . esc_url( goede_hosting_seo_changes_url( array( 'undo' => $entry['id'] ) ) ) . '">' . esc_html__( 'Terugdraaien…', 'goede-hosting' ) . '</a>';
		}
		echo '</td></tr>';
	}
	echo '</tbody></table>';
}

/**
 * The undo screen of one logged import.
 *
 * @param string $log_id Log ID.
 */
function goede_hosting_seo_changes_render_undo( $log_id ) {
	$entry = null;
	foreach ( goede_hosting_seo_changes_log() as $candidate ) {
		if ( $candidate['id'] === $log_id ) {
			$entry = $candidate;
		}
	}
	echo '<p><a href="' . esc_url( goede_hosting_seo_changes_url() ) . '">&larr; ' . esc_html__( 'Terug', 'goede-hosting' ) . '</a></p>';
	if ( ! $entry ) {
		echo '<p>' . esc_html__( 'Deze import staat niet (meer) in het logboek.', 'goede-hosting' ) . '</p>';
		return;
	}
	$labels = goede_hosting_seo_changes_status_labels();
	$types  = goede_hosting_seo_changes_types();
	/* translators: 1: file title, 2: date. */
	echo '<h2>' . esc_html( sprintf( __( 'Terugdraaien: %1$s (%2$s)', 'goede-hosting' ), $entry['title'], wp_date( 'j F Y H:i', strtotime( $entry['date'] ) ) ) ) . '</h2>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="gh_seo_changes_undo"><input type="hidden" name="log" value="' . esc_attr( $entry['id'] ) . '">';
	wp_nonce_field( 'gh_seo_changes_undo' );
	echo '<table class="widefat striped" style="max-width:900px"><thead><tr><td class="check-column"></td><th>' . esc_html__( 'Wijziging', 'goede-hosting' ) . '</th><th>' . esc_html__( 'Waar', 'goede-hosting' ) . '</th><th>' . esc_html__( 'Status', 'goede-hosting' ) . '</th></tr></thead><tbody>';
	foreach ( goede_hosting_seo_changes_undo_check( $entry ) as $item ) {
		$id = esc_attr( $item['id'] );
		echo '<tr><th scope="row" class="check-column">';
		if ( 'ready' === $item['status'] ) {
			echo '<input type="checkbox" name="undo[]" value="' . $id . '" checked>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			if ( ! empty( $item['chain'] ) ) {
				echo '<input type="hidden" name="seen[' . $id . ']" value="chain">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			}
		} elseif ( 'conflict' === $item['status'] ) {
			echo '<input type="checkbox" name="undo[]" value="' . $id . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			echo '<input type="hidden" name="seen[' . $id . ']" value="conflict">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		}
		$label = 'done' === $item['status'] ? array( __( 'Teruggedraaid', 'goede-hosting' ), '#50575e' ) : $labels[ $item['status'] ];
		echo '</th><td>' . esc_html( $types[ $item['type'] ] ?? $item['type'] ) . '</td><td>' . esc_html( $item['label'] ) . '</td><td><strong style="color:' . esc_attr( $label[1] ) . '">' . esc_html( 'ready' === $item['status'] ? __( 'Kan terug', 'goede-hosting' ) : $label[0] ) . '</strong>';
		if ( '' !== $item['reason'] ) {
			echo '<br><span class="description">' . esc_html( $item['reason'] ) . '</span>';
		}
		echo '</td></tr>';
	}
	echo '</tbody></table><p class="description">' . esc_html__( 'Nieuwe pagina\'s gaan naar de prullenbak; pagina-inhoud krijgt de vorige versie terug.', 'goede-hosting' ) . '</p><p>';
	submit_button( __( 'Aangevinkte wijzigingen terugdraaien', 'goede-hosting' ), 'primary', 'submit', false );
	echo '</p></form>';
	goede_hosting_seo_changes_toggle_script( 'undo[]' );
}

/**
 * A small script for the form just printed: its main button is only active while a change is ticked.
 *
 * @param string $name Name of the checkboxes.
 */
function goede_hosting_seo_changes_toggle_script( $name ) {
	wp_print_inline_script_tag(
		'(function(){var f=document.currentScript.previousElementSibling,n=' . wp_json_encode( $name ) . ';if(!f)return;'
		. 'var b=f.querySelector(\'input[type=submit][name=submit]\'),t=function(){b.disabled=!f.querySelector(\'input[name="\'+n+\'"]:checked\');};'
		. 'if(b){f.addEventListener(\'change\',t);t();}})();'
	);
}
