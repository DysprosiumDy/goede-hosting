<?php
/**
 * SEO module: importing an SEO change file ("SEO-wijzigingen importeren").
 *
 * The analysis tools (goede-hosting-tools, `seo.py changes`) write the changes the
 * owner decided on into a JSON file; its format is described in
 * goede-hosting-tools/docs/seo-changes.md. Every change says what it expects to
 * find on the site ("old"), so nothing is overwritten blindly:
 *  - ready    the site still has the old value: applied when ticked (the default);
 *  - done     the site already has the new value;
 *  - conflict changed since the analysis: applied only when ticked on purpose;
 *  - blocked  cannot be applied (not found, text not exactly once, address taken);
 *  - task     work done by hand, listed so the list is complete.
 * Every applied change is logged with its previous value, so an import can be
 * undone (goede_hosting_seo_changes_undo()).
 *
 * This file holds the logic; changes-admin.php the screen (administrators only).
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/** Option with the log of applied imports (newest first, not autoloaded). */
const GOEDE_HOSTING_SEO_CHANGES_LOG = 'goede_hosting_seo_changes_log';

/** Imports kept in the log. */
const GOEDE_HOSTING_SEO_CHANGES_KEEP = 20;

/**
 * The change types with their label.
 *
 * @return array<string, string>
 */
function goede_hosting_seo_changes_types() {
	return array(
		'seo_title'       => __( 'SEO-titel', 'goede-hosting' ),
		'seo_description' => __( 'Metabeschrijving', 'goede-hosting' ),
		'noindex'         => __( 'Niet in Google (noindex)', 'goede-hosting' ),
		'alt'             => __( 'Alt-tekst', 'goede-hosting' ),
		'redirect'        => __( 'Doorverwijzing', 'goede-hosting' ),
		'replace'         => __( 'Tekst in pagina', 'goede-hosting' ),
		'content'         => __( 'Pagina-inhoud', 'goede-hosting' ),
		'new_page'        => __( 'Nieuwe pagina', 'goede-hosting' ),
		'task'            => __( 'Taak (met de hand)', 'goede-hosting' ),
	);
}

/**
 * Post meta key of a field change type.
 *
 * @param string $type Change type.
 * @return string '' when the type is not a field.
 */
function goede_hosting_seo_changes_meta_key( $type ) {
	$keys = array(
		'seo_title'       => '_gh_seo_title',
		'seo_description' => '_gh_seo_desc',
		'noindex'         => '_gh_seo_noindex',
	);
	return $keys[ $type ] ?? '';
}

/**
 * A path on the site, from a path or a full URL: always starts with "/", relative to the site (a site in a
 * subfolder: the folder is left out of a full URL), without query unless asked.
 *
 * @param string $path       Path or URL.
 * @param bool   $keep_query Keep "?…" (redirects).
 * @return string '' when empty.
 */
function goede_hosting_seo_changes_path( $path, $keep_query = false ) {
	$path = trim( (string) $path );
	if ( '' === $path ) {
		return '';
	}
	if ( preg_match( '#^https?://#i', $path ) ) {
		$query = (string) wp_parse_url( $path, PHP_URL_QUERY );
		$path  = (string) wp_parse_url( $path, PHP_URL_PATH ) . ( '' !== $query ? '?' . $query : '' );
		$base  = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		if ( '' !== $base && ( $path === $base || 0 === strpos( $path, $base . '/' ) || 0 === strpos( $path, $base . '?' ) ) ) {
			$path = substr( $path, strlen( $base ) );
		}
	}
	$path = (string) preg_replace( $keep_query ? '/#.*$/' : '/[?#].*$/', '', $path );
	return '/' . ltrim( $path, '/' );
}

/**
 * The redirect codes a change file may use.
 *
 * @return int[]
 */
function goede_hosting_seo_changes_redirect_codes() {
	return function_exists( 'goede_hosting_redirect_codes' ) ? array_keys( goede_hosting_redirect_codes() ) : array( 301, 302, 307, 410 );
}

/**
 * Reads a change file.
 *
 * @param string $json File contents.
 * @return array|WP_Error The file: site, title, analysis, created, media (file => sha1),
 *                        changes (each normalised, with "error" when it is not valid).
 */
function goede_hosting_seo_changes_parse( $json ) {
	$data = json_decode( (string) $json, true );
	if ( ! is_array( $data ) || 'goede-hosting-seo-changes' !== ( $data['format'] ?? '' ) ) {
		return new WP_Error( 'format', __( 'Dit is geen bestand met SEO-wijzigingen.', 'goede-hosting' ) );
	}
	if ( 1 !== (int) ( $data['version'] ?? 0 ) ) {
		return new WP_Error( 'version', __( 'Deze versie van het wijzigingenbestand kent de plugin nog niet. Werk de plugin bij.', 'goede-hosting' ) );
	}
	if ( empty( $data['changes'] ) || ! is_array( $data['changes'] ) ) {
		return new WP_Error( 'empty', __( 'Het bestand bevat geen wijzigingen.', 'goede-hosting' ) );
	}
	$media = array();
	foreach ( (array) ( $data['media'] ?? array() ) as $file => $hash ) {
		if ( is_string( $file ) && is_string( $hash ) && preg_match( '/^[a-f0-9]{40}$/', $hash ) ) {
			$media[ $file ] = $hash;
		}
	}
	$file = array(
		'site'     => is_string( $data['site'] ?? null ) ? $data['site'] : '',
		'title'    => is_string( $data['title'] ?? null ) ? $data['title'] : __( 'SEO-wijzigingen', 'goede-hosting' ),
		'analysis' => is_string( $data['analysis'] ?? null ) ? $data['analysis'] : '',
		'created'  => is_string( $data['created'] ?? null ) ? $data['created'] : '',
		'media'    => $media,
		'changes'  => array(),
	);
	$seen = array();
	foreach ( array_values( $data['changes'] ) as $i => $raw ) {
		$change = goede_hosting_seo_changes_normalise( is_array( $raw ) ? $raw : array(), $i );
		if ( isset( $seen[ $change['id'] ] ) ) {
			$change['error'] = __( 'Deze id komt twee keer voor in het bestand.', 'goede-hosting' );
		}
		$seen[ $change['id'] ] = true;
		$file['changes'][]     = $change;
	}
	return $file;
}

/**
 * One change from the file, normalised; "error" says why it is not valid.
 *
 * @param array $raw   Change from the file.
 * @param int   $index Position in the file (for a missing id).
 * @return array
 */
function goede_hosting_seo_changes_normalise( $raw, $index ) {
	$str    = function ( $key ) use ( $raw ) {
		return isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ? (string) $raw[ $key ] : '';
	};
	$type   = $str( 'type' );
	$change = array(
		'id'   => '' !== $str( 'id' ) ? mb_substr( $str( 'id' ), 0, 80 ) : 'wijziging-' . ( $index + 1 ),
		'type' => $type,
		'plan' => mb_substr( $str( 'plan' ), 0, 80 ),
		'note' => $str( 'note' ),
	);
	$types  = goede_hosting_seo_changes_types();
	if ( ! isset( $types[ $type ] ) ) {
		/* translators: %s: the type as written in the file. */
		$change['error'] = sprintf( __( 'Onbekend soort wijziging: "%s".', 'goede-hosting' ), $type );
		return $change;
	}
	$need = function ( $keys ) use ( $raw, &$change ) {
		foreach ( $keys as $key ) {
			if ( ! isset( $raw[ $key ] ) || ( is_string( $raw[ $key ] ) && '' === trim( $raw[ $key ] ) && 'new' !== $key ) ) {
				/* translators: %s: name of a field in the file. */
				$change['error'] = sprintf( __( 'Het veld "%s" ontbreekt.', 'goede-hosting' ), $key );
				return false;
			}
		}
		return true;
	};
	switch ( $type ) {
		case 'seo_title':
		case 'seo_description':
		case 'noindex':
			if ( $need( array( 'page', 'new' ) ) ) {
				$bool              = 'noindex' === $type;
				$change['page']    = goede_hosting_seo_changes_path( $str( 'page' ) );
				$change['new']     = $bool ? ! empty( $raw['new'] ) : trim( $str( 'new' ) );
				$change['has_old'] = array_key_exists( 'old', $raw );
				$change['old']     = $bool ? ! empty( $raw['old'] ) : trim( $str( 'old' ) );
			}
			break;
		case 'alt':
			if ( $need( array( 'image', 'new' ) ) ) {
				$change['image']   = goede_hosting_seo_changes_path( $str( 'image' ) );
				$change['new']     = trim( $str( 'new' ) );
				$change['has_old'] = array_key_exists( 'old', $raw );
				$change['old']     = trim( $str( 'old' ) );
				if ( '' === $change['new'] ) {
					// A draft lists images without alt text with "new" still empty: never clear an alt text.
					$change['error'] = __( 'De alt-tekst is nog niet ingevuld.', 'goede-hosting' );
				}
			}
			break;
		case 'redirect':
			$code = (int) ( $raw['code'] ?? 301 );
			if ( $need( 410 === $code ? array( 'from' ) : array( 'from', 'to' ) ) ) {
				$from           = goede_hosting_seo_changes_path( $str( 'from' ), true );
				$change['from'] = function_exists( 'goede_hosting_redirect_normalize' ) ? goede_hosting_redirect_normalize( $from ) : $from;
				$to             = trim( $str( 'to' ) );
				$external       = preg_match( '#^https?://#i', $to ) && goede_hosting_seo_changes_host( $to ) !== goede_hosting_seo_changes_host( home_url() );
				$change['to']   = 410 === $code ? '' : ( $external ? $to : goede_hosting_seo_changes_path( $to, true ) );
				$change['code'] = $code;
				// The old target ('' = no redirect yet), in the form the site stores it.
				$change['has_old'] = array_key_exists( 'old', $raw );
				$change['old']     = trim( $str( 'old' ) );
				if ( ! in_array( $code, goede_hosting_seo_changes_redirect_codes(), true ) ) {
					/* translators: %d: the code in the file. */
					$change['error'] = sprintf( __( 'Onbekende code voor een doorverwijzing: %d.', 'goede-hosting' ), $code );
				} elseif ( '/' === $change['from'] ) {
					$change['error'] = __( 'De voorpagina kan niet worden doorverwezen.', 'goede-hosting' );
				}
			}
			break;
		case 'replace':
			if ( $need( array( 'page', 'old', 'new' ) ) ) {
				$change['page'] = goede_hosting_seo_changes_path( $str( 'page' ) );
				$change['old']  = $str( 'old' );
				$change['new']  = $str( 'new' );
				if ( $change['old'] === $change['new'] ) {
					$change['error'] = __( 'Oude en nieuwe tekst zijn hetzelfde.', 'goede-hosting' );
				}
			}
			break;
		case 'content':
			if ( $need( array( 'page', 'old_sha1', 'new' ) ) ) {
				$change['page']     = goede_hosting_seo_changes_path( $str( 'page' ) );
				$change['old_sha1'] = strtolower( $str( 'old_sha1' ) );
				$change['new']      = $str( 'new' );
				if ( ! preg_match( '/^[a-f0-9]{40}$/', $change['old_sha1'] ) ) {
					$change['error'] = __( 'old_sha1 is geen sha1.', 'goede-hosting' );
				} elseif ( '' === trim( $change['new'] ) ) {
					$change['error'] = __( 'De nieuwe inhoud is leeg.', 'goede-hosting' );
				}
			}
			break;
		case 'new_page':
			if ( $need( array( 'path', 'title', 'content' ) ) ) {
				$change['path']    = trailingslashit( goede_hosting_seo_changes_path( $str( 'path' ) ) );
				$change['title']   = trim( $str( 'title' ) );
				$change['content'] = $str( 'content' );
				// Not 'status': that key holds the check's status (ready, done …).
				$change['post_status'] = 'publish' === $str( 'status' ) ? 'publish' : 'draft';
				$change['menu_order']  = (int) ( $raw['menu_order'] ?? 0 );
				$seo                   = is_array( $raw['seo'] ?? null ) ? $raw['seo'] : array();
				$change['seo']         = array(
					'title'       => is_scalar( $seo['title'] ?? null ) ? trim( (string) $seo['title'] ) : '',
					'description' => is_scalar( $seo['description'] ?? null ) ? trim( (string) $seo['description'] ) : '',
				);
				if ( '/' === $change['path'] ) {
					$change['error'] = __( 'Een nieuwe pagina heeft een eigen adres nodig.', 'goede-hosting' );
				}
			}
			break;
		case 'task':
			$change['title'] = '' !== $str( 'title' ) ? $str( 'title' ) : __( 'Taak', 'goede-hosting' );
			$change['text']  = $str( 'text' );
			$change['who']   = $str( 'who' );
			break;
	}
	return $change;
}

/**
 * Status of a field change: the field now, the value the change expects, the new value.
 *
 * @param mixed $current Current value (string or bool).
 * @param array $change  Change with old, has_old and new.
 * @return string ready|done|conflict
 */
function goede_hosting_seo_changes_field_status( $current, $change ) {
	$bool     = is_bool( $change['new'] );
	$current  = $bool ? (bool) $current : trim( (string) $current );
	$expected = ! empty( $change['has_old'] ) ? $change['old'] : ( $bool ? false : '' );
	if ( $current === $change['new'] ) {
		return 'done';
	}
	return $current === $expected ? 'ready' : 'conflict';
}

/**
 * The block names of block markup, in order (opening comments only).
 *
 * @param string $content Block markup.
 * @return string[]
 */
function goede_hosting_seo_changes_block_names( $content ) {
	preg_match_all( '#<!--\s+wp:([a-z0-9-]+(?:/[a-z0-9-]+)?)[\s{/]#', (string) $content, $m );
	return $m[1];
}

/**
 * Status of a text replacement in a page's markup.
 *
 * @param string $content Current markup.
 * @param string $search      Text to replace.
 * @param string $replacement Replacement.
 * @return array{0: string, 1: string} Status (ready|done|blocked) and why.
 */
function goede_hosting_seo_changes_replace_status( $content, $search, $replacement ) {
	$content = (string) $content;
	// Done: the new text is there and the old one no longer occurs outside it.
	if ( '' !== $replacement && false !== strpos( $content, $replacement ) && 0 === substr_count( str_replace( $replacement, '', $content ), $search ) ) {
		return array( 'done', '' );
	}
	$count = substr_count( $content, $search );
	if ( 0 === $count ) {
		return array( 'blocked', __( 'De oude tekst staat niet (meer) in de pagina.', 'goede-hosting' ) );
	}
	if ( $count > 1 ) {
		/* translators: %d: how often the text occurs. */
		return array( 'blocked', sprintf( __( 'De oude tekst staat %d keer in de pagina; hij moet precies één keer voorkomen.', 'goede-hosting' ), $count ) );
	}
	$after = goede_hosting_seo_changes_replace( $content, $search, $replacement );
	if ( is_wp_error( $after ) ) {
		return array( 'blocked', $after->get_error_message() );
	}
	return array( 'ready', '' );
}

/**
 * Replaces a text that occurs exactly once, keeping the page's blocks.
 *
 * @param string $content Markup.
 * @param string $search      Text to replace.
 * @param string $replacement Replacement.
 * @return string|WP_Error
 */
function goede_hosting_seo_changes_replace( $content, $search, $replacement ) {
	$content = (string) $content;
	if ( '' === $search || 1 !== substr_count( $content, $search ) ) {
		return new WP_Error( 'count', __( 'De oude tekst moet precies één keer in de pagina staan.', 'goede-hosting' ) );
	}
	$pos   = strpos( $content, $search );
	$after = substr( $content, 0, $pos ) . $replacement . substr( $content, $pos + strlen( $search ) );
	if ( goede_hosting_seo_changes_block_names( $after ) !== goede_hosting_seo_changes_block_names( $content ) || substr_count( $after, '<!--' ) !== substr_count( $content, '<!--' ) ) {
		return new WP_Error( 'blocks', __( 'Deze vervanging zou de blokken van de pagina veranderen.', 'goede-hosting' ) );
	}
	if ( goede_hosting_seo_changes_bad_attributes( $after ) > goede_hosting_seo_changes_bad_attributes( $content ) ) {
		return new WP_Error( 'attributes', __( 'Deze vervanging zou de instellingen van een blok onleesbaar maken (ongeldige JSON).', 'goede-hosting' ) );
	}
	return $after;
}

/**
 * How many blocks in markup have attributes that are not valid JSON. WordPress
 * escapes "--" inside attributes, so the JSON of a block comment ends at its "-->".
 *
 * @param string $content Block markup.
 * @return int
 */
function goede_hosting_seo_changes_bad_attributes( $content ) {
	preg_match_all( '#<!--\s+wp:[a-z0-9-]+(?:/[a-z0-9-]+)?\s+(\{.*?\})\s+/?-->#s', (string) $content, $m );
	$bad = 0;
	foreach ( $m[1] as $json ) {
		if ( ! is_array( json_decode( $json, true ) ) ) {
			++$bad;
		}
	}
	return $bad;
}

/**
 * Replaces the media tokens of the content export: "{{media-id:x}}" (quoted, in
 * block attributes) becomes the bare number, {{media-id:x}} the number and
 * {{media:x}} the attachment URL.
 *
 * @param string $content Markup.
 * @param array  $map     file => array( id, url ).
 * @return string
 */
function goede_hosting_seo_changes_tokens( $content, $map ) {
	return (string) preg_replace_callback(
		'/"\{\{media-id:([^}"]+)\}\}"|\{\{media-id:([^}"]+)\}\}|\{\{media:([^}"]+)\}\}/',
		function ( $m ) use ( $map ) {
			$id_file = '' !== ( $m[1] ?? '' ) ? $m[1] : ( $m[2] ?? '' );
			if ( '' !== $id_file ) {
				return (string) ( isset( $map[ $id_file ] ) ? (int) $map[ $id_file ]['id'] : 0 );
			}
			$file = $m[3] ?? '';
			return isset( $map[ $file ] ) ? str_replace( array( '"', '\\', '<', '>' ), '', (string) $map[ $file ]['url'] ) : '';
		},
		(string) $content
	);
}

/**
 * The media tokens used in markup.
 *
 * @param string $content Markup.
 * @return string[] File names.
 */
function goede_hosting_seo_changes_token_files( $content ) {
	preg_match_all( '/\{\{media(?:-id)?:([^}"]+)\}\}/', (string) $content, $m );
	return array_values( array_unique( $m[1] ) );
}

/**
 * The original image path for an image URL path: without the ".webp" of a WebP
 * copy (module Afbeeldingen: "foto.jpg.webp"), a size suffix ("-300x200") or "-scaled".
 *
 * @param string $path Path of an image file.
 * @return string
 */
function goede_hosting_seo_changes_original_image( $path ) {
	$path = (string) preg_replace( '/(\.(?:jpe?g|png|gif))\.webp$/i', '$1', (string) $path );
	return (string) preg_replace( '/-(?:\d+x\d+|scaled)(\.[a-z0-9]+)$/i', '$1', $path );
}

/**
 * The paths an image may be stored under, most likely first: as given, the
 * original, and the original's "-scaled" version (uploads over 2560 px).
 *
 * @param string $path Path of an image file.
 * @return string[]
 */
function goede_hosting_seo_changes_image_paths( $path ) {
	$original = goede_hosting_seo_changes_original_image( $path );
	return array_values( array_unique( array( (string) $path, $original, (string) preg_replace( '/(\.[a-z0-9]+)$/i', '-scaled$1', $original ) ) ) );
}

/**
 * The host of a site address, lower case, without "www.".
 *
 * @param string $url Address.
 * @return string
 */
function goede_hosting_seo_changes_host( $url ) {
	$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
	return (string) preg_replace( '/^www\./', '', $host );
}

// -----------------------------------------------------------------------------
// Finding pages and images, and their current values (WordPress)
// -----------------------------------------------------------------------------

/**
 * The page or post at a path on this site.
 *
 * @param string $path Path ("/" = front page).
 * @return WP_Post|null
 */
function goede_hosting_seo_changes_find_post( $path ) {
	if ( '/' === $path ) {
		$id = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
	} else {
		$id = (int) url_to_postid( home_url( $path ) );
		if ( ! $id ) {
			$page = get_page_by_path( trim( $path, '/' ), OBJECT, array( 'page', 'post' ) );
			$id   = $page ? (int) $page->ID : 0;
		}
	}
	$post = $id ? get_post( $id ) : null;
	if ( ! $post || 'trash' === $post->post_status || ! in_array( $post->post_type, goede_hosting_seo_changes_post_types(), true ) ) {
		return null;
	}
	return $post;
}

/**
 * Post types a change file may change.
 *
 * @return string[]
 */
function goede_hosting_seo_changes_post_types() {
	return function_exists( 'goede_hosting_seo_post_types' ) ? goede_hosting_seo_post_types() : array( 'page', 'post' );
}

/**
 * The attachment ID of an image path (the original file or a size of it).
 *
 * @param string $path Path or URL of the image.
 * @return int 0 when not found.
 */
function goede_hosting_seo_changes_find_image( $path ) {
	foreach ( goede_hosting_seo_changes_image_paths( $path ) as $try ) {
		$id = (int) attachment_url_to_postid( home_url( $try ) );
		if ( $id ) {
			return $id;
		}
	}
	return 0;
}

/**
 * The images of the file's media list on this site, found by the sha1 the
 * content export stored on them.
 *
 * @param array $media file => sha1.
 * @return array file => array( id, url ); missing images are left out.
 */
function goede_hosting_seo_changes_media_map( $media ) {
	$map = array();
	foreach ( $media as $file => $hash ) {
		$ids = get_posts(
			array(
				'post_type'        => 'attachment',
				'post_status'      => 'any',
				'numberposts'      => 1,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
				'meta_key'         => '_goedehosting_import_hash', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'       => $hash, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		if ( $ids ) {
			$map[ $file ] = array(
				'id'  => (int) $ids[0],
				'url' => (string) wp_get_attachment_url( (int) $ids[0] ),
			);
		}
	}
	return $map;
}

/**
 * The current redirect for an address.
 *
 * @param string $from Path.
 * @return array|null Row (id, target, code, note) or null.
 */
function goede_hosting_seo_changes_redirect_row( $from ) {
	global $wpdb;
	$id = goede_hosting_redirect_find_source( goede_hosting_redirect_normalize( $from ) );
	if ( ! $id ) {
		return null;
	}
	$t   = goede_hosting_redirect_tables();
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, target, code, note FROM {$t['redirects']} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
	return $row ? array(
		'id'     => (int) $row['id'],
		'target' => (string) $row['target'],
		'code'   => (int) $row['code'],
		'note'   => (string) $row['note'],
	) : null;
}

/**
 * Checks every change against the site.
 *
 * @param array $file Parsed file.
 * @return array Changes, each with: status, reason, current (shown value), target
 *               (post ID, attachment ID or redirect source).
 */
function goede_hosting_seo_changes_check( $file ) {
	$map     = goede_hosting_seo_changes_media_map( $file['media'] );
	$planned = array();
	$out     = array();
	foreach ( $file['changes'] as $change ) {
		$change = array_merge(
			$change,
			array(
				'status'  => 'ready',
				'reason'  => '',
				'current' => '',
				'target'  => 0,
			)
		);
		if ( ! empty( $change['error'] ) ) {
			$change['status'] = 'blocked';
			$change['reason'] = $change['error'];
			$out[]            = $change;
			continue;
		}
		$change = goede_hosting_seo_changes_check_one( $change, $map, $planned );
		if ( 'new_page' === $change['type'] && in_array( $change['status'], array( 'ready', 'done' ), true ) ) {
			$planned[ $change['path'] ] = true;
		}
		$out[] = $change;
	}
	return $out;
}

/**
 * Checks one valid change.
 *
 * @param array $change  Change with the check fields.
 * @param array $map     Media map of the file.
 * @param array $planned Paths of new pages earlier in the file.
 * @return array
 */
function goede_hosting_seo_changes_check_one( $change, $map, $planned ) {
	$blocked = function ( $reason ) use ( &$change ) {
		$change['status'] = 'blocked';
		$change['reason'] = $reason;
		return $change;
	};
	switch ( $change['type'] ) {
		case 'task':
			$change['status'] = 'task';
			return $change;

		case 'seo_title':
		case 'seo_description':
		case 'noindex':
			$post = goede_hosting_seo_changes_find_post( $change['page'] );
			if ( ! $post ) {
				return $blocked( __( 'Pagina niet gevonden.', 'goede-hosting' ) );
			}
			$key               = goede_hosting_seo_changes_meta_key( $change['type'] );
			$value             = get_post_meta( $post->ID, $key, true );
			$change['target']  = $post->ID;
			$change['current'] = 'noindex' === $change['type'] ? (bool) $value : (string) $value;
			// Compared as the site would store it, so a value the sanitiser changes still counts as done.
			$clean            = 'noindex' === $change['type'] ? $change['new'] : (string) call_user_func( goede_hosting_seo_sanitizer( $key ), $change['new'] );
			$change['status'] = goede_hosting_seo_changes_field_status( $change['current'], array_merge( $change, array( 'new' => $clean ) ) );
			return $change;

		case 'alt':
			$id = goede_hosting_seo_changes_find_image( $change['image'] );
			if ( ! $id ) {
				return $blocked( __( 'Afbeelding niet gevonden in de mediabibliotheek.', 'goede-hosting' ) );
			}
			$change['target']  = $id;
			$change['current'] = (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
			$change['status']  = goede_hosting_seo_changes_field_status( $change['current'], array_merge( $change, array( 'new' => sanitize_text_field( $change['new'] ) ) ) );
			return $change;

		case 'redirect':
			if ( ! function_exists( 'goede_hosting_redirect_save' ) ) {
				return $blocked( __( 'De module Doorverwijzingen staat uit.', 'goede-hosting' ) );
			}
			$row               = goede_hosting_seo_changes_redirect_row( $change['from'] );
			$change['target']  = $change['from'];
			$change['current'] = $row ? $row['target'] : '';
			$status            = goede_hosting_seo_changes_field_status( $change['current'], array_merge( $change, array( 'new' => $change['to'] ) ) );
			$change['status']  = 'done' === $status && $row && (int) $row['code'] !== (int) $change['code'] ? 'ready' : $status;
			return $change;

		case 'replace':
		case 'content':
			$post = goede_hosting_seo_changes_find_post( $change['page'] );
			if ( ! $post ) {
				return $blocked( __( 'Pagina niet gevonden.', 'goede-hosting' ) );
			}
			$change['target'] = $post->ID;
			if ( 'replace' === $change['type'] ) {
				if ( goede_hosting_seo_changes_logged( $change, sha1( $post->post_content ) ) ) {
					$change['status'] = 'done'; // Also for a deletion (empty "new"), which leaves nothing to find.
					return $change;
				}
				list( $change['status'], $change['reason'] ) = goede_hosting_seo_changes_replace_status( $post->post_content, $change['old'], $change['new'] );
				return $change;
			}
			$missing = array_diff( goede_hosting_seo_changes_token_files( $change['new'] ), array_keys( $map ) );
			if ( $missing ) {
				/* translators: %s: file names. */
				return $blocked( sprintf( __( 'Afbeelding niet gevonden op deze site: %s.', 'goede-hosting' ), implode( ', ', $missing ) ) );
			}
			$new = goede_hosting_seo_changes_tokens( $change['new'], $map );
			if ( trim( $post->post_content ) === trim( $new ) || goede_hosting_seo_changes_logged( $change, sha1( $post->post_content ) ) ) {
				$change['status'] = 'done';
			} elseif ( ! hash_equals( $change['old_sha1'], sha1( $post->post_content ) ) ) {
				$change['status'] = 'conflict';
				$change['reason'] = __( 'De pagina is gewijzigd sinds de export waarop deze inhoud is gebaseerd. Toepassen overschrijft die wijzigingen (WordPress bewaart een revisie).', 'goede-hosting' );
			}
			return $change;

		case 'new_page':
			$missing = array_diff( goede_hosting_seo_changes_token_files( $change['content'] ), array_keys( $map ) );
			if ( $missing ) {
				/* translators: %s: file names. */
				return $blocked( sprintf( __( 'Afbeelding niet gevonden op deze site: %s.', 'goede-hosting' ), implode( ', ', $missing ) ) );
			}
			$existing = get_page_by_path( trim( $change['path'], '/' ), OBJECT, 'page' );
			if ( $existing && 'trash' !== $existing->post_status ) {
				$change['target'] = $existing->ID;
				if ( wp_specialchars_decode( $existing->post_title, ENT_QUOTES ) === $change['title'] ) {
					$change['status'] = 'done';
					return $change;
				}
				return $blocked( __( 'Op dit adres staat al een andere pagina.', 'goede-hosting' ) );
			}
			$parent = goede_hosting_seo_changes_parent_path( $change['path'] );
			if ( '/' !== $parent && ! isset( $planned[ $parent ] ) && ! get_page_by_path( trim( $parent, '/' ), OBJECT, 'page' ) ) {
				/* translators: %s: path of the parent page. */
				return $blocked( sprintf( __( 'De bovenliggende pagina %s bestaat niet.', 'goede-hosting' ), $parent ) );
			}
			return $change;
	}
	return $blocked( __( 'Onbekend soort wijziging.', 'goede-hosting' ) );
}

/**
 * The path of the parent of a page path ("/a/b/" => "/a/", "/a/" => "/").
 *
 * @param string $path Path with a trailing slash.
 * @return string
 */
function goede_hosting_seo_changes_parent_path( $path ) {
	$parts = array_filter( explode( '/', trim( (string) $path, '/' ) ), 'strlen' );
	array_pop( $parts );
	return $parts ? '/' . implode( '/', $parts ) . '/' : '/';
}

/**
 * Whether the log shows this change applied, with this result still in place.
 *
 * @param array  $change Change (id, type, target).
 * @param string $after  Value now (for content: its sha1).
 * @return bool
 */
function goede_hosting_seo_changes_logged( $change, $after ) {
	foreach ( goede_hosting_seo_changes_log() as $entry ) {
		foreach ( $entry['items'] as $item ) {
			if ( $item['id'] === $change['id'] && $item['type'] === $change['type'] && (string) $item['target'] === (string) $change['target'] && empty( $item['undone'] ) ) {
				return $item['after'] === $after;
			}
		}
	}
	return false;
}

// -----------------------------------------------------------------------------
// Applying and undoing (WordPress)
// -----------------------------------------------------------------------------

/**
 * The log of applied imports, newest first.
 *
 * @return array[] Each: id, date, user, title, site, items (id, type, label, target, before, after, undone).
 */
function goede_hosting_seo_changes_log() {
	$log = get_option( GOEDE_HOSTING_SEO_CHANGES_LOG, array() );
	return is_array( $log ) ? array_values( array_filter( $log, 'is_array' ) ) : array();
}

/**
 * Stores the log.
 *
 * @param array $log Log, newest first.
 */
function goede_hosting_seo_changes_save_log( $log ) {
	update_option( GOEDE_HOSTING_SEO_CHANGES_LOG, array_slice( array_values( $log ), 0, GOEDE_HOSTING_SEO_CHANGES_KEEP ), false );
}

/**
 * A short description of what a change is about (page, image or address).
 *
 * @param array $change Change.
 * @return string
 */
function goede_hosting_seo_changes_subject( $change ) {
	foreach ( array( 'page', 'image', 'from', 'path' ) as $key ) {
		if ( ! empty( $change[ $key ] ) ) {
			return (string) $change[ $key ];
		}
	}
	return (string) ( $change['title'] ?? '' );
}

/**
 * Applies the chosen changes, in file order, and logs them.
 *
 * Changes are checked again first: a ready change is applied when chosen, and so is a
 * conflict (it is only ticked on purpose); anything else is skipped. The log entry is
 * written after every applied change, so a run that stops halfway can still be undone.
 *
 * @param array    $file   Parsed file.
 * @param string[] $chosen IDs of the changes to apply.
 * @return array{applied: array, skipped: array, failed: array, log: string} Change IDs with why, and the log ID.
 */
function goede_hosting_seo_changes_apply( $file, $chosen ) {
	$map    = goede_hosting_seo_changes_media_map( $file['media'] );
	$result = array(
		'applied' => array(),
		'skipped' => array(),
		'failed'  => array(),
		'log'     => '',
	);
	$entry  = null;
	$seen   = array();
	foreach ( $file['changes'] as $change ) {
		if ( ! in_array( $change['id'], $chosen, true ) || isset( $seen[ $change['id'] ] ) ) {
			continue;
		}
		$seen[ $change['id'] ] = true;
		if ( ! empty( $change['error'] ) ) {
			$result['skipped'][ $change['id'] ] = $change['error'];
			continue;
		}
		// Checked again now: an earlier change in this run (a new parent page) may have changed things.
		$checked = goede_hosting_seo_changes_check_one(
			array_merge(
				$change,
				array(
					'status'  => 'ready',
					'reason'  => '',
					'current' => '',
					'target'  => 0,
				)
			),
			$map,
			array()
		);
		if ( ! in_array( $checked['status'], array( 'ready', 'conflict' ), true ) ) {
			$result['skipped'][ $change['id'] ] = '' !== $checked['reason'] ? $checked['reason'] : $checked['status'];
			continue;
		}
		$item = goede_hosting_seo_changes_apply_one( $checked, $map );
		if ( is_wp_error( $item ) ) {
			$result['failed'][ $change['id'] ] = $item->get_error_message();
			continue;
		}
		$result['applied'][] = $change['id'];
		$entry               = goede_hosting_seo_changes_log_item( $entry, $file, $item );
		$result['log']       = $entry['id'];
	}
	return $result;
}

/**
 * Adds an applied change to the log, starting the run's entry on the first one.
 *
 * @param array|null $entry The run's entry so far, or null.
 * @param array      $file  Parsed file.
 * @param array      $item  Log item.
 * @return array The entry.
 */
function goede_hosting_seo_changes_log_item( $entry, $file, $item ) {
	$log = goede_hosting_seo_changes_log();
	if ( null === $entry ) {
		$user  = wp_get_current_user();
		$entry = array(
			'id'    => gmdate( 'YmdHis' ) . '-' . wp_generate_password( 6, false, false ),
			'date'  => gmdate( 'c' ),
			'user'  => $user ? (string) $user->user_login : '',
			'title' => $file['title'],
			'site'  => $file['site'],
			'items' => array(),
		);
		array_unshift( $log, $entry );
	}
	$entry['items'][] = $item;
	foreach ( $log as $i => $logged ) {
		if ( $logged['id'] === $entry['id'] ) {
			$log[ $i ] = $entry;
		}
	}
	goede_hosting_seo_changes_save_log( $log );
	return $entry;
}

/**
 * Applies one checked change.
 *
 * @param array $change Checked change.
 * @param array $map    Media map.
 * @return array|WP_Error Log item.
 */
function goede_hosting_seo_changes_apply_one( $change, $map ) {
	$item = array(
		'id'     => $change['id'],
		'type'   => $change['type'],
		'label'  => goede_hosting_seo_changes_subject( $change ),
		'target' => $change['target'],
		'before' => null,
		'after'  => null,
	);
	switch ( $change['type'] ) {
		case 'seo_title':
		case 'seo_description':
		case 'noindex':
			$key            = goede_hosting_seo_changes_meta_key( $change['type'] );
			$item['before'] = array(
				'value'  => get_post_meta( $change['target'], $key, true ),
				'source' => goede_hosting_seo_sources( $change['target'] )[ $key ] ?? '',
			);
			goede_hosting_seo_changes_set_field( $change['target'], $key, $change['new'], 'wijzigingen' );
			$item['after'] = get_post_meta( $change['target'], $key, true );
			return $item;

		case 'alt':
			$item['before'] = (string) get_post_meta( $change['target'], '_wp_attachment_image_alt', true );
			update_post_meta( $change['target'], '_wp_attachment_image_alt', sanitize_text_field( $change['new'] ) );
			$item['after'] = (string) get_post_meta( $change['target'], '_wp_attachment_image_alt', true );
			return $item;

		case 'redirect':
			$row            = goede_hosting_seo_changes_redirect_row( $change['from'] );
			$item['before'] = $row ? array(
				'target' => $row['target'],
				'code'   => $row['code'],
				'note'   => $row['note'],
			) : null;
			$id             = goede_hosting_redirect_save(
				array(
					'source' => $change['from'],
					'target' => $change['to'],
					'code'   => $change['code'],
					'origin' => 'seo',
					'note'   => __( 'SEO-wijzigingen', 'goede-hosting' ),
				),
				$row ? $row['id'] : 0
			);
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			$row           = goede_hosting_seo_changes_redirect_row( $change['from'] );
			$item['after'] = $row ? array(
				'target' => $row['target'],
				'code'   => $row['code'],
			) : null;
			return $item;

		case 'replace':
		case 'content':
			$post = get_post( $change['target'] );
			$new  = 'replace' === $change['type'] ? goede_hosting_seo_changes_replace( $post->post_content, $change['old'], $change['new'] ) : goede_hosting_seo_changes_tokens( $change['new'], $map );
			if ( is_wp_error( $new ) ) {
				return $new;
			}
			$item['before'] = $post->post_content;
			$saved          = wp_update_post(
				array(
					'ID'           => $post->ID,
					'post_content' => wp_slash( $new ),
				),
				true
			);
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
			$item['after'] = sha1( get_post( $post->ID )->post_content );
			return $item;

		case 'new_page':
			$parent = goede_hosting_seo_changes_parent_path( $change['path'] );
			$parent = '/' === $parent ? null : get_page_by_path( trim( $parent, '/' ), OBJECT, 'page' );
			$slug   = basename( untrailingslashit( $change['path'] ) );
			$id     = wp_insert_post(
				array(
					'post_type'    => 'page',
					'post_status'  => 'publish' === ( $change['post_status'] ?? '' ) ? 'publish' : 'draft',
					'post_title'   => wp_slash( $change['title'] ),
					'post_name'    => sanitize_title( $slug ),
					'post_parent'  => $parent ? (int) $parent->ID : 0,
					'menu_order'   => $change['menu_order'],
					'post_content' => wp_slash( goede_hosting_seo_changes_tokens( $change['content'], $map ) ),
				),
				true
			);
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			if ( '' !== $change['seo']['title'] ) {
				goede_hosting_seo_changes_set_field( $id, '_gh_seo_title', $change['seo']['title'], 'wijzigingen' );
			}
			if ( '' !== $change['seo']['description'] ) {
				goede_hosting_seo_changes_set_field( $id, '_gh_seo_desc', $change['seo']['description'], 'wijzigingen' );
			}
			$item['target'] = (int) $id;
			$item['after']  = sha1( get_post( $id )->post_content );
			return $item;
	}
	return new WP_Error( 'type', __( 'Onbekend soort wijziging.', 'goede-hosting' ) );
}

/**
 * Sets (or, with an empty value, clears) an SEO field and records where it came from.
 *
 * @param int    $post_id Post ID.
 * @param string $key     Meta key.
 * @param mixed  $value   Value.
 * @param string $source  Source marker ('' = typed by a user).
 */
function goede_hosting_seo_changes_set_field( $post_id, $key, $value, $source ) {
	$clean = call_user_func( goede_hosting_seo_sanitizer( $key ), $value );
	if ( '' === $clean || false === $clean ) {
		delete_post_meta( $post_id, $key );
		goede_hosting_seo_set_source( $post_id, $key, '' );
		return;
	}
	update_post_meta( $post_id, $key, $clean );
	goede_hosting_seo_set_source( $post_id, $key, $source );
}

/**
 * The items of a logged import with whether each can still be undone.
 *
 * @param array $entry Log entry.
 * @return array Items with status (ready|conflict|done|blocked) and reason.
 */
function goede_hosting_seo_changes_undo_check( $entry ) {
	return array_map( 'goede_hosting_seo_changes_undo_status', $entry['items'] );
}

/**
 * One logged item with whether it can still be undone.
 *
 * @param array $item Log item.
 * @return array The item with status (ready|conflict|done|blocked) and reason.
 */
function goede_hosting_seo_changes_undo_status( $item ) {
	$item['status'] = 'ready';
	$item['reason'] = '';
	if ( ! empty( $item['undone'] ) ) {
		$item['status'] = 'done';
		return $item;
	}
	$now = goede_hosting_seo_changes_current( $item );
	if ( null === $now ) {
		$item['status'] = 'blocked';
		$item['reason'] = __( 'Niet meer gevonden.', 'goede-hosting' );
	} elseif ( $now !== $item['after'] ) {
		$item['status'] = 'conflict';
		$item['reason'] = __( 'Sindsdien opnieuw gewijzigd. Terugdraaien overschrijft die wijziging.', 'goede-hosting' );
	}
	return $item;
}

/**
 * The current value of a logged item, in the form of its "after" value.
 *
 * @param array $item Log item.
 * @return mixed Null when the object is gone.
 */
function goede_hosting_seo_changes_current( $item ) {
	switch ( $item['type'] ) {
		case 'seo_title':
		case 'seo_description':
		case 'noindex':
			return get_post( $item['target'] ) ? get_post_meta( $item['target'], goede_hosting_seo_changes_meta_key( $item['type'] ), true ) : null;
		case 'alt':
			return get_post( $item['target'] ) ? (string) get_post_meta( $item['target'], '_wp_attachment_image_alt', true ) : null;
		case 'redirect':
			if ( ! function_exists( 'goede_hosting_redirect_find_source' ) ) {
				return null;
			}
			$row = goede_hosting_seo_changes_redirect_row( $item['target'] );
			return $row ? array(
				'target' => $row['target'],
				'code'   => $row['code'],
			) : null;
		default:
			$post = get_post( $item['target'] );
			return $post && 'trash' !== $post->post_status ? sha1( $post->post_content ) : null;
	}
}

/**
 * Undoes the chosen items of a logged import, newest change first. Each item is
 * checked right before it is undone: undoing a later change on the same page can
 * make an earlier one ready again. A chosen item that changed since is undone too
 * (it is only ticked on purpose).
 *
 * @param string   $log_id Log ID.
 * @param string[] $chosen Item IDs to undo.
 * @return array{undone: string[], skipped: array}|WP_Error
 */
function goede_hosting_seo_changes_undo( $log_id, $chosen ) {
	$log   = goede_hosting_seo_changes_log();
	$index = null;
	foreach ( $log as $i => $entry ) {
		if ( $entry['id'] === $log_id ) {
			$index = $i;
		}
	}
	if ( null === $index ) {
		return new WP_Error( 'log', __( 'Deze import staat niet (meer) in het logboek.', 'goede-hosting' ) );
	}
	$result = array(
		'undone'  => array(),
		'skipped' => array(),
	);
	foreach ( array_reverse( array_keys( $log[ $index ]['items'] ) ) as $i ) {
		$item = goede_hosting_seo_changes_undo_status( $log[ $index ]['items'][ $i ] );
		if ( ! in_array( $item['id'], $chosen, true ) ) {
			continue;
		}
		if ( ! in_array( $item['status'], array( 'ready', 'conflict' ), true ) ) {
			$result['skipped'][ $item['id'] ] = '' !== $item['reason'] ? $item['reason'] : $item['status'];
			continue;
		}
		$done = goede_hosting_seo_changes_undo_one( $item );
		if ( is_wp_error( $done ) ) {
			$result['skipped'][ $item['id'] ] = $done->get_error_message();
			continue;
		}
		$log[ $index ]['items'][ $i ]['undone'] = gmdate( 'c' );
		$result['undone'][]                     = $item['id'];
		goede_hosting_seo_changes_save_log( $log );
	}
	return $result;
}

/**
 * Puts one logged item back.
 *
 * @param array $item Log item.
 * @return true|WP_Error
 */
function goede_hosting_seo_changes_undo_one( $item ) {
	switch ( $item['type'] ) {
		case 'seo_title':
		case 'seo_description':
		case 'noindex':
			$key = goede_hosting_seo_changes_meta_key( $item['type'] );
			goede_hosting_seo_changes_set_field( $item['target'], $key, $item['before']['value'] ?? '', (string) ( $item['before']['source'] ?? '' ) );
			return true;
		case 'alt':
			update_post_meta( $item['target'], '_wp_attachment_image_alt', (string) $item['before'] );
			return true;
		case 'redirect':
			if ( ! function_exists( 'goede_hosting_redirect_save' ) ) {
				return new WP_Error( 'redirects', __( 'De module Doorverwijzingen staat uit.', 'goede-hosting' ) );
			}
			$row = goede_hosting_seo_changes_redirect_row( $item['target'] );
			if ( ! $item['before'] ) {
				if ( $row ) {
					goede_hosting_redirect_delete( array( $row['id'] ) );
				}
				return true;
			}
			$saved = goede_hosting_redirect_save(
				array(
					'source' => $item['target'],
					'target' => $item['before']['target'],
					'code'   => $item['before']['code'],
					'note'   => (string) ( $item['before']['note'] ?? '' ),
				),
				$row ? $row['id'] : 0
			);
			return is_wp_error( $saved ) ? $saved : true;
		case 'replace':
		case 'content':
			$saved = wp_update_post(
				array(
					'ID'           => $item['target'],
					'post_content' => wp_slash( (string) $item['before'] ),
				),
				true
			);
			return is_wp_error( $saved ) ? $saved : true;
		case 'new_page':
			return wp_trash_post( $item['target'] ) ? true : new WP_Error( 'trash', __( 'De pagina kon niet naar de prullenbak.', 'goede-hosting' ) );
	}
	return new WP_Error( 'type', __( 'Onbekend soort wijziging.', 'goede-hosting' ) );
}
