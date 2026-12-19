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

/** Largest size of the stored log in bytes; older imports are dropped beyond it. */
const GOEDE_HOSTING_SEO_CHANGES_BYTES = 2097152;

/** Option that marks a run of apply or undo as busy. */
const GOEDE_HOSTING_SEO_CHANGES_LOCK = 'goede_hosting_seo_changes_lock';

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
	$json = (string) $json;
	if ( 0 === strpos( $json, "\xEF\xBB\xBF" ) ) {
		$json = substr( $json, 3 ); // Byte order mark (Windows editors).
	}
	$data = json_decode( $json, true );
	if ( ! is_array( $data ) || 'goede-hosting-seo-changes' !== ( $data['format'] ?? '' ) ) {
		return new WP_Error( 'format', __( 'Dit is geen bestand met SEO-wijzigingen.', 'goede-hosting' ) );
	}
	if ( ! in_array( $data['version'] ?? null, array( 1, '1' ), true ) ) {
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
	foreach ( array_values( $data['changes'] ) as $i => $raw ) {
		$file['changes'][] = goede_hosting_seo_changes_normalise( is_array( $raw ) ? $raw : array(), $i );
	}
	// An id used twice: neither is applied (the log and undo find changes by id).
	$count = array_count_values( array_column( $file['changes'], 'id' ) );
	foreach ( $file['changes'] as $i => $change ) {
		if ( $count[ $change['id'] ] > 1 ) {
			$file['changes'][ $i ]['error'] = __( 'Deze id komt meer dan één keer voor in het bestand.', 'goede-hosting' );
		}
	}
	// Two changes to the same field, image text, redirect or page content: only the first counts (the second would
	// overwrite it, and the log could not tell them apart).
	$first = array();
	foreach ( $file['changes'] as $i => $change ) {
		$key = goede_hosting_seo_changes_target_key( $change );
		if ( '' === $key || ! empty( $change['error'] ) ) {
			continue;
		}
		if ( isset( $first[ $key ] ) ) {
			/* translators: %s: id of the earlier change. */
			$file['changes'][ $i ]['error'] = sprintf( __( 'Wijziging %s in dit bestand gaat al over hetzelfde; maak er één wijziging van.', 'goede-hosting' ), $first[ $key ] );
		} else {
			$first[ $key ] = $change['id'];
		}
	}
	return $file;
}

/**
 * What a change sets, for finding two changes in one file that set the same thing ('' for replacements, new pages
 * and tasks, which may come more than once per page).
 *
 * @param array $change Normalised change.
 * @return string
 */
function goede_hosting_seo_changes_target_key( $change ) {
	switch ( $change['type'] ) {
		case 'seo_title':
		case 'seo_description':
		case 'noindex':
		case 'content':
			return $change['type'] . ' ' . ( $change['page'] ?? '' );
		case 'alt':
			return 'alt ' . goede_hosting_seo_changes_original_image( (string) ( $change['image'] ?? '' ) );
		case 'redirect':
			return 'redirect ' . ( $change['from'] ?? '' );
	}
	return '';
}

/**
 * A yes/no value from the file: true, false, 1, 0, "true", "false", "1", "0", "ja", "nee".
 *
 * @param mixed $value Value.
 * @return bool|null Null when it is not a yes/no value.
 */
function goede_hosting_seo_changes_bool( $value ) {
	if ( is_bool( $value ) ) {
		return $value;
	}
	$map = array(
		'1'     => true,
		'true'  => true,
		'ja'    => true,
		'0'     => false,
		'false' => false,
		'nee'   => false,
	);
	$key = is_scalar( $value ) ? strtolower( trim( (string) $value ) ) : '';
	return $map[ $key ] ?? null;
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
	// Required fields: present, and text (or a number) unless noted as yes/no; only "new" may be empty.
	$need = function ( $keys, $yes_no = array() ) use ( $raw, &$change ) {
		foreach ( $keys as $key ) {
			$value = $raw[ $key ] ?? null;
			if ( null === $value || ( is_string( $value ) && '' === trim( $value ) && 'new' !== $key ) ) {
				/* translators: %s: name of a field in the file. */
				$change['error'] = sprintf( __( 'Het veld "%s" ontbreekt.', 'goede-hosting' ), $key );
				return false;
			}
			if ( ! in_array( $key, $yes_no, true ) && ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
				/* translators: %s: name of a field in the file. */
				$change['error'] = sprintf( __( 'Het veld "%s" moet tekst zijn.', 'goede-hosting' ), $key );
				return false;
			}
		}
		return true;
	};
	// A page's address (path or URL; a query is left out). One that is only a query or anchor ("?p=5", "#top")
	// would end up as the front page: refused.
	$page = function ( $key ) use ( $str, &$change ) {
		$path = goede_hosting_seo_changes_path( $str( $key ) );
		if ( '/' === $path && preg_match( '/[?#]/', $str( $key ) ) ) {
			/* translators: %s: name of a field in the file. */
			$change['error'] = sprintf( __( 'Het adres in "%s" is alleen een ? of #; gebruik het adres van de pagina zelf.', 'goede-hosting' ), $key );
			return '';
		}
		return $path;
	};
	switch ( $type ) {
		case 'seo_title':
		case 'seo_description':
		case 'noindex':
			if ( $need( array( 'page', 'new' ), 'noindex' === $type ? array( 'new' ) : array() ) ) {
				$bool              = 'noindex' === $type;
				$change['page']    = $page( 'page' );
				$change['new']     = $bool ? goede_hosting_seo_changes_bool( $raw['new'] ) : trim( $str( 'new' ) );
				$change['has_old'] = array_key_exists( 'old', $raw );
				$change['old']     = $bool ? goede_hosting_seo_changes_bool( $raw['old'] ?? false ) : trim( $str( 'old' ) );
				if ( ! empty( $change['error'] ) ) {
					break;
				}
				if ( ! $bool && isset( $raw['old'] ) && ! is_scalar( $raw['old'] ) ) {
					$change['error'] = __( 'Het veld "old" moet tekst zijn.', 'goede-hosting' );
				} elseif ( null === $change['new'] || null === $change['old'] ) {
					$change['error'] = __( 'noindex moet true of false zijn.', 'goede-hosting' );
				}
			}
			break;
		case 'alt':
			if ( $need( array( 'image', 'new' ) ) ) {
				$change['image']   = goede_hosting_seo_changes_path( $str( 'image' ) );
				$change['new']     = trim( $str( 'new' ) );
				$change['has_old'] = array_key_exists( 'old', $raw );
				$change['old']     = trim( $str( 'old' ) );
				if ( isset( $raw['old'] ) && ! is_scalar( $raw['old'] ) ) {
					$change['error'] = __( 'Het veld "old" moet tekst zijn.', 'goede-hosting' );
				} elseif ( '' === $change['new'] ) {
					// A draft lists images without alt text with "new" still empty: never clear an alt text.
					$change['error'] = __( 'De alt-tekst is nog niet ingevuld.', 'goede-hosting' );
				}
			}
			break;
		case 'redirect':
			$code = is_numeric( $raw['code'] ?? 301 ) ? (int) ( $raw['code'] ?? 301 ) : 0;
			if ( $need( 410 === $code ? array( 'from' ) : array( 'from', 'to' ) ) ) {
				$from           = goede_hosting_seo_changes_path( $str( 'from' ), true );
				$change['from'] = function_exists( 'goede_hosting_redirect_normalize' ) ? goede_hosting_redirect_normalize( $from ) : $from;
				$to             = trim( $str( 'to' ) );
				$external       = preg_match( '#^https?://#i', $to ) && goede_hosting_seo_changes_host( $to ) !== goede_hosting_seo_changes_host( home_url() );
				// In the form the redirects module stores it, so the change counts as done once applied.
				if ( $external ) {
					$to = function_exists( 'esc_url_raw' ) ? esc_url_raw( $to, array( 'http', 'https' ) ) : $to;
				} else {
					$to = goede_hosting_seo_changes_path( (string) preg_replace( '/[\x00-\x1F\x7F\s]/', '', $to ), true );
				}
				$change['to']   = 410 === $code ? '' : $to;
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
				$change['page'] = $page( 'page' );
				$change['old']  = $str( 'old' );
				$change['new']  = $str( 'new' );
				if ( ! empty( $change['error'] ) ) {
					break;
				}
				if ( $change['old'] === $change['new'] ) {
					$change['error'] = __( 'Oude en nieuwe tekst zijn hetzelfde.', 'goede-hosting' );
				}
			}
			break;
		case 'content':
			if ( $need( array( 'page', 'old_sha1', 'new' ) ) ) {
				$change['page']     = $page( 'page' );
				$change['old_sha1'] = strtolower( $str( 'old_sha1' ) );
				$change['new']      = $str( 'new' );
				if ( ! empty( $change['error'] ) ) {
					break;
				}
				if ( ! preg_match( '/^[a-f0-9]{40}$/', $change['old_sha1'] ) ) {
					$change['error'] = __( 'old_sha1 is geen sha1.', 'goede-hosting' );
				} elseif ( '' === trim( $change['new'] ) ) {
					$change['error'] = __( 'De nieuwe inhoud is leeg.', 'goede-hosting' );
				}
			}
			break;
		case 'new_page':
			if ( $need( array( 'path', 'title', 'content' ) ) ) {
				$change['path']    = trailingslashit( $page( 'path' ) );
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
				if ( '/' === $change['path'] && empty( $change['error'] ) ) {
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
	// Done: the new text is there and the old one no longer occurs outside it. Only a new text that contains the old
	// one can hide it; a new text inside the old one (a shortened title) must not remove the old text while testing.
	$rest = false !== strpos( $replacement, $search ) ? str_replace( $replacement, '', $content ) : $content;
	if ( '' !== $replacement && false !== strpos( $content, $replacement ) && 0 === substr_count( $rest, $search ) ) {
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
	$path = (string) preg_replace( '/(\.(?:jpe?g|jpe|png|gif))\.webp$/i', '$1', (string) $path );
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
 * Checks one valid change: against the site's content, then what else stands in the way (another SEO plugin,
 * someone editing the page, a redirect that would hide a published page). The importer is for administrators only.
 *
 * @param array $change  Change with the check fields.
 * @param array $map     Media map of the file.
 * @param array $planned Paths of new pages earlier in the file.
 * @return array
 */
function goede_hosting_seo_changes_check_one( $change, $map, $planned ) {
	$change = goede_hosting_seo_changes_check_content( $change, $map, $planned );
	if ( ! in_array( $change['status'], array( 'ready', 'conflict' ), true ) ) {
		return $change;
	}
	$warn    = function ( $reason ) use ( &$change ) {
		$change['status'] = 'conflict';
		$change['reason'] = trim( $change['reason'] . ' ' . $reason );
	};
	$post_id = in_array( $change['type'], array( 'seo_title', 'seo_description', 'noindex', 'alt', 'replace', 'content' ), true ) ? (int) $change['target'] : 0;
	$seo     = function_exists( 'goede_hosting_seo_conflict' ) ? goede_hosting_seo_conflict() : '';
	if ( '' !== $seo && in_array( $change['type'], array( 'seo_title', 'seo_description', 'noindex' ), true ) ) {
		/* translators: %1$s: name of the other SEO plugin. */
		$warn( sprintf( __( '%1$s is actief: de site gebruikt diens instellingen, en deze waarde pas als %1$s uit staat.', 'goede-hosting' ), $seo ) );
	}
	if ( $post_id && in_array( $change['type'], array( 'replace', 'content' ), true ) && function_exists( 'wp_check_post_lock' ) ) {
		$editor = wp_check_post_lock( $post_id );
		if ( $editor ) {
			$user = get_userdata( $editor );
			/* translators: %s: name of the user editing the page. */
			$warn( sprintf( __( '%s bewerkt deze pagina nu; als die opslaat, gaat deze wijziging verloren.', 'goede-hosting' ), $user ? $user->display_name : '?' ) );
		}
	}
	if ( 'new_page' === $change['type'] ) {
		$live = goede_hosting_seo_changes_find_post( $change['path'] );
		if ( $live && 'publish' === $live->post_status && 'page' !== $live->post_type ) {
			/* translators: %s: title of the post. */
			$warn( sprintf( __( 'Op dit adres staat het gepubliceerde bericht "%s"; de nieuwe pagina krijgt hetzelfde adres en een van beide wordt onbereikbaar.', 'goede-hosting' ), get_the_title( $live ) ) );
		}
	}
	if ( 'redirect' === $change['type'] && false === strpos( $change['from'], '?' ) ) {
		$live = goede_hosting_seo_changes_find_post( trailingslashit( $change['from'] ) );
		if ( $live && 'publish' === $live->post_status ) {
			/* translators: %s: title of the page. */
			$warn( sprintf( __( 'Op dit adres staat de gepubliceerde pagina "%s": de doorverwijzing maakt die onbereikbaar.', 'goede-hosting' ), get_the_title( $live ) ) );
		}
	}
	return $change;
}

/**
 * Checks one valid change against the site's content.
 *
 * @param array $change  Change with the check fields.
 * @param array $map     Media map of the file.
 * @param array $planned Paths of new pages earlier in the file.
 * @return array
 */
function goede_hosting_seo_changes_check_content( $change, $map, $planned ) {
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
			if ( ! $row ) {
				// No redirect yet: ready, unless the file expected one (someone removed it since).
				$change['status'] = $change['has_old'] && '' !== $change['old'] ? 'conflict' : 'ready';
				return $change;
			}
			$status           = goede_hosting_seo_changes_field_status( $change['current'], array_merge( $change, array( 'new' => $change['to'] ) ) );
			$change['status'] = 'done' === $status && (int) $row['code'] !== (int) $change['code'] ? 'ready' : $status;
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
				// Applied by an import and the old text is gone (a deletion leaves nothing else to find, and later changes
				// on the page change its fingerprint): done.
				if ( 'blocked' === $change['status'] && false === strpos( $post->post_content, $change['old'] ) && goede_hosting_seo_changes_logged_item( $change ) ) {
					$change['status'] = 'done';
					$change['reason'] = '';
				}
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
			// Addresses as WordPress makes them (sanitize_title: "über" becomes "uber"), or the check would not find
			// the page once made, and a second import would make it again.
			$parts = explode( '/', trim( $change['path'], '/' ) );
			$slugs = array_map( 'sanitize_title', $parts );
			$typed = array_map( fn( $part ) => mb_strtolower( rawurldecode( $part ) ), $parts );
			if ( array_map( 'rawurldecode', $slugs ) !== $typed ) {
				/* translators: %s: the address as WordPress would make it. */
				return $blocked( sprintf( __( 'WordPress maakt van dit adres %s; zet dat adres in het bestand.', 'goede-hosting' ), '/' . implode( '/', $slugs ) . '/' ) );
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
 * A fingerprint of what a change does, so a later file with the same id (the tools reuse ids such as
 * "h1-home") is not mistaken for a change that was already applied.
 *
 * @param array $change Change.
 * @return string
 */
function goede_hosting_seo_changes_sig( $change ) {
	return sha1( (string) wp_json_encode( array( $change['type'], $change['old'] ?? null, $change['new'] ?? null, $change['old_sha1'] ?? null ) ) );
}

/**
 * Whether the log shows this change applied, with this result still in place.
 *
 * @param array  $change Change (id, type, target).
 * @param string $after  Value now (for content: its sha1).
 * @return bool
 */
function goede_hosting_seo_changes_logged( $change, $after ) {
	$item = goede_hosting_seo_changes_logged_item( $change );
	return $item && $item['after'] === $after;
}

/**
 * The newest log item of this change that is not undone (same id, type, target and fingerprint), or null.
 *
 * @param array $change Change (id, type, target).
 * @return array|null
 */
function goede_hosting_seo_changes_logged_item( $change ) {
	$sig = goede_hosting_seo_changes_sig( $change );
	foreach ( goede_hosting_seo_changes_log() as $entry ) {
		foreach ( $entry['items'] as $item ) {
			if ( $item['id'] === $change['id'] && $item['type'] === $change['type'] && (string) $item['target'] === (string) $change['target'] && empty( $item['undone'] )
				&& ( ! isset( $item['sig'] ) || $item['sig'] === $sig ) ) {
				return $item;
			}
		}
	}
	return null;
}

// -----------------------------------------------------------------------------
// Applying and undoing (WordPress)
// -----------------------------------------------------------------------------

/**
 * The log of applied imports, newest first (read once per request).
 *
 * @param array|false|null $set Internal: the log just stored (array), or false to read it again.
 * @return array[] Each: id, date, user, title, site, items (id, type, label, target, sig, before, after, undone).
 */
function goede_hosting_seo_changes_log( $set = null ) {
	static $log = null;
	if ( is_array( $set ) || false === $set ) {
		$log = is_array( $set ) ? $set : null;
	}
	if ( null === $log ) {
		$stored = get_option( GOEDE_HOSTING_SEO_CHANGES_LOG, array() );
		$log    = is_array( $stored ) ? array_values( array_filter( $stored, 'is_array' ) ) : array();
	}
	return $log;
}

/**
 * Stores the log: the last GOEDE_HOSTING_SEO_CHANGES_KEEP imports, fewer while it is larger than
 * GOEDE_HOSTING_SEO_CHANGES_BYTES (whole page contents of "content" changes add up).
 *
 * @param array $log Log, newest first.
 * @return bool False when the newest import alone is too large.
 */
function goede_hosting_seo_changes_save_log( $log ) {
	$log  = array_slice( array_values( $log ), 0, GOEDE_HOSTING_SEO_CHANGES_KEEP );
	$size = strlen( maybe_serialize( $log ) );
	while ( isset( $log[1] ) && $size > GOEDE_HOSTING_SEO_CHANGES_BYTES ) {
		array_pop( $log );
		$size = strlen( maybe_serialize( $log ) );
	}
	if ( $size > GOEDE_HOSTING_SEO_CHANGES_BYTES ) {
		return false;
	}
	update_option( GOEDE_HOSTING_SEO_CHANGES_LOG, $log, false );
	goede_hosting_seo_changes_log( $log );
	return true;
}

/**
 * Claims the importer for one run, so a double click or two administrators at once do not apply or undo twice.
 *
 * @return bool False when another run is busy (a claim older than 10 minutes is taken over).
 */
function goede_hosting_seo_changes_lock() {
	if ( add_option( GOEDE_HOSTING_SEO_CHANGES_LOCK, time(), '', false ) ) {
		return true;
	}
	global $wpdb;
	wp_cache_delete( GOEDE_HOSTING_SEO_CHANGES_LOCK, 'options' );
	$since = get_option( GOEDE_HOSTING_SEO_CHANGES_LOCK );
	if ( false === $since || time() - (int) $since <= 600 ) {
		return false;
	}
	// Taken over only if no one else did so meanwhile (the value is still the old one): a compare-and-set the
	// options API has no call for.
	$where = array(
		'option_name'  => GOEDE_HOSTING_SEO_CHANGES_LOCK,
		'option_value' => (string) $since,
	);
	$taken = $wpdb->update( $wpdb->options, array( 'option_value' => (string) time() ), $where ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	wp_cache_delete( GOEDE_HOSTING_SEO_CHANGES_LOCK, 'options' );
	return 1 === $taken;
}

/**
 * Releases the claim of goede_hosting_seo_changes_lock().
 */
function goede_hosting_seo_changes_unlock() {
	delete_option( GOEDE_HOSTING_SEO_CHANGES_LOCK );
}

/**
 * The error for a run that could not claim the importer.
 *
 * @return WP_Error
 */
function goede_hosting_seo_changes_busy() {
	return new WP_Error( 'busy', __( 'Er wordt al een import toegepast of teruggedraaid. Probeer het over een paar minuten opnieuw. Was een import vastgelopen, dan kan het na tien minuten weer.', 'goede-hosting' ) );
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
 * Page saves during a run make no revisions of their own: the page's version from before the run is kept as a
 * revision first, and its new version once at the end (goede_hosting_seo_changes_revisions_end()).
 *
 * @param int $post_id Page about to be changed.
 */
function goede_hosting_seo_changes_revision_before( $post_id ) {
	global $goede_hosting_seo_changes_touched;
	if ( ! is_array( $goede_hosting_seo_changes_touched ) ) {
		$goede_hosting_seo_changes_touched = array();
		remove_action( 'post_updated', 'wp_save_post_revision', 10 );
	}
	if ( ! isset( $goede_hosting_seo_changes_touched[ $post_id ] ) ) {
		$goede_hosting_seo_changes_touched[ $post_id ] = true;
		wp_save_post_revision( $post_id ); // Nothing when the latest revision already has this content.
	}
}

/**
 * End of a run: the changed pages get one revision each, and revisions work as usual again.
 */
function goede_hosting_seo_changes_revisions_end() {
	global $goede_hosting_seo_changes_touched;
	if ( ! is_array( $goede_hosting_seo_changes_touched ) ) {
		return;
	}
	add_action( 'post_updated', 'wp_save_post_revision', 10, 1 );
	foreach ( array_keys( $goede_hosting_seo_changes_touched ) as $post_id ) {
		wp_save_post_revision( $post_id );
	}
	$goede_hosting_seo_changes_touched = null;
}

/**
 * Saves a page's content (one revision per run, see goede_hosting_seo_changes_revision_before()).
 *
 * @param int    $post_id Page.
 * @param string $content New content.
 * @return true|WP_Error
 */
function goede_hosting_seo_changes_save_content( $post_id, $content ) {
	goede_hosting_seo_changes_revision_before( $post_id );
	$saved = wp_update_post(
		array(
			'ID'           => $post_id,
			'post_content' => wp_slash( $content ),
		),
		true
	);
	return is_wp_error( $saved ) ? $saved : true;
}

/**
 * Applies the chosen changes, in file order, and logs them. Each change is checked again first (an earlier change
 * in this run, such as a new parent page, may have changed things); a chosen change that is ready or a conflict is
 * applied. The log is written after every applied change; when it can't be written, that change is put back and
 * the run stops.
 *
 * @param array    $file   Parsed file.
 * @param string[] $chosen IDs of the changes to apply.
 * @return array{applied: array, skipped: array, failed: array, log: string}|WP_Error Change IDs with why, and the log ID.
 */
function goede_hosting_seo_changes_apply( $file, $chosen ) {
	if ( ! goede_hosting_seo_changes_lock() ) {
		return goede_hosting_seo_changes_busy();
	}
	$map    = goede_hosting_seo_changes_media_map( $file['media'] );
	$result = array(
		'applied' => array(),
		'skipped' => array(),
		'failed'  => array(),
		'log'     => '',
	);
	$entry  = null;
	$done   = array();
	foreach ( $file['changes'] as $change ) {
		if ( ! in_array( $change['id'], $chosen, true ) || isset( $done[ $change['id'] ] ) ) {
			continue;
		}
		$done[ $change['id'] ] = true;
		if ( ! empty( $change['error'] ) ) {
			$result['skipped'][ $change['id'] ] = $change['error'];
			continue;
		}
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
		$logged = goede_hosting_seo_changes_log_item( $entry, $file, $item );
		if ( is_wp_error( $logged ) ) {
			goede_hosting_seo_changes_undo_one( $item );
			$result['failed'][ $change['id'] ] = $logged->get_error_message();
			break;
		}
		$entry               = $logged;
		$result['applied'][] = $change['id'];
		$result['log']       = $entry['id'];
	}
	goede_hosting_seo_changes_revisions_end();
	goede_hosting_seo_changes_unlock();
	return $result;
}

/**
 * Adds an applied change to the log, starting the run's entry on the first one.
 *
 * @param array|null $entry The run's entry so far, or null.
 * @param array      $file  Parsed file.
 * @param array      $item  Log item.
 * @return array|WP_Error The entry, or an error when the log could not be stored.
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
	if ( ! goede_hosting_seo_changes_save_log( $log ) ) {
		return new WP_Error( 'log', __( 'Het logboek kon niet worden opgeslagen, dus deze wijziging zou niet terug te draaien zijn. Ze is teruggezet en de rest is niet toegepast.', 'goede-hosting' ) );
	}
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
		'sig'    => goede_hosting_seo_changes_sig( $change ),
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
			update_post_meta( $change['target'], '_wp_attachment_image_alt', wp_slash( sanitize_text_field( $change['new'] ) ) );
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
			// A replacement logs where it was, not the whole page: undo puts the old text back at that spot.
			$item['before'] = 'replace' === $change['type'] ? array(
				'offset' => strpos( $post->post_content, $change['old'] ),
				'old'    => $change['old'],
				'new'    => $change['new'],
			) : $post->post_content;
			$item['after']  = sha1( $new );
			$saved          = goede_hosting_seo_changes_save_content( $post->ID, $new );
			return is_wp_error( $saved ) ? $saved : $item;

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
	update_post_meta( $post_id, $key, wp_slash( $clean ) ); // update_post_meta() strips one level of backslashes.
	goede_hosting_seo_set_source( $post_id, $key, $source );
}

/**
 * The page content from before a logged page change, given the page as the import left it.
 *
 * @param array  $item    Log item (replace or content).
 * @param string $content The page's content as the import left it.
 * @return string
 */
function goede_hosting_seo_changes_content_before( $item, $content ) {
	$before = $item['before'];
	if ( is_array( $before ) ) {
		// A replacement: its old text back in its place.
		return substr_replace( $content, (string) $before['old'], (int) $before['offset'], strlen( (string) $before['new'] ) );
	}
	return (string) $before;
}

/**
 * What undoing an import would do, per item: "ready" (still as the import left it), "changed" (edited since: it
 * stays as it is), "done" (already undone) or "gone". Items are judged newest first, as undo runs: the changes of
 * this import on one page are judged on the page as the newer ones leave it once undone.
 *
 * @param array $entry Log entry.
 * @return array Its items (file order), each with status and reason.
 */
function goede_hosting_seo_changes_undo_check( $entry ) {
	$items = $entry['items'];
	$pages = array(); // Page ID => its content once the newer items are undone.
	foreach ( array_reverse( array_keys( $items ) ) as $i ) {
		$item   = $items[ $i ];
		$target = (int) $item['target'];
		$paged  = in_array( $item['type'], array( 'replace', 'content' ), true );
		$now    = $paged && isset( $pages[ $target ] ) ? sha1( $pages[ $target ] ) : goede_hosting_seo_changes_current( $item );
		if ( ! empty( $item['undone'] ) ) {
			$item['status'] = 'done';
		} elseif ( null === $now ) {
			$item['status'] = 'gone';
		} elseif ( $now !== $item['after'] ) {
			$item['status'] = 'changed';
		} else {
			$item['status'] = 'ready';
			if ( $paged ) {
				$post             = get_post( $target );
				$pages[ $target ] = goede_hosting_seo_changes_content_before( $item, $pages[ $target ] ?? $post->post_content );
			}
		}
		$item['reason'] = goede_hosting_seo_changes_undo_reasons()[ $item['status'] ];
		$items[ $i ]    = $item;
	}
	return $items;
}

/**
 * The explanation per undo status.
 *
 * @return string[]
 */
function goede_hosting_seo_changes_undo_reasons() {
	return array(
		'ready'   => '',
		'done'    => '',
		'gone'    => __( 'Niet meer gevonden.', 'goede-hosting' ),
		'changed' => __( 'Sindsdien gewijzigd: blijft zoals het nu is. Zet het zo nodig met de hand terug (pagina\'s: via de revisies).', 'goede-hosting' ),
	);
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
 * Undoes an import: every change that is still as the import left it, newest first. A change edited since stays
 * as it is and is listed, so undo never overwrites later work.
 *
 * @param string $log_id Log ID.
 * @return array{undone: string[], skipped: array}|WP_Error Skipped: item ID => why.
 */
function goede_hosting_seo_changes_undo( $log_id ) {
	if ( ! goede_hosting_seo_changes_lock() ) {
		return goede_hosting_seo_changes_busy();
	}
	$log   = goede_hosting_seo_changes_log( false );
	$index = array_search( $log_id, array_column( $log, 'id' ), true );
	if ( false === $index ) {
		goede_hosting_seo_changes_unlock();
		return new WP_Error( 'log', __( 'Deze import staat niet (meer) in het logboek.', 'goede-hosting' ) );
	}
	$result  = array(
		'undone'  => array(),
		'skipped' => array(),
	);
	$reasons = goede_hosting_seo_changes_undo_reasons();
	foreach ( array_reverse( array_keys( $log[ $index ]['items'] ) ) as $i ) {
		$item = $log[ $index ]['items'][ $i ];
		if ( ! empty( $item['undone'] ) ) {
			continue;
		}
		// Checked now, newest first: the page as the newer items of this import were just put back.
		$now = goede_hosting_seo_changes_current( $item );
		if ( null === $now || $now !== $item['after'] ) {
			$result['skipped'][ $item['id'] ] = $reasons[ null === $now ? 'gone' : 'changed' ];
			continue;
		}
		$done = goede_hosting_seo_changes_undo_one( $item );
		if ( is_wp_error( $done ) ) {
			$result['skipped'][ $item['id'] ] = $done->get_error_message();
			continue;
		}
		$log[ $index ]['items'][ $i ]['undone'] = gmdate( 'c' );
		$result['undone'][]                     = $item['id'];
	}
	goede_hosting_seo_changes_save_log( $log );
	goede_hosting_seo_changes_revisions_end();
	goede_hosting_seo_changes_unlock();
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
			update_post_meta( $item['target'], '_wp_attachment_image_alt', wp_slash( (string) $item['before'] ) );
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
			$post = get_post( $item['target'] );
			if ( ! $post ) {
				return new WP_Error( 'gone', __( 'Niet meer gevonden.', 'goede-hosting' ) );
			}
			return goede_hosting_seo_changes_save_content( $post->ID, goede_hosting_seo_changes_content_before( $item, $post->post_content ) );
		case 'new_page':
			return wp_trash_post( $item['target'] ) ? true : new WP_Error( 'trash', __( 'De pagina kon niet naar de prullenbak.', 'goede-hosting' ) );
	}
	return new WP_Error( 'type', __( 'Onbekend soort wijziging.', 'goede-hosting' ) );
}
