<?php
/**
 * SEO module: Goede Hosting > SEO-overzicht (administrators).
 *
 * All pages and posts in one table: SEO title, description, keyphrase and
 * noindex editable in bulk, plus what still needs work per page (no keyphrase,
 * automatic description, too long, little text, images without alt text, no
 * page linking to it). Filters per content type and per problem. Second tab:
 * import from Yoast SEO and Rank Math (import.php).
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/** Version of the cached page statistics; raise it to recount. */
const GOEDE_HOSTING_SEO_STATS_VERSION = '1';

/**
 * Menu item.
 */
function goede_hosting_seo_overview_menu() {
	add_submenu_page( 'goede-hosting', __( 'SEO-overzicht', 'goede-hosting' ), __( 'SEO-overzicht', 'goede-hosting' ), 'manage_options', 'goede-hosting-seo-overview', 'goede_hosting_seo_overview_page' );
}
add_action( 'admin_menu', 'goede_hosting_seo_overview_menu', 20 );

/**
 * Words and images without alt text of a post as visitors see it (cached until the post changes).
 *
 * @param WP_Post $post Post.
 * @return array{words: int, noalt: int}
 */
function goede_hosting_seo_post_stats( $post ) {
	$stamp  = $post->post_modified_gmt . '|' . GOEDE_HOSTING_SEO_STATS_VERSION;
	$cached = get_post_meta( $post->ID, '_gh_seo_stats', true );
	if ( is_array( $cached ) && ( $cached['stamp'] ?? '' ) === $stamp ) {
		return $cached;
	}
	$previous        = $GLOBALS['post'] ?? null;
	$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restored below.
	setup_postdata( $post );
	$html            = (string) apply_filters( 'the_content', $post->post_content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
	$GLOBALS['post'] = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restore.
	wp_reset_postdata();
	$html  = (string) preg_replace( '#<(script|style|nav|form)\b[^>]*>.*?</\1>#is', '', $html );
	$noalt = 0;
	if ( preg_match_all( '/<img\b[^>]*>/i', $html, $images ) ) {
		foreach ( $images[0] as $img ) {
			if ( ! preg_match( '/\balt=("|\')\s*[^"\'\s]/i', $img ) && ! preg_match( '/role=("|\')presentation/i', $img ) ) {
				++$noalt;
			}
		}
	}
	$stats = array(
		'stamp' => $stamp,
		'words' => goede_hosting_seo_word_count( $html ),
		'noalt' => $noalt,
	);
	update_post_meta( $post->ID, '_gh_seo_stats', $stats );
	return $stats;
}

/**
 * Incoming links for all published pages, counted in one pass (cached an hour,
 * cleared when anything is saved).
 *
 * @return array<int, int> Post ID => number of other published pages that link to it.
 */
function goede_hosting_seo_incoming_map() {
	$map = get_transient( 'goede_hosting_seo_incoming' );
	if ( is_array( $map ) ) {
		return $map;
	}
	global $wpdb;
	$types = goede_hosting_seo_post_types();
	$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above; read only, admin.
	$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_content FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($in) LIMIT 2000", $types ) );
	$front = (int) get_option( 'page_on_front' );
	$map   = array();
	foreach ( $rows as $row ) {
		if ( (int) $row->ID === $front ) {
			continue;
		}
		$path = untrailingslashit( (string) wp_make_link_relative( get_permalink( (int) $row->ID ) ) );
		if ( '' === $path || '/' === $path ) {
			continue;
		}
		$count   = 0;
		$endings = goede_hosting_seo_link_endings( $path );
		foreach ( $rows as $other ) {
			if ( $other->ID === $row->ID ) {
				continue;
			}
			foreach ( $endings as $needle ) {
				if ( false !== strpos( $other->post_content, $needle ) ) {
					++$count;
					break;
				}
			}
		}
		$map[ (int) $row->ID ] = $count;
	}
	set_transient( 'goede_hosting_seo_incoming', $map, HOUR_IN_SECONDS );
	return $map;
}
add_action(
	'save_post',
	function () {
		delete_transient( 'goede_hosting_seo_incoming' );
	}
);

/**
 * Problems of a post: key => label.
 *
 * @param WP_Post $post     Post.
 * @param array   $incoming Incoming link map.
 * @return array<string, string>
 */
function goede_hosting_seo_post_issues( $post, $incoming ) {
	$issues = array();
	$c      = goede_hosting_seo_post_context( array( 'image' => array() ), $post, 'single' );
	$stats  = goede_hosting_seo_post_stats( $post );
	$full   = 'full' === goede_hosting_seo_profile( $post );
	// The same limits as the analysis in the editor.
	$min = 'post' === $post->post_type ? 300 : 250;
	if ( $full && '' === trim( (string) get_post_meta( $post->ID, '_gh_seo_keyphrase', true ) ) ) {
		$issues['keyphrase'] = __( 'Geen zoekwoord', 'goede-hosting' );
	}
	if ( '' === (string) get_post_meta( $post->ID, '_gh_seo_desc', true ) ) {
		$issues['desc'] = '' === $c['description'] ? __( 'Geen beschrijving', 'goede-hosting' ) : __( 'Automatische beschrijving', 'goede-hosting' );
	} elseif ( mb_strlen( $c['description'] ) > 160 ) {
		$issues['desc_long'] = __( 'Beschrijving te lang', 'goede-hosting' );
	}
	if ( goede_hosting_seo_title_width( $c['title'] ) > 580 ) {
		$issues['title_long'] = __( 'Titel te lang', 'goede-hosting' );
	}
	if ( $full && $stats['words'] < $min / 2 ) {
		/* translators: %d: number of words. */
		$issues['thin'] = sprintf( _n( 'Weinig tekst (%d woord)', 'Weinig tekst (%d woorden)', $stats['words'], 'goede-hosting' ), $stats['words'] );
	}
	if ( $stats['noalt'] ) {
		/* translators: %d: number of images. */
		$issues['alt'] = sprintf( _n( '%d afbeelding zonder alt', '%d afbeeldingen zonder alt', $stats['noalt'], 'goede-hosting' ), $stats['noalt'] );
	}
	if ( $full && 'publish' === $post->post_status && isset( $incoming[ $post->ID ] ) && 0 === $incoming[ $post->ID ] && ! goede_hosting_seo_in_menu( $post ) ) {
		$issues['orphan'] = __( 'Geen links hierheen', 'goede-hosting' );
	}
	if ( $c['noindex'] ) {
		$issues['noindex'] = __( 'Niet in zoekmachines', 'goede-hosting' );
	}
	return $issues;
}

/**
 * Saves the bulk editor.
 */
function goede_hosting_seo_overview_save() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Je mag dit niet doen.', 'goede-hosting' ), 403 );
	}
	check_admin_referer( 'gh_seo_bulk' );
	$rows    = isset( $_POST['rows'] ) && is_array( $_POST['rows'] ) ? wp_unslash( $_POST['rows'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value goes through the meta sanitiser below.
	$changed = 0;
	foreach ( $rows as $id => $row ) {
		$id = absint( $id );
		if ( ! $id || ! is_array( $row ) || ! current_user_can( 'edit_post', $id ) || ! in_array( get_post_type( $id ), goede_hosting_seo_post_types(), true ) ) {
			continue;
		}
		$row    = array_map( fn( $v ) => is_scalar( $v ) ? (string) $v : '', $row );
		$extra  = array_slice( explode( "\n", (string) get_post_meta( $id, '_gh_seo_keyphrase', true ) ), 1 );
		$values = array(
			'_gh_seo_title'     => (string) ( $row['title'] ?? '' ),
			'_gh_seo_desc'      => (string) ( $row['desc'] ?? '' ),
			'_gh_seo_keyphrase' => trim( implode( "\n", array_merge( array( (string) ( $row['keyphrase'] ?? '' ) ), $extra ) ) ),
			'_gh_seo_noindex'   => ! empty( $row['noindex'] ),
		);
		$any    = false;
		foreach ( $values as $key => $value ) {
			$clean = call_user_func( goede_hosting_seo_sanitizer( $key ), $value );
			$old   = get_post_meta( $id, $key, true );
			if ( (string) $clean !== (string) $old && ! ( '' === (string) $old && ( false === $clean || '' === $clean ) ) ) {
				if ( '' === $clean || false === $clean ) {
					delete_post_meta( $id, $key );
				} else {
					update_post_meta( $id, $key, $clean );
				}
				$any = true;
			}
		}
		if ( $any ) {
			++$changed;
		}
	}
	/* translators: %d: number of pages. */
	set_transient( 'gh_seo_overview_notice_' . get_current_user_id(), sprintf( _n( '%d pagina bijgewerkt.', '%d pagina\'s bijgewerkt.', $changed, 'goede-hosting' ), $changed ), MINUTE_IN_SECONDS );
	wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=goede-hosting-seo-overview' ) );
	exit;
}
add_action( 'admin_post_gh_seo_bulk', 'goede_hosting_seo_overview_save' );

/**
 * The page.
 */
function goede_hosting_seo_overview_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view parameters.
	$tab = sanitize_key( wp_unslash( $_GET['tab'] ?? 'overview' ) );
	echo '<div class="wrap"><h1>' . esc_html__( 'SEO-overzicht', 'goede-hosting' ) . '</h1>';
	foreach ( array( 'gh_seo_overview_notice_', 'gh_seo_import_notice_' ) as $prefix ) {
		$notice = get_transient( $prefix . get_current_user_id() );
		if ( $notice ) {
			delete_transient( $prefix . get_current_user_id() );
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $notice ) . '</p></div>';
		}
	}
	$base = admin_url( 'admin.php?page=goede-hosting-seo-overview' );
	echo '<nav class="nav-tab-wrapper"><a class="nav-tab' . ( 'import' !== $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( $base ) . '">' . esc_html__( 'Pagina\'s', 'goede-hosting' ) . '</a><a class="nav-tab' . ( 'import' === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( add_query_arg( 'tab', 'import', $base ) ) . '">' . esc_html__( 'Importeren uit Yoast of Rank Math', 'goede-hosting' ) . '</a></nav>';
	if ( 'import' === $tab ) {
		goede_hosting_seo_import_tab();
		echo '</div>';
		return;
	}

	$types  = goede_hosting_seo_post_types();
	$type   = sanitize_key( wp_unslash( $_GET['type'] ?? '' ) );
	$type   = in_array( $type, $types, true ) ? $type : '';
	$issue  = sanitize_key( wp_unslash( $_GET['issue'] ?? '' ) );
	$search = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
	$paged  = max( 1, absint( $_GET['paged'] ?? 1 ) );
	// phpcs:enable

	$posts    = get_posts(
		array(
			'post_type'      => '' !== $type ? $type : $types,
			'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
			'posts_per_page' => 1000, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- one admin overview; small sites.
			'orderby'        => array(
				'post_type' => 'ASC',
				'title'     => 'ASC',
			),
			's'              => $search,
		)
	);
	$incoming = goede_hosting_seo_incoming_map();
	$labels   = array(
		'keyphrase'  => __( 'Geen zoekwoord', 'goede-hosting' ),
		'desc'       => __( 'Geen eigen beschrijving', 'goede-hosting' ),
		'title_long' => __( 'Titel te lang', 'goede-hosting' ),
		'desc_long'  => __( 'Beschrijving te lang', 'goede-hosting' ),
		'thin'       => __( 'Weinig tekst', 'goede-hosting' ),
		'alt'        => __( 'Afbeeldingen zonder alt', 'goede-hosting' ),
		'orphan'     => __( 'Geen links hierheen', 'goede-hosting' ),
		'noindex'    => __( 'Niet in zoekmachines', 'goede-hosting' ),
	);
	$counts   = array_fill_keys( array_keys( $labels ), 0 );
	$rows     = array();
	foreach ( $posts as $post ) {
		$issues = goede_hosting_seo_post_issues( $post, $incoming );
		foreach ( array_keys( $issues ) as $key ) {
			if ( isset( $counts[ $key ] ) ) {
				++$counts[ $key ];
			}
		}
		if ( '' === $issue || isset( $issues[ $issue ] ) ) {
			$rows[] = array( $post, $issues );
		}
	}

	// Summary: one link per problem (filters the table).
	echo '<p>' . esc_html__( 'Alle pagina\'s op een rij. Pas titels, beschrijvingen, zoekwoorden en noindex hier in één keer aan; klik op een probleem om alleen die pagina\'s te zien.', 'goede-hosting' ) . '</p><p class="gh-seo-summary">';
	/* translators: %d: number of pages. */
	echo '<a class="button' . ( '' === $issue ? ' button-primary' : '' ) . '" href="' . esc_url( remove_query_arg( array( 'issue', 'paged' ) ) ) . '">' . esc_html( sprintf( __( 'Alles (%d)', 'goede-hosting' ), count( $posts ) ) ) . '</a> ';
	foreach ( $labels as $key => $label ) {
		if ( $counts[ $key ] ) {
			echo '<a class="button' . ( $issue === $key ? ' button-primary' : '' ) . '" href="' . esc_url( add_query_arg( 'issue', $key, remove_query_arg( 'paged' ) ) ) . '">' . esc_html( $label . ' (' . $counts[ $key ] . ')' ) . '</a> ';
		}
	}
	echo '</p>';
	global $wpdb;
	$noalt = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wp_attachment_image_alt' WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE 'image/%' AND ( m.meta_value IS NULL OR m.meta_value = '' )" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read-only count, admin.
	if ( $noalt ) {
		/* translators: %d: number of images. */
		echo '<p><span class="dashicons dashicons-format-image" aria-hidden="true"></span> ' . esc_html( sprintf( _n( 'In de mediabibliotheek heeft %d afbeelding geen alt-tekst.', 'In de mediabibliotheek hebben %d afbeeldingen geen alt-tekst.', $noalt, 'goede-hosting' ), $noalt ) ) . ' <a href="' . esc_url( admin_url( 'upload.php?mode=list' ) ) . '">' . esc_html__( 'Naar Media', 'goede-hosting' ) . '</a></p>';
	}

	// Filters.
	echo '<form method="get" style="margin:12px 0;display:flex;gap:6px;flex-wrap:wrap"><input type="hidden" name="page" value="goede-hosting-seo-overview">';
	if ( '' !== $issue ) {
		echo '<input type="hidden" name="issue" value="' . esc_attr( $issue ) . '">';
	}
	echo '<select name="type"><option value="">' . esc_html__( 'Alle soorten', 'goede-hosting' ) . '</option>';
	foreach ( $types as $t ) {
		$object = get_post_type_object( $t );
		echo '<option value="' . esc_attr( $t ) . '"' . selected( $type, $t, false ) . '>' . esc_html( $object ? $object->labels->name : $t ) . '</option>';
	}
	echo '</select><input type="search" name="s" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Zoeken', 'goede-hosting' ) . '"><button class="button">' . esc_html__( 'Filteren', 'goede-hosting' ) . '</button></form>';

	$per_page = 20;
	$total    = count( $rows );
	$rows     = array_slice( $rows, ( $paged - 1 ) * $per_page, $per_page );
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="gh_seo_bulk">';
	wp_nonce_field( 'gh_seo_bulk' );
	echo '<table class="widefat striped gh-seo-overview"><thead><tr><th style="width:18%">' . esc_html__( 'Pagina', 'goede-hosting' ) . '</th><th style="width:22%">' . esc_html__( 'SEO-titel', 'goede-hosting' ) . '</th><th>' . esc_html__( 'Metabeschrijving', 'goede-hosting' ) . '</th><th style="width:14%">' . esc_html__( 'Zoekwoord', 'goede-hosting' ) . '</th><th style="width:5%">' . esc_html__( 'Noindex', 'goede-hosting' ) . '</th><th style="width:15%">' . esc_html__( 'Aandacht', 'goede-hosting' ) . '</th></tr></thead><tbody>';
	if ( ! $rows ) {
		echo '<tr><td colspan="6">' . esc_html__( 'Geen pagina\'s gevonden.', 'goede-hosting' ) . '</td></tr>';
	}
	foreach ( $rows as $item ) {
		list( $post, $issues ) = $item;
		$s                     = goede_hosting_seo_settings();
		$values                = array(
			'titel'        => wp_specialchars_decode( get_the_title( $post ), ENT_QUOTES ),
			'samenvatting' => goede_hosting_seo_post_auto( $post ),
		);
		$auto                  = goede_hosting_seo_fill( (int) get_option( 'page_on_front' ) === $post->ID ? $s['titles']['home'] : $s['titles']['single'], $values );
		$kp                    = (string) strtok( (string) get_post_meta( $post->ID, '_gh_seo_keyphrase', true ), "\n" );
		$status                = 'publish' !== $post->post_status ? ' <span class="post-state">— ' . esc_html( get_post_status_object( $post->post_status )->label ?? $post->post_status ) . '</span>' : '';
		$badges                = '';
		foreach ( $issues as $key => $label ) {
			$badges .= '<span style="display:inline-block;margin:0 4px 4px 0;padding:1px 6px;border-radius:9px;font-size:11px;background:' . ( in_array( $key, array( 'desc', 'noindex' ), true ) ? '#f0f0f1' : '#fcf0e3' ) . '">' . esc_html( $label ) . '</span>';
		}
		$name = 'rows[' . (int) $post->ID . ']';
		printf(
			'<tr><td><strong><a href="%1$s">%2$s</a></strong>%3$s<br><span class="description">%4$s</span> · <a href="%5$s" target="_blank" rel="noopener">%6$s</a></td><td><input type="text" class="widefat" name="%7$s[title]" value="%8$s" placeholder="%9$s" maxlength="200"></td><td><textarea class="widefat" rows="2" name="%7$s[desc]" placeholder="%10$s" maxlength="400">%11$s</textarea></td><td><input type="text" class="widefat" name="%7$s[keyphrase]" value="%12$s" maxlength="80"></td><td><input type="checkbox" name="%7$s[noindex]" value="1" aria-label="%13$s"%14$s></td><td>%15$s</td></tr>',
			esc_url( (string) get_edit_post_link( $post->ID ) ),
			esc_html( '' !== get_the_title( $post ) ? get_the_title( $post ) : __( '(geen titel)', 'goede-hosting' ) ),
			$status, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			esc_html( get_post_type_object( $post->post_type )->labels->singular_name ?? $post->post_type ),
			esc_url( (string) get_permalink( $post ) ),
			esc_html__( 'bekijken', 'goede-hosting' ),
			esc_attr( $name ),
			esc_attr( (string) get_post_meta( $post->ID, '_gh_seo_title', true ) ),
			esc_attr( $auto ),
			esc_attr( goede_hosting_seo_trim( (string) $values['samenvatting'], 155 ) ),
			esc_textarea( (string) get_post_meta( $post->ID, '_gh_seo_desc', true ) ),
			esc_attr( $kp ),
			/* translators: %s: page title. */
			esc_attr( sprintf( __( 'Noindex voor %s', 'goede-hosting' ), get_the_title( $post ) ) ),
			checked( (bool) get_post_meta( $post->ID, '_gh_seo_noindex', true ), true, false ),
			'' !== $badges ? $badges : '<span style="color:#00a32a">' . esc_html__( 'In orde', 'goede-hosting' ) . '</span>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		);
	}
	echo '</tbody></table>';
	submit_button( __( 'Wijzigingen opslaan', 'goede-hosting' ) );
	echo '</form>';
	$pages = (int) ceil( $total / $per_page );
	if ( $pages > 1 ) {
		echo '<div class="tablenav"><div class="tablenav-pages">' . paginate_links( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core function.
			array(
				'base'    => esc_url_raw( add_query_arg( 'paged', '%#%' ) ),
				'format'  => '',
				'current' => $paged,
				'total'   => $pages,
			)
		) . '</div></div>';
	}
	echo '<p class="description">' . esc_html__( 'Leeg laten is prima: dan maakt de site titel en beschrijving automatisch. Meer zoekwoorden en de analyse staan in de editor, paneel SEO-analyse.', 'goede-hosting' ) . '</p></div>';
}
