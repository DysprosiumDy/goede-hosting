<?php
/**
 * SEO module: Goede Hosting > SEO-overzicht (everyone with
 * goede_hosting_seo_capability(), by default Editors and Administrators; each
 * row is only saved when the user may edit that post, and noindex only with
 * goede_hosting_seo_can_advanced()).
 *
 * All pages and posts in one table: SEO title, description, keyphrase and
 * noindex editable in bulk, plus what still needs work per page (no keyphrase,
 * automatic description, too long, little text, images without alt text, no
 * page linking to it). Filters per content type and per problem. Second tab:
 * import from Yoast SEO and Rank Math (import.php); third tab (administrators):
 * import an SEO change file (changes-admin.php).
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/** Version of the cached page statistics; raise it to recount. */
const GOEDE_HOSTING_SEO_STATS_VERSION = '2';

/**
 * Menu item.
 */
function goede_hosting_seo_overview_menu() {
	add_submenu_page( 'goede-hosting', __( 'SEO-overzicht', 'goede-hosting' ), __( 'SEO-overzicht', 'goede-hosting' ), goede_hosting_seo_capability(), 'goede-hosting-seo-overview', 'goede_hosting_seo_overview_page' );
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
	$html  = (string) preg_replace( '#<(nav|form)\b[^>]*>.*?</\1>#is', '', goede_hosting_seo_render( $post ) );
	$noalt = 0;
	if ( preg_match_all( '/<img\b[^>]*>/i', $html, $images ) ) {
		foreach ( $images[0] as $img ) {
			if ( ! preg_match( '/\balt=("|\')\s*[^"\'\s]/i', $img ) && ! preg_match( '/role=("|\')presentation/i', $img ) ) {
				++$noalt;
			}
		}
	}
	$stats = array(
		'stamp'  => $stamp,
		'words'  => goede_hosting_seo_word_count( $html ),
		'noalt'  => $noalt,
		'broken' => 'publish' === $post->post_status ? count( goede_hosting_seo_broken_links( $html, $post->ID ) ) : 0,
	);
	update_post_meta( $post->ID, '_gh_seo_stats', $stats );
	return $stats;
}


/**
 * Problems of a post: key => label.
 *
 * @param WP_Post $post     Post.
 * @param array   $incoming Incoming link map.
 * @return array<string, string>
 */
function goede_hosting_seo_post_issues( $post, $incoming ) {
	$issues = array();
	$c      = goede_hosting_seo_post_values( $post );
	$stats  = goede_hosting_seo_post_stats( $post );
	$full   = 'full' === goede_hosting_seo_profile( $post );
	// The same limits as the analysis in the editor.
	$limits = goede_hosting_seo_limits();
	$min    = 'post' === $post->post_type ? $limits['wordsPost'] : $limits['wordsPage'];
	if ( $full && '' === trim( (string) get_post_meta( $post->ID, '_gh_seo_keyphrase', true ) ) ) {
		/* translators: %s: the automatic keyphrase. */
		$issues['keyphrase'] = sprintf( __( 'Automatisch zoekwoord: %s', 'goede-hosting' ), goede_hosting_seo_keyphrases( $post )['phrases'][0] ?? '' );
	}
	if ( '' === (string) get_post_meta( $post->ID, '_gh_seo_desc', true ) ) {
		$issues['desc'] = '' === $c['description'] ? __( 'Geen beschrijving', 'goede-hosting' ) : __( 'Automatische beschrijving', 'goede-hosting' );
	} elseif ( mb_strlen( $c['description'] ) > $limits['descMax'] ) {
		$issues['desc_long'] = __( 'Beschrijving te lang', 'goede-hosting' );
	}
	if ( goede_hosting_seo_title_width( $c['title'] ) > $limits['titlePx'] ) {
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
	if ( ! empty( $stats['broken'] ) ) {
		/* translators: %d: number of links. */
		$issues['broken'] = sprintf( _n( '%d kapotte link', '%d kapotte links', $stats['broken'], 'goede-hosting' ), $stats['broken'] );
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
	goede_hosting_seo_admin_guard( 'gh_seo_bulk', goede_hosting_seo_capability() );
	// noindex is an advanced field (as in the editor panel): only who may set it there.
	$advanced = goede_hosting_seo_can_advanced();
	// phpcs:disable WordPress.Security.NonceVerification -- checked in goede_hosting_seo_admin_guard().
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
		if ( ! $advanced ) {
			unset( $values['_gh_seo_noindex'] );
		}
		$any = false;
		foreach ( $values as $key => $value ) {
			$clean = call_user_func( goede_hosting_seo_sanitizer( $key ), $value );
			$old   = get_post_meta( $id, $key, true );
			if ( (string) $clean !== (string) $old && ! ( '' === (string) $old && ( false === $clean || '' === $clean ) ) ) {
				if ( '' === $clean || false === $clean ) {
					delete_post_meta( $id, $key );
				} else {
					update_post_meta( $id, $key, $clean );
				}
				goede_hosting_seo_set_source( $id, $key, '' );
				$any = true;
			}
		}
		if ( $any ) {
			++$changed;
		}
	}
	/* translators: %d: number of pages. */
	goede_hosting_seo_flash( 'overview', sprintf( _n( '%d pagina bijgewerkt.', '%d pagina\'s bijgewerkt.', $changed, 'goede-hosting' ), $changed ) );
	wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=goede-hosting-seo-overview' ) );
	exit;
	// phpcs:enable
}
add_action( 'admin_post_gh_seo_bulk', 'goede_hosting_seo_overview_save' );

/**
 * The page.
 */
function goede_hosting_seo_overview_page() {
	if ( ! current_user_can( goede_hosting_seo_capability() ) ) {
		return;
	}
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view parameters.
	$tab = sanitize_key( wp_unslash( $_GET['tab'] ?? 'overview' ) );
	echo '<div class="wrap"><h1>' . esc_html__( 'SEO-overzicht', 'goede-hosting' ) . '</h1>';
	goede_hosting_seo_flash_render( 'overview' );
	$base = admin_url( 'admin.php?page=goede-hosting-seo-overview' );
	$tabs = array(
		'overview' => __( 'Pagina\'s', 'goede-hosting' ),
		'import'   => __( 'Importeren uit Yoast of Rank Math', 'goede-hosting' ),
	);
	if ( function_exists( 'goede_hosting_seo_changes_allowed' ) && goede_hosting_seo_changes_allowed() ) {
		$tabs['changes'] = __( 'Wijzigingen importeren', 'goede-hosting' );
	}
	$tab = isset( $tabs[ $tab ] ) ? $tab : 'overview';
	echo '<nav class="nav-tab-wrapper">';
	foreach ( $tabs as $key => $label ) {
		echo '<a class="nav-tab' . ( $key === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( 'overview' === $key ? $base : add_query_arg( 'tab', $key, $base ) ) . '">' . esc_html( $label ) . '</a>';
	}
	echo '</nav>';
	if ( 'import' === $tab || 'changes' === $tab ) {
		if ( 'import' === $tab ) {
			goede_hosting_seo_import_tab();
		} else {
			goede_hosting_seo_changes_tab();
		}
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
		'keyphrase'  => __( 'Automatisch zoekwoord', 'goede-hosting' ),
		'desc'       => __( 'Automatische beschrijving', 'goede-hosting' ),
		'title_long' => __( 'Titel te lang', 'goede-hosting' ),
		'desc_long'  => __( 'Beschrijving te lang', 'goede-hosting' ),
		'thin'       => __( 'Weinig tekst', 'goede-hosting' ),
		'alt'        => __( 'Afbeeldingen zonder alt', 'goede-hosting' ),
		'orphan'     => __( 'Geen links hierheen', 'goede-hosting' ),
		'broken'     => __( 'Kapotte links', 'goede-hosting' ),
		'dup_title'  => __( 'Zelfde titel', 'goede-hosting' ),
		'dup_desc'   => __( 'Zelfde beschrijving', 'goede-hosting' ),
		'noindex'    => __( 'Niet in zoekmachines', 'goede-hosting' ),
	);
	$counts   = array_fill_keys( array_keys( $labels ), 0 );
	$rows     = array();
	// Duplicate titles and descriptions among the published pages that are indexed.
	$seen = array(
		'title' => array(),
		'desc'  => array(),
	);
	foreach ( $posts as $post ) {
		if ( 'publish' !== $post->post_status ) {
			continue;
		}
		$shown = goede_hosting_seo_post_values( $post );
		if ( $shown['noindex'] ) {
			continue;
		}
		$seen['title'][ mb_strtolower( $shown['title'] ) ][] = $post->ID;
		if ( '' !== $shown['description'] ) {
			$seen['desc'][ mb_strtolower( $shown['description'] ) ][] = $post->ID;
		}
	}
	$dups = array();
	foreach ( $seen as $what => $groups ) {
		foreach ( $groups as $ids ) {
			if ( count( $ids ) > 1 ) {
				foreach ( $ids as $id ) {
					$others = array_map( fn( $other ) => get_the_title( $other ), array_diff( $ids, array( $id ) ) );
					/* translators: %s: other page titles. */
					$dups[ $id ][ 'title' === $what ? 'dup_title' : 'dup_desc' ] = sprintf( 'title' === $what ? __( 'Zelfde titel als: %s', 'goede-hosting' ) : __( 'Zelfde beschrijving als: %s', 'goede-hosting' ), implode( ', ', $others ) );
				}
			}
		}
	}
	foreach ( $posts as $post ) {
		$issues = goede_hosting_seo_post_issues( $post, $incoming ) + ( $dups[ $post->ID ] ?? array() );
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
	$advanced = goede_hosting_seo_can_advanced();
	$total    = count( $rows );
	$rows     = array_slice( $rows, ( $paged - 1 ) * $per_page, $per_page );
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="gh_seo_bulk">';
	wp_nonce_field( 'gh_seo_bulk' );
	// Column with Search Console numbers when that sub-module is on and has data.
	$gsc = function_exists( 'goede_hosting_gsc_data' ) && null !== goede_hosting_gsc_data();
	echo '<table class="widefat striped gh-seo-overview"><thead><tr><th style="width:18%">' . esc_html__( 'Pagina', 'goede-hosting' ) . '</th><th style="width:22%">' . esc_html__( 'SEO-titel', 'goede-hosting' ) . '</th><th>' . esc_html__( 'Metabeschrijving', 'goede-hosting' ) . '</th><th style="width:14%">' . esc_html__( 'Zoekwoord', 'goede-hosting' ) . '</th><th style="width:5%">' . esc_html__( 'Noindex', 'goede-hosting' ) . '</th>' . ( $gsc ? '<th style="width:11%">' . esc_html__( 'Google (28 dagen)', 'goede-hosting' ) . '</th>' : '' ) . '<th style="width:15%">' . esc_html__( 'Aandacht', 'goede-hosting' ) . '</th></tr></thead><tbody>';
	if ( ! $rows ) {
		echo '<tr><td colspan="' . ( $gsc ? 7 : 6 ) . '">' . esc_html__( 'Geen pagina\'s gevonden.', 'goede-hosting' ) . '</td></tr>';
	}
	foreach ( $rows as $item ) {
		list( $post, $issues ) = $item;
		$shown                 = goede_hosting_seo_post_values( $post );
		$values                = array( 'samenvatting' => goede_hosting_seo_post_auto( $post ) );
		$auto                  = $shown['auto_title'];
		$kp                    = (string) strtok( (string) get_post_meta( $post->ID, '_gh_seo_keyphrase', true ), "\n" );
		$kp_auto               = goede_hosting_seo_auto_keyphrase( $post );
		$status                = 'publish' !== $post->post_status ? ' <span class="post-state">— ' . esc_html( get_post_status_object( $post->post_status )->label ?? $post->post_status ) . '</span>' : '';
		$badges                = '';
		foreach ( $issues as $key => $label ) {
			// Grey: fine as it is (automatic) or a choice; orange: worth a look.
			$badges .= '<span style="display:inline-block;margin:0 4px 4px 0;padding:1px 6px;border-radius:9px;font-size:11px;background:' . ( in_array( $key, array( 'desc', 'keyphrase', 'noindex' ), true ) ? '#f0f0f1' : '#fcf0e3' ) . '">' . esc_html( $label ) . '</span>';
		}
		$name = 'rows[' . (int) $post->ID . ']';
		printf(
			'<tr><td><strong><a href="%1$s">%2$s</a></strong>%3$s<br><span class="description">%4$s</span> · <a href="%5$s" target="_blank" rel="noopener">%6$s</a></td><td><input type="text" class="widefat" name="%7$s[title]" value="%8$s" placeholder="%9$s" maxlength="200">%16$s</td><td><textarea class="widefat" rows="2" name="%7$s[desc]" placeholder="%10$s" maxlength="400">%11$s</textarea>%17$s</td><td><input type="text" class="widefat" name="%7$s[keyphrase]" value="%12$s" placeholder="%19$s" maxlength="80">%18$s</td><td><input type="checkbox" name="%7$s[noindex]" value="1" aria-label="%13$s"%14$s></td>%20$s<td>%15$s</td></tr>',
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
			checked( (bool) get_post_meta( $post->ID, '_gh_seo_noindex', true ), true, false ) . ( $advanced ? '' : ' disabled' ),
			'' !== $badges ? $badges : '<span style="color:#00a32a">' . esc_html__( 'In orde', 'goede-hosting' ) . '</span>', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			goede_hosting_seo_field_badge( $post->ID, '_gh_seo_title' ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the function.
			goede_hosting_seo_field_badge( $post->ID, '_gh_seo_desc' ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the function.
			goede_hosting_seo_field_badge( $post->ID, '_gh_seo_keyphrase' ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the function.
			esc_attr( $kp_auto ),
			$gsc ? '<td>' . goede_hosting_gsc_overview_cell( $post ) . '</td>' : '' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the function.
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

/**
 * Small label under a field: where its value comes from.
 *
 * @param int    $post_id Post ID.
 * @param string $key     Meta key.
 * @return string HTML.
 */
function goede_hosting_seo_field_badge( $post_id, $key ) {
	$value  = trim( (string) get_post_meta( $post_id, $key, true ) );
	$source = goede_hosting_seo_sources( $post_id )[ $key ] ?? '';
	if ( '' === $value ) {
		list( $text, $color ) = array( __( 'Automatisch', 'goede-hosting' ), '#50575e' );
	} elseif ( 0 === strpos( $source, 'import:' ) ) {
		/* translators: %s: Yoast SEO or Rank Math. */
		list( $text, $color ) = array( sprintf( __( 'Geïmporteerd (%s)', 'goede-hosting' ), 'import:yoast' === $source ? 'Yoast' : 'Rank Math' ), '#6b3fa0' );
	} elseif ( 'pakket' === $source ) {
		list( $text, $color ) = array( __( 'Uit inhoudspakket', 'goede-hosting' ), '#6b3fa0' );
	} elseif ( 'wijzigingen' === $source ) {
		list( $text, $color ) = array( __( 'Uit SEO-wijzigingen', 'goede-hosting' ), '#6b3fa0' );
	} elseif ( 0 === strpos( $source, 'auto:' ) ) {
		list( $text, $color ) = array( __( 'Automatische tekst overgenomen', 'goede-hosting' ), '#50575e' );
	} else {
		list( $text, $color ) = array( __( 'Zelf ingevuld', 'goede-hosting' ), '#135e96' );
	}
	return '<span style="display:block;margin-top:2px;font-size:11px;color:' . esc_attr( $color ) . '">' . esc_html( $text ) . '</span>';
}
