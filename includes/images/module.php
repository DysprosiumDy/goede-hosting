<?php
/**
 * Module Afbeeldingen: lighter images through WebP copies.
 *
 * - Every JPEG and PNG in the media library gets a WebP copy of each of its files (the full size and every
 *   size WordPress made), next to the original, when WordPress saves the image's data (upload, edit,
 *   regenerate). A copy is kept only when it is smaller than its original. Originals are never changed.
 * - Visitors get the copies: the addresses WordPress puts in the page (wp_get_attachment_image_src, srcset,
 *   <img> tags in content and templates) point to the .webp file. Not in the admin, the REST API (the editor
 *   would otherwise store WebP addresses in content) or the <head> (social media previews and schema keep the
 *   JPEG, which every platform reads).
 * - The record of an image (post meta _goede_hosting_webp) lists its copies with their sizes; Goede Hosting >
 *   Afbeeldingen makes copies of the existing images in batches and can remove them again.
 * - Switching the module off is the way back: the pages show the originals again at once; the copies stay
 *   on disk until they are removed on the module's page (while it is on).
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/lib.php';

/** Post meta with an image's record: v, q (quality), files (name => array( bytes before, bytes after )), error. */
const GOEDE_HOSTING_IMAGES_META = '_goede_hosting_webp';

/** Option with the module's settings. */
const GOEDE_HOSTING_IMAGES_OPTION = 'goede_hosting_images';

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
 * The record of an image (empty array when it has none yet).
 *
 * @param int $id Attachment ID.
 * @return array
 */
function goede_hosting_images_record( $id ) {
	$record = get_post_meta( (int) $id, GOEDE_HOSTING_IMAGES_META, true );
	return is_array( $record ) ? $record : array();
}

/**
 * Makes the missing WebP copies of an image: its full size and every size in its metadata.
 *
 * @param int        $id   Attachment ID.
 * @param array|null $meta The image's metadata (when WordPress is saving it), or null to read it.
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
	$file = get_attached_file( $id );
	$meta = is_array( $meta ) ? $meta : wp_get_attachment_metadata( $id );
	$meta = is_array( $meta ) ? $meta : array();

	$names = $file ? array( wp_basename( $file ) ) : array();
	foreach ( (array) ( $meta['sizes'] ?? array() ) as $size ) {
		if ( ! empty( $size['file'] ) && ( empty( $size['mime-type'] ) || goede_hosting_images_mime_ok( $size['mime-type'] ) ) ) {
			$names[] = $size['file'];
		}
	}

	$record  = goede_hosting_images_record( $id );
	$quality = goede_hosting_images_settings()['quality'];
	$files   = (array) ( $record['files'] ?? array() );
	$changed = empty( $record );
	$dir     = $file ? dirname( $file ) : '';
	$error   = '';
	foreach ( array_unique( $names ) as $name ) {
		$source = $dir . '/' . $name;
		if ( isset( $files[ $name ] ) && ( empty( $files[ $name ][1] ) || file_exists( goede_hosting_images_copy_name( $source ) ) ) ) {
			continue; // Done before (a copy, or a WebP that wasn't smaller).
		}
		if ( ! file_exists( $source ) ) {
			continue;
		}
		$made = goede_hosting_images_make_copy( $source, $quality );
		if ( is_wp_error( $made ) ) {
			$error = $made->get_error_message();
			continue;
		}
		$files[ $name ] = $made;
		$changed        = true;
	}
	if ( ( $record['error'] ?? '' ) !== $error ) {
		$changed = true;
	}
	$record = array(
		'v'     => 1,
		'q'     => $quality,
		'files' => $files,
		'error' => $error,
	);
	if ( $changed ) {
		update_post_meta( $id, GOEDE_HOSTING_IMAGES_META, $record );
	}
	return $record;
}

/**
 * Makes the WebP copy of one file and keeps it only when it is smaller.
 *
 * @param string $source  Path of the original.
 * @param int    $quality WebP quality.
 * @return array|WP_Error array( bytes of the original, bytes of the copy or 0 when none was kept ).
 */
function goede_hosting_images_make_copy( $source, $quality ) {
	$editor = wp_get_image_editor( $source, array( 'output_mime_type' => 'image/webp' ) );
	if ( is_wp_error( $editor ) ) {
		return $editor;
	}
	$editor->maybe_exif_rotate(); // A photo straight from a camera may be stored on its side; WebP keeps no EXIF.
	$editor->set_quality( $quality );
	$target = goede_hosting_images_copy_name( $source );
	$saved  = $editor->save( $target, 'image/webp' );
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
	return array( $from, $to );
}

/**
 * Removes the WebP copies of an image and its record.
 *
 * @param int $id Attachment ID.
 */
function goede_hosting_images_remove( $id ) {
	$id     = (int) $id;
	$record = goede_hosting_images_record( $id );
	$file   = get_attached_file( $id, true );
	if ( $file ) {
		foreach ( array_keys( (array) ( $record['files'] ?? array() ) ) as $name ) {
			$copy = goede_hosting_images_copy_name( dirname( $file ) . '/' . wp_basename( $name ) );
			if ( file_exists( $copy ) ) {
				wp_delete_file( $copy );
			}
		}
	}
	delete_post_meta( $id, GOEDE_HOSTING_IMAGES_META );
}

/**
 * New and changed images: copies of their files, when WordPress saves their data (upload, edit, regenerate).
 * Runs again for each size during an upload; files that have a copy are skipped.
 *
 * @param array $data The image's metadata.
 * @param int   $id   Attachment ID.
 * @return array The metadata, unchanged.
 */
function goede_hosting_images_on_save( $data, $id ) {
	if ( is_array( $data ) && goede_hosting_images_settings()['auto'] && goede_hosting_images_supported()
		&& goede_hosting_images_mime_ok( get_post_mime_type( (int) $id ) ) ) {
		goede_hosting_images_convert( (int) $id, $data );
	}
	return $data;
}
add_filter( 'wp_update_attachment_metadata', 'goede_hosting_images_on_save', 20, 2 );

/**
 * A deleted image takes its copies with it.
 *
 * @param int $id Attachment ID.
 */
function goede_hosting_images_on_delete( $id ) {
	if ( goede_hosting_images_record( $id ) ) {
		goede_hosting_images_remove( $id );
	}
}
add_action( 'delete_attachment', 'goede_hosting_images_on_delete' );

// --- Serving the copies ------------------------------------------------------------------------------------------

/**
 * Whether addresses are swapped for WebP in this request: on pages for visitors, not in the admin, the REST
 * API, AJAX or the <head>. Filter goede_hosting_images_serve_webp (false: keep the originals).
 *
 * @return bool
 */
function goede_hosting_images_serving() {
	if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || wp_is_json_request() || doing_action( 'wp_head' ) ) {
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
	$name          = wp_basename( (string) strtok( (string) $url, '?#' ) );
	if ( $id > 0 ) {
		if ( ! isset( $copies[ $id ] ) ) {
			$copies[ $id ] = array();
			foreach ( (array) ( goede_hosting_images_record( $id )['files'] ?? array() ) as $file => $sizes ) {
				if ( ! empty( $sizes[1] ) ) {
					$copies[ $id ][ $file ] = true;
				}
			}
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

// --- Batches (the module's page) ---------------------------------------------------------------------------------

/**
 * IDs of JPEG and PNG images, with or without a record.
 *
 * @param bool $with  True: with a record; false: without one.
 * @param int  $limit How many (-1: all).
 * @return int[]
 */
function goede_hosting_images_ids( $with, $limit = -1 ) {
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
						'compare' => $with ? 'EXISTS' : 'NOT EXISTS',
					),
				),
			)
		)
	);
}

/**
 * The numbers for the module's page: images, done, to do, errors and the bytes saved.
 *
 * @return array
 */
function goede_hosting_images_status() {
	$done = goede_hosting_images_ids( true );
	$todo = count( goede_hosting_images_ids( false ) );
	update_meta_cache( 'post', $done );
	$records = array();
	$errors  = 0;
	foreach ( $done as $id ) {
		$records[] = goede_hosting_images_record( $id );
		$errors   += '' !== ( end( $records )['error'] ?? '' ) ? 1 : 0;
	}
	return array_merge(
		goede_hosting_images_totals( $records ),
		array(
			'images' => count( $done ) + $todo,
			'done'   => count( $done ),
			'todo'   => $todo,
			'errors' => $errors,
		)
	);
}

/**
 * REST route for the batches: POST goede-hosting/v1/images/batch with action "convert" (make copies for the
 * next images without a record) or "remove" (remove copies and records). Each call stops after a few
 * seconds, so a shared server isn't strained; the page calls it until nothing is left.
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
					'enum'     => array( 'convert', 'remove' ),
					'required' => true,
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
 * @param WP_REST_Request $request The request.
 * @return WP_REST_Response|WP_Error
 */
function goede_hosting_images_batch( $request ) {
	$remove = 'remove' === $request['action'];
	if ( ! $remove && ! goede_hosting_images_supported() ) {
		return new WP_Error( 'goede_hosting_images_no_webp', __( 'Deze server kan geen WebP-bestanden maken.', 'goede-hosting' ), array( 'status' => 400 ) );
	}
	$start  = microtime( true );
	$errors = array();
	$count  = 0;
	foreach ( goede_hosting_images_ids( $remove, $remove ? 50 : 10 ) as $id ) {
		if ( $remove ) {
			goede_hosting_images_remove( $id );
		} else {
			$record = goede_hosting_images_convert( $id );
			if ( is_wp_error( $record ) ) {
				return new WP_Error( $record->get_error_code(), $record->get_error_message(), array( 'status' => 400 ) );
			}
			if ( '' !== ( $record['error'] ?? '' ) ) {
				$errors[] = get_the_title( $id ) . ': ' . $record['error'];
			}
		}
		++$count;
		if ( microtime( true ) - $start > 8 ) {
			break;
		}
	}
	$left = count( goede_hosting_images_ids( $remove ) );
	return rest_ensure_response(
		array(
			'handled' => $count,
			'left'    => $left,
			'errors'  => $errors,
		)
	);
}

if ( is_admin() ) {
	require_once __DIR__ . '/admin.php';
}
