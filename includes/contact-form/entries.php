<?php
/**
 * Forms: working with submissions in Inzendingen.
 *
 *  - Read / unread: a submission is read once opened; new ones are bold with a
 *    "Nieuw" label and can be marked unread again.
 *  - Star: mark important submissions (column ★, list filter "Met ster").
 *  - Notes: short notes per submission (who, when, text).
 *  - Search: the search box also searches the answers.
 *  - CSV export of the current selection (form filter), safe for spreadsheets:
 *    values that start with = + - @ or a tab get a leading apostrophe, so Excel
 *    and Sheets never run them as formulas (CSV injection).
 *
 * Every action checks the capability to edit the submission (administrators)
 * and a nonce.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin-post URL of an action on one submission.
 *
 * @param string $action  goede_hosting_inzending_<action>.
 * @param int    $post_id Submission ID.
 * @param array  $args    Extra query args.
 * @return string Unescaped URL.
 */
function goede_hosting_inzending_action_url( $action, $post_id, $args = array() ) {
	// Own nonce parameter: the notes button posts the edit form, whose _wpnonce
	// field would otherwise override this one.
	$query = array(
		'action'   => 'goede_hosting_inzending_' . $action,
		'id'       => (int) $post_id,
		'gh_nonce' => wp_create_nonce( 'goede_hosting_inzending_' . $action . '_' . (int) $post_id ),
	);
	return add_query_arg( array_merge( $query, $args ), admin_url( 'admin-post.php' ) );
}

/**
 * Checks capability + nonce of an action and returns the submission ID.
 *
 * @param string $action Action name.
 * @return int
 */
function goede_hosting_inzending_verify_action( $action ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- verified right below.
	$post_id = isset( $_REQUEST['id'] ) ? absint( wp_unslash( $_REQUEST['id'] ) ) : 0;
	check_admin_referer( 'goede_hosting_inzending_' . $action . '_' . $post_id, 'gh_nonce' );
	if ( ! $post_id || GOEDE_HOSTING_INZENDING !== get_post_type( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
		wp_die( esc_html__( 'Je hebt geen toegang tot deze inzending.', 'goede-hosting' ), 403 );
	}
	return $post_id;
}

/**
 * Back to where the action came from.
 *
 * @param int $post_id Submission ID.
 */
function goede_hosting_inzending_back( $post_id ) {
	$back = wp_get_referer();
	wp_safe_redirect( $back ? $back : admin_url( 'post.php?post=' . (int) $post_id . '&action=edit' ) );
	exit;
}

// -----------------------------------------------------------------------------
// Read / unread and star
// -----------------------------------------------------------------------------

/**
 * Marks a submission read when it is opened.
 *
 * @param WP_Post $post Post.
 */
function goede_hosting_inzending_mark_read( $post ) {
	if ( $post instanceof WP_Post && GOEDE_HOSTING_INZENDING === $post->post_type && current_user_can( 'edit_post', $post->ID ) ) {
		update_post_meta( $post->ID, '_gh_gelezen', '1' );
	}
}
add_action( 'add_meta_boxes_' . GOEDE_HOSTING_INZENDING, 'goede_hosting_inzending_mark_read', 1 );

/**
 * Action: mark unread.
 */
function goede_hosting_inzending_unread_action() {
	$post_id = goede_hosting_inzending_verify_action( 'ongelezen' );
	delete_post_meta( $post_id, '_gh_gelezen' );
	wp_safe_redirect( admin_url( 'edit.php?post_type=' . GOEDE_HOSTING_INZENDING ) );
	exit;
}
add_action( 'admin_post_goede_hosting_inzending_ongelezen', 'goede_hosting_inzending_unread_action' );

/**
 * Action: toggle the star.
 */
function goede_hosting_inzending_star_action() {
	$post_id = goede_hosting_inzending_verify_action( 'ster' );
	if ( '1' === get_post_meta( $post_id, '_gh_ster', true ) ) {
		delete_post_meta( $post_id, '_gh_ster' );
	} else {
		update_post_meta( $post_id, '_gh_ster', '1' );
	}
	goede_hosting_inzending_back( $post_id );
}
add_action( 'admin_post_goede_hosting_inzending_ster', 'goede_hosting_inzending_star_action' );

/**
 * Star column first, after the checkbox.
 *
 * @param array $columns Columns.
 * @return array
 */
function goede_hosting_inzending_star_column( $columns ) {
	$out = array();
	foreach ( $columns as $key => $label ) {
		$out[ $key ] = $label;
		if ( 'cb' === $key ) {
			$out['gh_ster'] = '<span class="screen-reader-text">' . esc_html__( 'Ster', 'goede-hosting' ) . '</span><span aria-hidden="true">★</span>';
		}
	}
	return $out;
}
add_filter( 'manage_' . GOEDE_HOSTING_INZENDING . '_posts_columns', 'goede_hosting_inzending_star_column', 20 );

/**
 * Star column content and the "Nieuw" label.
 *
 * @param string $column  Column key.
 * @param int    $post_id Post ID.
 */
function goede_hosting_inzending_star_cell( $column, $post_id ) {
	if ( 'gh_ster' === $column ) {
		$on = '1' === get_post_meta( $post_id, '_gh_ster', true );
		printf(
			'<a class="gh-ster%1$s" href="%2$s" title="%3$s" aria-label="%3$s">%4$s</a>',
			$on ? ' gh-ster--aan' : '',
			esc_url( goede_hosting_inzending_action_url( 'ster', $post_id ) ),
			esc_attr( $on ? __( 'Ster weghalen', 'goede-hosting' ) : __( 'Ster geven', 'goede-hosting' ) ),
			$on ? '★' : '☆'
		);
	}
	if ( 'gh_naam' === $column && '1' !== get_post_meta( $post_id, '_gh_gelezen', true ) ) {
		echo ' <span class="gh-nieuw">' . esc_html__( 'Nieuw', 'goede-hosting' ) . '</span>';
	}
}
add_action( 'manage_' . GOEDE_HOSTING_INZENDING . '_posts_custom_column', 'goede_hosting_inzending_star_cell', 20, 2 );

/**
 * Row class for unread submissions (bold).
 *
 * @param string[] $classes Classes.
 * @param string[] $css     Extra classes (unused).
 * @param int      $post_id Post ID.
 * @return string[]
 */
function goede_hosting_inzending_row_class( $classes, $css, $post_id ) {
	unset( $css );
	if ( GOEDE_HOSTING_INZENDING === get_post_type( $post_id ) && is_admin() && '1' !== get_post_meta( $post_id, '_gh_gelezen', true ) ) {
		$classes[] = 'gh-ongelezen';
	}
	return $classes;
}
add_filter( 'post_class', 'goede_hosting_inzending_row_class', 10, 3 );

/**
 * Row action "Markeer als ongelezen".
 *
 * @param array   $actions Row actions.
 * @param WP_Post $post    Post.
 * @return array
 */
function goede_hosting_inzending_unread_row_action( $actions, $post ) {
	if ( GOEDE_HOSTING_INZENDING === $post->post_type && '1' === get_post_meta( $post->ID, '_gh_gelezen', true ) && current_user_can( 'edit_post', $post->ID ) ) {
		$actions['gh_ongelezen'] = '<a href="' . esc_url( goede_hosting_inzending_action_url( 'ongelezen', $post->ID ) ) . '">' . esc_html__( 'Markeer als ongelezen', 'goede-hosting' ) . '</a>';
	}
	return $actions;
}
add_filter( 'post_row_actions', 'goede_hosting_inzending_unread_row_action', 20, 2 );

/**
 * List views "Ongelezen" and "Met ster".
 *
 * @param array $views Views.
 * @return array
 */
function goede_hosting_inzending_views( $views ) {
	$base = admin_url( 'edit.php?post_type=' . GOEDE_HOSTING_INZENDING );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- list view switch.
	$view = isset( $_GET['gh_weergave'] ) ? sanitize_key( wp_unslash( $_GET['gh_weergave'] ) ) : '';
	foreach ( array(
		'ongelezen' => __( 'Ongelezen', 'goede-hosting' ),
		'ster'      => __( 'Met ster', 'goede-hosting' ),
	) as $key => $label ) {
		$views[ 'gh_' . $key ] = '<a href="' . esc_url( add_query_arg( 'gh_weergave', $key, $base ) ) . '"' . ( $view === $key ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
	}
	return $views;
}
add_filter( 'views_edit-' . GOEDE_HOSTING_INZENDING, 'goede_hosting_inzending_views' );

/**
 * Applies the views and the answer search to the list query.
 *
 * @param WP_Query $query Query.
 */
function goede_hosting_inzending_list_query( $query ) {
	if ( ! is_admin() || ! $query->is_main_query() || GOEDE_HOSTING_INZENDING !== $query->get( 'post_type' ) ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- list view switch.
	$view = isset( $_GET['gh_weergave'] ) ? sanitize_key( wp_unslash( $_GET['gh_weergave'] ) ) : '';
	$meta = (array) $query->get( 'meta_query' );
	if ( 'ongelezen' === $view ) {
		$meta[] = array(
			'key'     => '_gh_gelezen',
			'compare' => 'NOT EXISTS',
		);
	} elseif ( 'ster' === $view ) {
		$meta[] = array(
			'key'   => '_gh_ster',
			'value' => '1',
		);
	}
	if ( $meta ) {
		$query->set( 'meta_query', $meta );
	}
	if ( '' !== (string) $query->get( 's' ) ) {
		add_filter( 'posts_search', 'goede_hosting_inzending_search_sql', 10, 2 );
	}
}
add_action( 'pre_get_posts', 'goede_hosting_inzending_list_query', 20 );

/**
 * Search also in the answers (post meta of the submission).
 *
 * @param string   $search SQL of the search.
 * @param WP_Query $query  Query.
 * @return string
 */
function goede_hosting_inzending_search_sql( $search, $query ) {
	global $wpdb;
	remove_filter( 'posts_search', 'goede_hosting_inzending_search_sql', 10 );
	$term = trim( (string) $query->get( 's' ) );
	if ( '' === $term || '' === $search ) {
		return $search;
	}
	$like = '%' . $wpdb->esc_like( $term ) . '%';
	// Answers are stored as _gh_<field>; internal keys (velden, bestanden …) are arrays and never match a plain LIKE.
	$sub = $wpdb->prepare(
		"{$wpdb->posts}.ID IN ( SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key LIKE %s AND meta_value LIKE %s )",
		$wpdb->esc_like( '_gh_' ) . '%',
		$like
	);
	return (string) preg_replace( '/^\s*AND\s*\(/', ' AND ( ' . $sub . ' OR ', $search, 1 );
}

// -----------------------------------------------------------------------------
// Notes
// -----------------------------------------------------------------------------

/**
 * Meta box with the notes.
 */
function goede_hosting_inzending_notes_box_register() {
	add_meta_box( 'goede-hosting-notities', __( 'Notities', 'goede-hosting' ), 'goede_hosting_inzending_notes_box', GOEDE_HOSTING_INZENDING, 'normal', 'default' );
}
add_action( 'add_meta_boxes_' . GOEDE_HOSTING_INZENDING, 'goede_hosting_inzending_notes_box_register' );

/**
 * Notes of a submission.
 *
 * @param int $post_id Submission ID.
 * @return array
 */
function goede_hosting_inzending_notes( $post_id ) {
	$notes = get_post_meta( $post_id, '_gh_notities', true );
	return is_array( $notes ) ? $notes : array();
}

/**
 * The notes box (list + form to add one).
 *
 * @param WP_Post $post Post.
 */
function goede_hosting_inzending_notes_box( $post ) {
	$notes = goede_hosting_inzending_notes( $post->ID );
	if ( $notes ) {
		echo '<ul class="gh-notities">';
		foreach ( $notes as $note ) {
			$user = get_userdata( (int) ( $note['user'] ?? 0 ) );
			printf(
				'<li><p>%1$s</p><span class="description">%2$s · %3$s</span></li>',
				nl2br( esc_html( (string) ( $note['text'] ?? '' ) ) ),
				esc_html( $user ? $user->display_name : __( 'onbekend', 'goede-hosting' ) ),
				esc_html( wp_date( 'Y-m-d H:i', (int) ( $note['time'] ?? 0 ) ) )
			);
		}
		echo '</ul>';
	} else {
		echo '<p class="description">' . esc_html__( 'Nog geen notities.', 'goede-hosting' ) . '</p>';
	}
	// A separate form would be nested inside the post form; the button posts to admin-post via formaction.
	printf(
		'<p><label class="screen-reader-text" for="gh-notitie">%1$s</label><textarea class="large-text" rows="3" id="gh-notitie" name="gh_notitie" maxlength="2000" placeholder="%1$s"></textarea></p><p><button type="submit" class="button" formaction="%2$s" formmethod="post">%3$s</button></p>',
		esc_attr__( 'Notitie toevoegen', 'goede-hosting' ),
		esc_url( goede_hosting_inzending_action_url( 'notitie', $post->ID ) ),
		esc_html__( 'Notitie opslaan', 'goede-hosting' )
	);
}

/**
 * Action: add a note.
 */
function goede_hosting_inzending_note_action() {
	$post_id = goede_hosting_inzending_verify_action( 'notitie' );
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in goede_hosting_inzending_verify_action().
	$text = isset( $_POST['gh_notitie'] ) && is_string( $_POST['gh_notitie'] ) ? trim( sanitize_textarea_field( wp_unslash( $_POST['gh_notitie'] ) ) ) : '';
	if ( '' !== $text ) {
		$notes   = goede_hosting_inzending_notes( $post_id );
		$notes[] = array(
			'user' => get_current_user_id(),
			'time' => time(),
			'text' => function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 2000 ) : substr( $text, 0, 2000 ),
		);
		update_post_meta( $post_id, '_gh_notities', array_slice( $notes, -50 ) );
	}
	wp_safe_redirect( admin_url( 'post.php?post=' . $post_id . '&action=edit' ) );
	exit;
}
add_action( 'admin_post_goede_hosting_inzending_notitie', 'goede_hosting_inzending_note_action' );

// -----------------------------------------------------------------------------
// CSV export
// -----------------------------------------------------------------------------

/**
 * Button "Exporteren (CSV)" above the list (exports the current form filter).
 *
 * @param string $which top or bottom.
 */
function goede_hosting_inzending_export_button( $which ) {
	if ( 'top' !== $which || ! goede_hosting_inzending_is_screen() || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- list filter.
	$form = isset( $_GET['gh_formulier'] ) ? sanitize_key( wp_unslash( $_GET['gh_formulier'] ) ) : '';
	$url  = wp_nonce_url(
		add_query_arg(
			array(
				'action'       => 'goede_hosting_inzendingen_csv',
				'gh_formulier' => $form,
			),
			admin_url( 'admin-post.php' )
		),
		'goede_hosting_inzendingen_csv'
	);
	echo '<div class="alignleft actions"><a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Exporteren (CSV)', 'goede-hosting' ) . '</a></div>';
}
add_action( 'manage_posts_extra_tablenav', 'goede_hosting_inzending_export_button' );

/**
 * A value made safe for spreadsheets (no formulas).
 *
 * @param string $value Value.
 * @return string
 */
function goede_hosting_csv_cell( $value ) {
	$value = (string) $value;
	return preg_match( '/^[=+\-@\t\r]/', $value ) ? "'" . $value : $value;
}

/**
 * Action: the CSV file.
 */
function goede_hosting_inzendingen_csv() {
	check_admin_referer( 'goede_hosting_inzendingen_csv' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Je hebt geen toegang tot deze export.', 'goede-hosting' ), 403 );
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified above.
	$form = isset( $_GET['gh_formulier'] ) && '' !== $_GET['gh_formulier'] ? absint( wp_unslash( $_GET['gh_formulier'] ) ) : null;
	$args = array(
		'post_type'      => GOEDE_HOSTING_INZENDING,
		'post_status'    => 'private',
		'posts_per_page' => 500, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- export in batches of 500, admins only.
		'orderby'        => 'date',
		'order'          => 'DESC',
		'fields'         => 'ids',
		'no_found_rows'  => true,
	);
	if ( null !== $form ) {
		$args['meta_query'] = $form // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin export.
			? array(
				array(
					'key'   => '_gh_formulier',
					'value' => (string) $form,
				),
			)
			: array(
				'relation' => 'OR',
				array(
					'key'     => '_gh_formulier',
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'   => '_gh_formulier',
					'value' => '0',
				),
			);
	}

	// Columns: every field that appears in the selection, in order of first appearance.
	$columns = array();
	$rows    = array();
	for ( $page = 1; $page <= 20; $page++ ) {
		$ids = get_posts( array_merge( $args, array( 'paged' => $page ) ) );
		if ( ! $ids ) {
			break;
		}
		foreach ( $ids as $id ) {
			$labels = goede_hosting_inzending_fields( $id );
			$row    = array();
			foreach ( $labels as $key => $label ) {
				if ( ! isset( $columns[ $key ] ) ) {
					$columns[ $key ] = $label;
				}
				$row[ $key ] = goede_hosting_inzending_meta( $id, $key );
			}
			$form_id = (int) goede_hosting_inzending_meta( $id, 'formulier' );
			$rows[]  = array(
				'datum'     => (string) get_the_date( 'Y-m-d H:i', $id ),
				'formulier' => $form_id ? get_the_title( $form_id ) : __( 'Contactformulier', 'goede-hosting' ),
				'velden'    => $row,
				'gelezen'   => '1' === get_post_meta( $id, '_gh_gelezen', true ) ? __( 'ja', 'goede-hosting' ) : __( 'nee', 'goede-hosting' ),
				'ster'      => '1' === get_post_meta( $id, '_gh_ster', true ) ? '★' : '',
			);
		}
	}

	$name = 'inzendingen-' . ( $form ? sanitize_title( get_the_title( $form ) ) . '-' : '' ) . gmdate( 'Y-m-d' ) . '.csv';
	nocache_headers();
	header( 'Content-Type: text/csv; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="' . $name . '"' );
	header( 'X-Content-Type-Options: nosniff' );
	$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming the export.
	fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- UTF-8 BOM, so Excel shows accents correctly.
	// Semicolons: the separator Excel expects with Dutch regional settings.
	fputcsv( $out, array_map( 'goede_hosting_csv_cell', array_merge( array( __( 'Datum', 'goede-hosting' ), __( 'Formulier', 'goede-hosting' ) ), array_values( $columns ), array( __( 'Gelezen', 'goede-hosting' ), __( 'Ster', 'goede-hosting' ) ) ) ), ';', '"', '' );
	foreach ( $rows as $row ) {
		$line = array( $row['datum'], $row['formulier'] );
		foreach ( array_keys( $columns ) as $key ) {
			$line[] = $row['velden'][ $key ] ?? '';
		}
		$line[] = $row['gelezen'];
		$line[] = $row['ster'];
		fputcsv( $out, array_map( 'goede_hosting_csv_cell', $line ), ';', '"', '' );
	}
	fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- idem.
	exit;
}
add_action( 'admin_post_goede_hosting_inzendingen_csv', 'goede_hosting_inzendingen_csv' );

/**
 * Admin styles for the list (unread bold, star, label) and the notes.
 */
function goede_hosting_inzending_admin_css() {
	if ( ! goede_hosting_inzending_is_screen() ) {
		return;
	}
	echo '<style>.gh-ongelezen .row-title{font-weight:700}.gh-nieuw{display:inline-block;margin-left:6px;padding:1px 7px;border-radius:9px;background:#2271b1;color:#fff;font-size:11px;font-weight:600;vertical-align:middle}.column-gh_ster{width:2.4em}.gh-ster{font-size:18px;text-decoration:none;color:#c3c4c7}.gh-ster--aan{color:#dba617}.gh-notities{margin:0 0 12px}.gh-notities li{padding:8px 0;border-bottom:1px solid #f0f0f1}.gh-notities p{margin:0 0 4px}</style>';
}
add_action( 'admin_head', 'goede_hosting_inzending_admin_css' );
