<?php
/**
 * Module Afbeeldingen: lighter images through WebP copies.
 *
 * - Every JPEG and PNG in the media library gets a WebP copy of each of its files (the full size and every
 *   size WordPress made), next to the original. Originals are never changed. A copy is kept only when it is
 *   smaller. New and changed images are converted shortly after WordPress saves their data (upload, edit,
 *   regenerate), in a WP-Cron job, so an upload is not slower; Goede Hosting > Afbeeldingen converts the
 *   existing images in batches, retries failed ones and can remove all copies.
 * - An original that is replaced under the same name (other size or date) gets a new copy.
 * - Visitors get the copies: the addresses WordPress puts in the page (wp_get_attachment_image_src, srcset,
 *   <img> tags in content and templates) point to the .webp file, but only when the copy is really on disk
 *   (a site moved without its .webp files shows the originals). Not in the admin, the REST API (the editor
 *   would otherwise store WebP addresses in content), AJAX, cron, feeds (e-mail programs such as Outlook
 *   can't show WebP) or the <head> (social previews and schema keep the JPEG).
 * - Switching the module off is the way back: the pages show the originals again at once. Deleting an image
 *   always deletes its copies (cleanup.php, also while the module is off).
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/cleanup.php';

/** Option with the module's settings. */
const GOEDE_HOSTING_IMAGES_OPTION = 'goede_hosting_images';

/** Seconds after which an image that is still marked "busy" counts as failed (PHP stopped while converting it). */
const GOEDE_HOSTING_IMAGES_BUSY = 600;

/**
 * The module's settings: quality (WebP quality 50-95) and auto (new uploads get copies).
 *
 * @return array
 */
function goede_hosting_images_settings() {
	$saved = get_option( GOEDE_HOSTING_IMAGES_OPTION, array() );
	$saved = is_array( $saved ) ? $saved : array();
	return array(
		'quality' => max( 50, min( 95, (int) ( $saved['quality'] ?? 80 ) ) ),
		'auto'    => (bool) ( $saved['auto'] ?? true ),
	);
}

/**
 * Whether this server can make WebP files (GD or Imagick with WebP).
 *
 * @return bool
 */
function goede_hosting_images_supported() {
	static $supported = null;
	if ( null === $supported ) {
		$supported = wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) );
	}
	return $supported;
}

/**
 * Whether a record is from a conversion that never finished (PHP stopped: memory, time).
 *
 * @param array $record Record.
 * @return bool
 */
function goede_hosting_images_stalled( $record ) {
	return ! empty( $record['busy'] ) && time() - (int) $record['busy'] > GOEDE_HOSTING_IMAGES_BUSY;
}

/**
 * Makes the missing or outdated WebP copies of an image: its full size and every size in its metadata.
 *
 * The image is marked "busy" first, so an image that makes PHP stop (too large for the memory) is not picked
 * again and again by the batches: it shows as failed and can be retried.
 *
 * @param int        $id   Attachment ID.
 * @param array|null $meta The image's metadata, or null to read it.
 * @return array|WP_Error|null The record, an error when the server can't make WebP, or null for a file
 *                             that isn't a JPEG or PNG.
 */
function goede_hosting_images_convert( $id, $meta = null ) {
	$id = (int) $id;
	if ( ! goede_hosting_images_mime_ok( get_post_mime_type( $id ) ) ) {
		return null;
	}
	if ( ! goede_hosting_images_supported() ) {
		return new WP_Error( 'goede_hosting_images_no_webp', __( 'Deze server kan geen WebP-bestanden maken.', 'goede-hosting' ) );
	}
	$file = get_attached_file( $id, true );
	$meta = is_array( $meta ) ? $meta : wp_get_attachment_metadata( $id );
	$meta = is_array( $meta ) ? $meta : array();
	$dir  = goede_hosting_images_dir( $id );

	$names = $file ? array( wp_basename( $file ) ) : array();
	foreach ( (array) ( $meta['sizes'] ?? array() ) as $size ) {
		if ( ! empty( $size['file'] ) && ( empty( $size['mime-type'] ) || goede_hosting_images_mime_ok( $size['mime-type'] ) ) ) {
			$names[] = wp_basename( (string) $size['file'] );
		}
	}
	$names = array_values( array_unique( $names ) );

	$record = goede_hosting_images_record( $id );
	$files  = (array) ( $record['files'] ?? array() );
	$old    = (array) ( $record['old'] ?? array() );
	// Files of an earlier version of the image (edited in WordPress): their copies stay for old links in content,
	// but they no longer count.
	foreach ( array_diff( array_keys( $files ), $names ) as $gone ) {
		$old[ $gone ] = $files[ $gone ];
		unset( $files[ $gone ] );
	}
	$record = array(
		'v'     => 2,
		'q'     => goede_hosting_images_settings()['quality'],
		'files' => $files,
		'old'   => $old,
		'error' => '',
	);
	if ( '' === $dir || ! $file ) {
		$record['error'] = __( 'Het bestand van deze afbeelding ontbreekt.', 'goede-hosting' );
		update_post_meta( $id, GOEDE_HOSTING_IMAGES_META, $record );
		return $record;
	}
	update_post_meta( $id, GOEDE_HOSTING_IMAGES_META, array_merge( $record, array( 'busy' => time() ) ) );

	$missing = array();
	foreach ( $names as $name ) {
		$source = $dir . '/' . $name;
		if ( ! file_exists( $source ) ) {
			$missing[] = $name;
			continue;
		}
		$copy  = goede_hosting_images_copy_name( $source );
		$entry = $files[ $name ] ?? null;
		if ( ! goede_hosting_images_needs_copy( $entry, (int) filesize( $source ), (int) filemtime( $source ), file_exists( $copy ) ) ) {
			continue;
		}
		$made = goede_hosting_images_make_copy( $source, $record['q'], null !== $entry || isset( $old[ $name ] ) );
		if ( is_wp_error( $made ) ) {
			$record['error'] = $made->get_error_message();
			continue;
		}
		$files[ $name ] = $made;
	}
	if ( $missing && '' === $record['error'] ) {
		/* translators: %s: file names. */
		$record['error'] = sprintf( __( 'Bestand ontbreekt: %s', 'goede-hosting' ), implode( ', ', $missing ) );
	}
	$record['files'] = $files;
	update_post_meta( $id, GOEDE_HOSTING_IMAGES_META, $record );
	return $record;
}

/**
 * Makes the WebP copy of one file and keeps it only when it is smaller.
 *
 * @param string $source  Path of the original.
 * @param int    $quality WebP quality.
 * @param bool   $ours    Whether a file at the copy's name would be an earlier copy of this image (otherwise an
 *                        existing file there belongs to someone else and is left alone).
 * @return array|WP_Error array( bytes of the original, bytes of the copy or 0 when none was kept, mtime ).
 */
function goede_hosting_images_make_copy( $source, $quality, $ours = false ) {
	$target = goede_hosting_images_copy_name( $source );
	if ( ! $ours && file_exists( $target ) ) {
		/* translators: %s: file name. */
		return new WP_Error( 'goede_hosting_images_taken', sprintf( __( 'Er staat al een ander bestand met de naam %s.', 'goede-hosting' ), wp_basename( $target ) ) );
	}
	$editor = wp_get_image_editor( $source, array( 'output_mime_type' => 'image/webp' ) );
	if ( is_wp_error( $editor ) ) {
		return $editor;
	}
	$editor->maybe_exif_rotate(); // A photo straight from a camera may be stored on its side; WebP keeps no EXIF.
	$editor->set_quality( $quality );
	$saved = $editor->save( $target, 'image/webp' );
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}
	$path = (string) ( $saved['path'] ?? '' );
	if ( '' !== $path && $path !== $target && file_exists( $path ) ) {
		rename( $path, $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- an editor that chose its own name.
	}
	clearstatcache();
	$from = (int) filesize( $source );
	$to   = file_exists( $target ) ? (int) filesize( $target ) : 0;
	if ( $to <= 0 || $to >= $from ) {
		wp_delete_file( $target );
		$to = 0;
	}
	return array( $from, $to, (int) filemtime( $source ) );
}

/**
 * New and changed images: their conversion is planned shortly after WordPress saves their data (upload, edit,
 * regenerate), in a WP-Cron job, so uploading stays as fast as without this module. Runs several times
 * during one upload; the job is planned once.
 *
 * @param array $data The image's metadata.
 * @param int   $id   Attachment ID.
 * @return array The metadata, unchanged.
 */
function goede_hosting_images_on_save( $data, $id ) {
	$id = (int) $id;
	if ( is_array( $data ) && goede_hosting_images_settings()['auto'] && goede_hosting_images_mime_ok( get_post_mime_type( $id ) )
		&& ! wp_next_scheduled( 'goede_hosting_images_convert_later', array( $id ) ) ) {
		wp_schedule_single_event( time() + 30, 'goede_hosting_images_convert_later', array( $id ) );
	}
	return $data;
}
add_filter( 'wp_update_attachment_metadata', 'goede_hosting_images_on_save', 20, 2 );

/**
 * The cron job: converts one image.
 *
 * @param int $id Attachment ID.
 */
function goede_hosting_images_convert_later( $id ) {
	if ( get_post( (int) $id ) && goede_hosting_images_supported() ) {
		goede_hosting_images_convert( (int) $id );
	}
}
add_action( 'goede_hosting_images_convert_later', 'goede_hosting_images_convert_later' );

// --- Serving the copies ------------------------------------------------------------------------------------------

/**
 * Whether addresses are swapped for WebP in this request: on pages for visitors, not in the admin, the REST
 * API, AJAX, cron, feeds or the <head>. Filter goede_hosting_images_serve_webp (false: keep the originals).
 *
 * @return bool
 */
function goede_hosting_images_serving() {
	if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || wp_is_json_request() || doing_action( 'wp_head' ) ) {
		return false;
	}
	if ( isset( $GLOBALS['wp_query'] ) && is_feed() ) {
		return false;
	}
	return (bool) apply_filters( 'goede_hosting_images_serve_webp', true );
}

/**
 * The WebP address of an image address, or '' when there is no copy.
 *
 * @param string $url Address of one of the image's files.
 * @param int    $id  Attachment ID, or 0 when unknown (then the copy is looked for on disk).
 * @return string
 */
function goede_hosting_images_webp_url( $url, $id = 0 ) {
	static $copies = array();
	static $found  = array();
	$name          = wp_basename( (string) wp_parse_url( (string) $url, PHP_URL_PATH ) );
	if ( $id > 0 ) {
		if ( ! isset( $copies[ $id ] ) ) {
			$copies[ $id ] = goede_hosting_images_copies( $id );
		}
		return isset( $copies[ $id ][ $name ] ) ? goede_hosting_images_copy_name( $url ) : '';
	}
	// No ID (an image in content without its wp-image-<id> class): an address in the uploads folder.
	if ( ! isset( $found[ $url ] ) ) {
		$uploads       = wp_get_upload_dir();
		$base          = set_url_scheme( $uploads['baseurl'] );
		$path          = (string) strtok( set_url_scheme( (string) $url ), '?#' );
		$found[ $url ] = '' !== $name && 0 === strpos( $path, $base . '/' ) && goede_hosting_images_mime_ok( wp_check_filetype( $name )['type'] )
			&& file_exists( goede_hosting_images_copy_name( $uploads['basedir'] . substr( $path, strlen( $base ) ) ) )
			? goede_hosting_images_copy_name( $url ) : '';
	}
	return $found[ $url ];
}

/**
 * The files of an image that have a copy (name => true). Empty when the copy of its full size is not on disk:
 * a site that was moved or restored without its .webp files keeps showing the originals.
 *
 * @param int $id Attachment ID.
 * @return array
 */
function goede_hosting_images_copies( $id ) {
	$record = goede_hosting_images_record( $id );
	$names  = array();
	foreach ( array_merge( (array) ( $record['old'] ?? array() ), (array) ( $record['files'] ?? array() ) ) as $file => $sizes ) {
		if ( ! empty( $sizes[1] ) ) {
			$names[ $file ] = true;
		}
	}
	if ( ! $names ) {
		return array();
	}
	$file  = (string) get_attached_file( $id, true );
	$check = isset( $names[ wp_basename( $file ) ] ) ? $file : dirname( $file ) . '/' . array_key_first( $names );
	return '' !== $file && file_exists( goede_hosting_images_copy_name( $check ) ) ? $names : array();
}

/**
 * Filter wp_get_attachment_image_src: the WebP address.
 *
 * @param array|false $image array( url, width, height, is_intermediate ) or false.
 * @param int         $id    Attachment ID.
 * @return array|false
 */
function goede_hosting_images_filter_src( $image, $id ) {
	if ( is_array( $image ) && ! empty( $image[0] ) && goede_hosting_images_serving() ) {
		$image[0] = goede_hosting_images_swap_url( $image[0], fn( $url ) => goede_hosting_images_webp_url( $url, (int) $id ) );
	}
	return $image;
}
add_filter( 'wp_get_attachment_image_src', 'goede_hosting_images_filter_src', 20, 2 );

/**
 * Filter wp_calculate_image_srcset: WebP addresses for every size.
 *
 * @param array  $sources    Sources per width.
 * @param array  $size_array Width and height.
 * @param string $image_src  The src.
 * @param array  $image_meta The image's metadata.
 * @param int    $id         Attachment ID.
 * @return array
 */
function goede_hosting_images_filter_srcset( $sources, $size_array, $image_src, $image_meta, $id ) {
	if ( is_array( $sources ) && goede_hosting_images_serving() ) {
		foreach ( $sources as $width => $source ) {
			if ( ! empty( $source['url'] ) ) {
				$sources[ $width ]['url'] = goede_hosting_images_swap_url( $source['url'], fn( $url ) => goede_hosting_images_webp_url( $url, (int) $id ) );
			}
		}
	}
	return $sources;
}
add_filter( 'wp_calculate_image_srcset', 'goede_hosting_images_filter_srcset', 20, 5 );

/**
 * Filter wp_content_img_tag: <img> tags in content, templates and template parts.
 *
 * @param string $tag     The <img> tag.
 * @param string $context Where it is (the_content, template, …).
 * @param int    $id      Attachment ID, 0 when unknown.
 * @return string
 */
function goede_hosting_images_filter_tag( $tag, $context, $id ) {
	if ( ! goede_hosting_images_serving() ) {
		return $tag;
	}
	return goede_hosting_images_swap_tag( $tag, fn( $url ) => goede_hosting_images_webp_url( $url, (int) $id ) );
}
add_filter( 'wp_content_img_tag', 'goede_hosting_images_filter_tag', 20, 3 );

/**
 * Filter wp_image_src_get_dimensions: WordPress finds an image's size by its exact file name; a .webp address
 * (handed out by this module, e.g. put in a template by a theme) is looked up as its original, so the tag still
 * gets its width, height and srcset.
 *
 * @param array|false $dimensions Width and height, or false.
 * @param string      $image_src  The address.
 * @param array       $image_meta The image's metadata.
 * @param int         $id         Attachment ID.
 * @return array|false
 */
function goede_hosting_images_filter_dimensions( $dimensions, $image_src, $image_meta, $id ) {
	if ( false === $dimensions && preg_match( '/\.(jpe?g|png)\.webp(?:[?#].*)?$/i', (string) $image_src ) ) {
		$original = (string) preg_replace( '/\.webp(?=[?#]|$)/i', '', (string) $image_src, 1 );
		return wp_image_src_get_dimensions( $original, $image_meta, $id );
	}
	return $dimensions;
}
add_filter( 'wp_image_src_get_dimensions', 'goede_hosting_images_filter_dimensions', 10, 4 );

// --- Batches (the module's page) ---------------------------------------------------------------------------------

/**
 * IDs of JPEG and PNG images without a record (never converted), newest first.
 *
 * @param int $limit How many.
 * @return int[]
 */
function goede_hosting_images_todo( $limit ) {
	return array_map(
		'intval',
		get_posts(
			array(
				'post_type'        => 'attachment',
				'post_status'      => 'inherit',
				'post_mime_type'   => array( 'image/jpeg', 'image/png' ),
				'posts_per_page'   => $limit,
				'fields'           => 'ids',
				'orderby'          => 'ID',
				'order'            => 'DESC',
				'no_found_rows'    => true,
				'suppress_filters' => true,
				'meta_query'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the module's own page, in batches.
					array(
						'key'     => GOEDE_HOSTING_IMAGES_META,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		)
	);
}

/**
 * All records, in one query (only this module's meta rows).
 *
 * @return array Attachment ID => record.
 */
function goede_hosting_images_all_records() {
	global $wpdb;
	$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", GOEDE_HOSTING_IMAGES_META ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one light query for the module's own page.
	$records = array();
	foreach ( (array) $rows as $row ) {
		$record = maybe_unserialize( $row['meta_value'] );
		if ( is_array( $record ) ) {
			$records[ (int) $row['post_id'] ] = $record;
		}
	}
	return $records;
}

/**
 * IDs of images whose conversion failed or never finished.
 *
 * @param array|null $records All records, or null to read them.
 * @return int[]
 */
function goede_hosting_images_failed( $records = null ) {
	$ids = array();
	foreach ( null === $records ? goede_hosting_images_all_records() : $records as $id => $record ) {
		if ( '' !== (string) ( $record['error'] ?? '' ) || goede_hosting_images_stalled( $record ) ) {
			$ids[] = (int) $id;
		}
	}
	return $ids;
}

/**
 * The numbers for the module's page: images, done, to do, errors and the bytes saved.
 *
 * @return array
 */
function goede_hosting_images_status() {
	global $wpdb;
	$images  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type IN ('image/jpeg', 'image/png')" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a count for the module's own page.
	$records = goede_hosting_images_all_records();
	return array_merge(
		goede_hosting_images_totals( $records ),
		array(
			'images' => $images,
			'done'   => count( $records ),
			'todo'   => max( 0, $images - count( $records ) ),
			'errors' => count( goede_hosting_images_failed( $records ) ),
		)
	);
}

/**
 * REST route for the batches: POST goede-hosting/v1/images/batch with action "convert" (make copies for the
 * next images without a record), "retry" (images whose conversion failed) or "remove" (remove copies and
 * records). Each call stops after a few seconds, so a shared server isn't strained; the page calls it until
 * nothing is left, with a pause in between.
 */
function goede_hosting_images_routes() {
	register_rest_route(
		'goede-hosting/v1',
		'/images/batch',
		array(
			'methods'             => 'POST',
			'permission_callback' => fn() => current_user_can( 'manage_options' ),
			'args'                => array(
				'action' => array(
					'type'     => 'string',
					'enum'     => array( 'convert', 'retry', 'remove' ),
					'required' => true,
				),
				'skip'   => array(
					'type'    => 'array',
					'items'   => array( 'type' => 'integer' ),
					'default' => array(),
				),
			),
			'callback'            => 'goede_hosting_images_batch',
		)
	);
}
add_action( 'rest_api_init', 'goede_hosting_images_routes' );

/**
 * One batch (see goede_hosting_images_routes()).
 *
 * @param WP_REST_Request $request The request: action, and for "retry" the IDs already tried in this run (skip).
 * @return WP_REST_Response|WP_Error
 */
function goede_hosting_images_batch( $request ) {
	$action = (string) $request['action'];
	if ( 'remove' !== $action && ! goede_hosting_images_supported() ) {
		return new WP_Error( 'goede_hosting_images_no_webp', __( 'Deze server kan geen WebP-bestanden maken.', 'goede-hosting' ), array( 'status' => 400 ) );
	}
	$skip = array_map( 'intval', (array) $request['skip'] );
	if ( 'remove' === $action ) {
		$ids = array_slice( array_keys( goede_hosting_images_all_records() ), 0, 50 );
	} elseif ( 'retry' === $action ) {
		$ids = array_values( array_diff( goede_hosting_images_failed(), $skip ) );
	} else {
		$ids = goede_hosting_images_todo( 10 );
	}
	$start  = microtime( true );
	$errors = array();
	$done   = array();
	foreach ( $ids as $id ) {
		if ( 'remove' === $action ) {
			goede_hosting_images_delete_copies( $id );
		} else {
			$record = goede_hosting_images_convert( $id );
			if ( is_wp_error( $record ) ) {
				return new WP_Error( $record->get_error_code(), $record->get_error_message(), array( 'status' => 400 ) );
			}
			if ( '' !== ( $record['error'] ?? '' ) ) {
				$errors[] = get_the_title( $id ) . ': ' . $record['error'];
			}
		}
		$done[] = $id;
		if ( microtime( true ) - $start > 8 ) {
			break;
		}
	}
	if ( 'remove' === $action ) {
		$left = count( goede_hosting_images_all_records() );
	} elseif ( 'retry' === $action ) {
		$left = count( array_diff( goede_hosting_images_failed(), $skip, $done ) );
	} else {
		$left = goede_hosting_images_status()['todo'];
	}
	return rest_ensure_response(
		array(
			'handled' => count( $done ),
			'ids'     => $done,
			'left'    => $left,
			'errors'  => $errors,
		)
	);
}

if ( is_admin() ) {
	require_once __DIR__ . '/admin.php';
}
