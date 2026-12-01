<?php
/**
 * Importer, the other way round: exports the site's current content as a content
 * package (the format the importer reads), so a developer or an AI assistant can
 * start from what is live (including edits made in WordPress) before changing it.
 *
 * The zip holds manifest.json, pages/<key>.html and media/<file>:
 *  - every published page: block markup, title, slug, parent, order, front page,
 *    SEO fields, plus (extra, ignored by the importer) its ID, the sha1 of its
 *    content and whether it was changed by hand since the last import;
 *  - the images those pages use (jpg, png, webp, svg), with alt text and title;
 *    in the markup their URL and ID become {{media:file}} / {{media-id:file}}, so
 *    the package can be imported again (on this site they are matched by sha1);
 *  - the company details, the SEO settings (without verification codes, keys,
 *    images: the same as the SEO export) and the forms (fields, button,
 *    confirmation; never recipients, notifications, webhooks or submissions).
 *
 * Administrators only (as the importer). Nothing is written except one meta key
 * on exported images (_goedehosting_import_hash, if missing), so that importing
 * the export again finds them instead of uploading them a second time.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-goede-hosting-export-media.php';

/**
 * Builds the export zip in a temp file.
 *
 * @return string|WP_Error Path of the zip (the caller deletes it).
 */
function goede_hosting_export_build() {
	if ( ! class_exists( 'ZipArchive' ) ) {
		return new WP_Error( 'goedehosting_export_zip', __( 'De PHP-extensie ZipArchive (zip) ontbreekt op deze server.', 'goede-hosting' ) );
	}
	$data = goede_hosting_export_collect();
	$file = wp_tempnam( 'goedehosting-export.zip' );
	$zip  = new ZipArchive();
	if ( ! $file || true !== $zip->open( $file, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
		return new WP_Error( 'goedehosting_export_zip', __( 'Het exportbestand kon niet worden aangemaakt.', 'goede-hosting' ) );
	}
	$zip->addFromString( 'manifest.json', (string) wp_json_encode( $data['manifest'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n" );
	foreach ( $data['pages'] as $name => $content ) {
		$zip->addFromString( 'pages/' . $name, $content );
	}
	foreach ( $data['media'] as $name => $path ) {
		$zip->addFile( $path, 'media/' . $name );
	}
	$zip->close();
	return $file;
}

/**
 * Collects everything for the export.
 *
 * @return array{manifest: array, pages: array<string, string>, media: array<string, string>}
 */
function goede_hosting_export_collect() {
	$posts = get_posts(
		array(
			'post_type'      => 'page',
			'post_status'    => 'publish',
			'posts_per_page' => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- a package holds at most 200 pages (the importer's limit).
			'orderby'        => array(
				'menu_order' => 'ASC',
				'ID'         => 'ASC',
			),
			'no_found_rows'  => true,
		)
	);
	$keys  = goede_hosting_export_page_keys( $posts );
	$front = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
	$media = new Goede_Hosting_Export_Media();
	$pages = array();
	$files = array();
	foreach ( $posts as $post ) {
		$key     = $keys[ $post->ID ];
		$content = $media->tokenise( $post->post_content );
		$stored  = (string) get_post_meta( $post->ID, '_goedehosting_import_hash', true );
		$item    = array(
			'key'        => $key,
			'title'      => wp_specialchars_decode( $post->post_title, ENT_QUOTES ),
			'slug'       => $post->post_name,
			'parent'     => $post->post_parent && isset( $keys[ $post->post_parent ] ) ? $keys[ $post->post_parent ] : '',
			'menu_order' => (int) $post->menu_order,
			'file'       => 'pages/' . $key . '.html',
		);
		if ( $front === $post->ID ) {
			$item['front_page'] = true;
		}
		$seo = goede_hosting_export_page_seo( $post->ID );
		if ( $seo ) {
			$item['seo'] = $seo;
		}
		// Extra (the importer ignores these): to see what changed on the site.
		$item['export']          = array(
			'id'       => $post->ID,
			'modified' => $post->post_modified_gmt,
			'sha1'     => sha1( $post->post_content ),
			'status'   => '' === $stored ? 'never_imported' : ( hash_equals( $stored, sha1( $post->post_content ) ) ? 'as_imported' : 'changed_by_hand' ),
		);
		$pages[]                 = $item;
		$files[ $key . '.html' ] = $content;
	}

	$manifest = array(
		'format'    => 1,
		'generated' => gmdate( 'Y-m-d' ),
		'export'    => array(
			'site'    => home_url( '/' ),
			'date'    => gmdate( 'c' ),
			'plugin'  => GOEDE_HOSTING_VERSION,
			'theme'   => get_stylesheet(),
			'note'    => __( 'Export van de huidige inhoud. Opnieuw te importeren als inhoudspakket.', 'goede-hosting' ),
			'skipped' => $media->skipped(),
		),
		'media'     => $media->manifest(),
		'pages'     => $pages,
	);
	if ( function_exists( 'goede_hosting_company' ) ) {
		$manifest['company'] = goede_hosting_company();
	}
	if ( function_exists( 'goede_hosting_seo_settings_export_data' ) ) {
		$manifest['seo'] = goede_hosting_seo_settings_export_data();
	}
	$forms = goede_hosting_export_forms();
	if ( $forms ) {
		$manifest['forms'] = $forms;
	}
	return array(
		'manifest' => $manifest,
		'pages'    => $files,
		'media'    => $media->files(),
	);
}

/**
 * A package key per page: the key of its last import, else made from its path.
 *
 * @param WP_Post[] $posts Pages.
 * @return array<int, string> ID => key.
 */
function goede_hosting_export_page_keys( $posts ) {
	$keys = array();
	$used = array();
	foreach ( $posts as $post ) {
		$key = sanitize_key( (string) get_post_meta( $post->ID, '_goedehosting_import_key', true ) );
		if ( '' === $key || isset( $used[ $key ] ) ) {
			$path = trim( (string) get_page_uri( $post ), '/' );
			$key  = sanitize_key( str_replace( '/', '-', '' !== $path ? $path : 'pagina-' . $post->ID ) );
		}
		$key  = substr( ltrim( $key, '-_' ), 0, 90 );
		$key  = '' !== $key ? $key : 'pagina-' . $post->ID;
		$base = $key;
		for ( $i = 2; isset( $used[ $key ] ); $i++ ) {
			$key = $base . '-' . $i;
		}
		$used[ $key ]      = true;
		$keys[ $post->ID ] = $key;
	}
	return $keys;
}

/**
 * The SEO fields of a page, in the names the importer reads.
 *
 * @param int $post_id Page ID.
 * @return array<string, string>
 */
function goede_hosting_export_page_seo( $post_id ) {
	$out = array();
	foreach ( array(
		'title'          => '_gh_seo_title',
		'description'    => '_gh_seo_desc',
		'keyphrases'     => '_gh_seo_keyphrase',
		'og_title'       => '_gh_seo_og_title',
		'og_description' => '_gh_seo_og_desc',
	) as $name => $meta ) {
		$value = (string) get_post_meta( $post_id, $meta, true );
		if ( '' !== $value ) {
			$out[ $name ] = $value;
		}
	}
	return $out;
}

/**
 * The forms (module "contact-form") in the package format: fields, button, confirmation.
 * Where the data goes (recipient, notifications, webhook, redirect) stays out.
 *
 * @return array[]
 */
function goede_hosting_export_forms() {
	if ( ! defined( 'GOEDE_HOSTING_FORMULIER' ) ) {
		return array();
	}
	$out  = array();
	$used = array();
	foreach ( get_posts(
		array(
			'post_type'      => GOEDE_HOSTING_FORMULIER,
			'post_status'    => 'publish',
			'posts_per_page' => 20,
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'no_found_rows'  => true,
		)
	) as $post ) {
		$fields = array();
		$other  = 0;
		foreach ( parse_blocks( $post->post_content ) as $block ) {
			if ( 'goede-hosting/veld' !== $block['blockName'] ) {
				$other += null !== $block['blockName'] ? 1 : 0;
				continue;
			}
			$a     = $block['attrs'];
			$field = array( 'label' => isset( $a['label'] ) ? (string) $a['label'] : '' );
			foreach ( array( 'type', 'key', 'placeholder', 'help', 'options', 'default', 'width' ) as $name ) {
				if ( isset( $a[ $name ] ) && is_scalar( $a[ $name ] ) && '' !== (string) $a[ $name ] ) {
					$field[ $name ] = (string) $a[ $name ];
				}
			}
			foreach ( array( 'required', 'summary' ) as $name ) {
				if ( ! empty( $a[ $name ] ) ) {
					$field[ $name ] = true;
				}
			}
			$fields[] = $field;
		}
		if ( ! $fields ) {
			continue;
		}
		$key          = sanitize_key( (string) get_post_meta( $post->ID, '_goedehosting_import_key', true ) );
		$key          = '' !== $key && ! isset( $used[ $key ] ) ? $key : sanitize_key( $post->post_name . '-' . $post->ID );
		$used[ $key ] = true;
		$form         = array(
			'key'     => $key,
			'slug'    => $post->post_name,
			'title'   => wp_specialchars_decode( $post->post_title, ENT_QUOTES ),
			'button'  => (string) get_post_meta( $post->ID, 'gh_form_button', true ),
			'success' => (string) get_post_meta( $post->ID, 'gh_form_success', true ),
			'fields'  => $fields,
		);
		if ( $other ) {
			// Conditions and steps ("Volgende stap") are not part of the package format.
			$form['export'] = array( 'other_blocks' => $other );
		}
		$out[] = $form;
	}
	return $out;
}

/**
 * Admin action: downloads the export.
 */
function goede_hosting_export_download() {
	if ( ! goede_hosting_importer_allowed() ) {
		wp_die( esc_html__( 'Je hebt geen toestemming om inhoud te exporteren.', 'goede-hosting' ), 403 );
	}
	check_admin_referer( 'goedehosting_export' );
	$file = goede_hosting_export_build();
	if ( is_wp_error( $file ) ) {
		wp_die( esc_html( $file->get_error_message() ) );
	}
	$host = sanitize_file_name( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	nocache_headers();
	header( 'Content-Type: application/zip' );
	header( 'Content-Disposition: attachment; filename="' . $host . '-inhoud-export-' . gmdate( 'Y-m-d' ) . '.zip"' );
	header( 'Content-Length: ' . filesize( $file ) );
	readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming the zip we just made.
	wp_delete_file( $file );
	exit;
}
add_action( 'admin_post_goedehosting_export', 'goede_hosting_export_download' );

/**
 * The export box on the importer page.
 */
function goede_hosting_export_render() {
	echo '<hr><h2>' . esc_html__( 'Inhoud exporteren', 'goede-hosting' ) . '</h2>';
	echo '<p>' . esc_html__( 'Download de huidige inhoud van de site als inhoudspakket: alle gepubliceerde pagina\'s (ook wat in WordPress is aangepast), de afbeeldingen daarop, de bedrijfsgegevens, de SEO-instellingen en de formulieren. Doe dit voordat je de inhoud buiten WordPress laat aanpassen, zodat je vanaf de actuele versie werkt.', 'goede-hosting' ) . '</p>';
	echo '<p class="description">' . esc_html__( 'Zonder inzendingen, wachtwoorden, verificatiecodes en de ontvangers of webhooks van formulieren.', 'goede-hosting' ) . '</p>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'goedehosting_export' );
	echo '<input type="hidden" name="action" value="goedehosting_export">';
	submit_button( __( 'Inhoud exporteren', 'goede-hosting' ), 'secondary', 'submit', false );
	echo '</form>';
}
