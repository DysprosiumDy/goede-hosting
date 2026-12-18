<?php
/**
 * Module Afbeeldingen: lighter images through WebP copies.
 *
 * - Every JPEG and PNG in the media library gets a WebP copy of each of its files (the full size and every
 *   size WordPress made), next to the original. Originals are never changed. A copy is kept only when it is
 *   smaller. JPEG copies are lossy (quality setting), PNG copies lossless (logos, screenshots and text stay
 *   sharp). New and changed images are put in a queue when WordPress saves their data (upload, edit,
 *   regenerate) and converted by WP-Cron shortly after, at most ~20 seconds per run, so an upload is not
 *   slower; Goede Hosting > Afbeeldingen converts the existing images in batches, retries failed ones,
 *   remakes all copies (after a quality change or a move without the .webp files) and can remove them all.
 * - An original replaced under the same name (other size or date) gets a new copy; until then visitors get
 *   the original, never an outdated copy.
 * - Visitors get the copies: the addresses WordPress puts in the page (wp_get_attachment_image_src, srcset,
 *   <img> tags in content and templates) point to the .webp file, but only when the copy is really on disk.
 *   Not in the admin, the REST API (the editor would otherwise store WebP addresses in content), AJAX, cron,
 *   feeds (e-mail programs such as Outlook can't show WebP) or the <head> (social previews and schema keep
 *   the JPEG).
 * - Switching the module off is the way back: the pages show the originals again at once. Deleting or changing
 *   an image while the module is off deletes its copies (cleanup.php, always loaded).
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/cleanup.php';

/** Option with the module's settings. */
const GOEDE_HOSTING_IMAGES_OPTION = 'goede_hosting_images';

/** Seconds after which an image that is still marked "busy" counts as failed (PHP stopped while converting it). */
const GOEDE_HOSTING_IMAGES_BUSY = 600;

/** Tries before an image that keeps stopping PHP is left alone (until "opnieuw proberen"). */
const GOEDE_HOSTING_IMAGES_TRIES = 2;

/**
 * The module's settings: quality (WebP quality 50-95, for JPEG) and auto (new uploads get copies).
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
 * The image is marked "busy" first. An image whose previous conversion never finished (PHP stopped: too large for
 * the memory or time) counts a try; after GOEDE_HOSTING_IMAGES_TRIES it is left alone with an error, so it is not
 * picked again and again, until it is retried by hand.
 *
 * @param int   $id   Attachment ID.
 * @param array $args redo (bool): make every copy again; retry (bool): also an image that failed before.
 * @return array|WP_Error|null The record, an error when the server can't make WebP, or null for a file
 *                             that isn't a JPEG or PNG.
 */
function goede_hosting_images_convert( $id, $args = array() ) {
	$id   = (int) $id;
	$redo = ! empty( $args['redo'] );
	if ( ! goede_hosting_images_mime_ok( get_post_mime_type( $id ) ) ) {
		return null;
	}
	if ( ! goede_hosting_images_supported() ) {
		return new WP_Error( 'goede_hosting_images_no_webp', __( 'Deze server kan geen WebP-bestanden maken.', 'goede-hosting' ) );
	}
	$file = get_attached_file( $id, true );
	$meta = wp_get_attachment_metadata( $id );
	$meta = is_array( $meta ) ? $meta : array();
	$dir  = goede_hosting_images_dir( $id );

	$names = $file ? array( wp_basename( $file ) ) : array();
	foreach ( (array) ( $meta['sizes'] ?? array() ) as $size ) {
		if ( ! empty( $size['file'] ) && ( empty( $size['mime-type'] ) || goede_hosting_images_mime_ok( $size['mime-type'] ) ) ) {
			$names[] = wp_basename( (string) $size['file'] );
		}
	}
	$names = array_values( array_unique( $names ) );

	$previous = goede_hosting_images_record( $id );
	$tries    = empty( $args['retry'] ) && ! empty( $previous['busy'] ) ? (int) ( $previous['tries'] ?? 0 ) + 1 : 0;
	$files    = (array) ( $previous['files'] ?? array() );
	$old      = (array) ( $previous['old'] ?? array() );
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
	if ( ! empty( $previous['stale'] ) ) {
		$record['stale'] = $previous['stale']; // Cleared below, once the copies are made again.
	}
	if ( '' === $dir || ! $file ) {
		$record['error'] = __( 'Het bestand van deze afbeelding ontbreekt.', 'goede-hosting' );
		update_post_meta( $id, GOEDE_HOSTING_IMAGES_META, $record );
		return $record;
	}
	if ( $tries >= GOEDE_HOSTING_IMAGES_TRIES ) {
		$record['error'] = __( 'Afgebroken: het omzetten liep meermaals vast (te groot voor het geheugen of de tijd van de server).', 'goede-hosting' );
		update_post_meta( $id, GOEDE_HOSTING_IMAGES_META, $record );
		return $record;
	}
	update_post_meta(
		$id,
		GOEDE_HOSTING_IMAGES_META,
		array_merge(
			$record,
			array(
				'busy'  => time(),
				'tries' => $tries,
			)
		)
	);

	$missing = array();
	foreach ( $names as $name ) {
		$source = $dir . '/' . $name;
		if ( ! file_exists( $source ) ) {
			$missing[] = $name;
			continue;
		}
		$copy  = goede_hosting_images_copy_name( $source );
		$entry = $files[ $name ] ?? null;
		if ( ! $redo && ! goede_hosting_images_needs_copy( $entry, (int) filesize( $source ), (int) filemtime( $source ), file_exists( $copy ) ) ) {
			continue;
		}
		// An existing file at the copy's name is ours when this image's record knows it, or when no media item owns it
		// (a copy whose record was lost, e.g. after restoring an older database).
		$ours = null !== $entry || isset( $old[ $name ] ) || ! goede_hosting_images_file_owner( $copy );
		$made = goede_hosting_images_make_copy( $source, $record['q'], $ours );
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
	if ( '' === $record['error'] ) {
		unset( $record['stale'] );
	}
	update_post_meta( $id, GOEDE_HOSTING_IMAGES_META, $record );
	return $record;
}

/**
 * Makes the WebP copy of one file and keeps it only when it is smaller. JPEG: lossy at the quality setting; PNG:
 * lossless (graphics with text and sharp edges, transparency).
 *
 * @param string $source  Path of the original.
 * @param int    $quality WebP quality for JPEG.
 * @param bool   $ours    Whether a file at the copy's name may be replaced (see goede_hosting_images_convert()).
 * @return array|WP_Error array( bytes of the original, bytes of the copy or 0 when none was kept, mtime ).
 */
function goede_hosting_images_make_copy( $source, $quality, $ours = false ) {
	$target = goede_hosting_images_copy_name( $source );
	if ( ! $ours && file_exists( $target ) ) {
		/* translators: %s: file name. */
		return new WP_Error( 'goede_hosting_images_taken', sprintf( __( 'Er staat al een ander bestand met de naam %s.', 'goede-hosting' ), wp_basename( $target ) ) );
	}
	$png   = 'image/png' === wp_check_filetype( $source )['type'];
	$saved = $png ? goede_hosting_images_lossless( $source, $target ) : goede_hosting_images_lossy( $source, $target, $quality );
	if ( is_wp_error( $saved ) ) {
		return $saved;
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
 * A lossy WebP with WordPress' image editor.
 *
 * @param string $source  Original.
 * @param string $target  Copy.
 * @param int    $quality Quality.
 * @return true|WP_Error
 */
function goede_hosting_images_lossy( $source, $target, $quality ) {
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
	return true;
}

/**
 * A lossless WebP of a PNG, with Imagick or GD (WordPress' editor can't make lossless WebP).
 *
 * @param string $source Original.
 * @param string $target Copy.
 * @return true|WP_Error
 */
function goede_hosting_images_lossless( $source, $target ) {
	$failed = new WP_Error( 'goede_hosting_images_write', __( 'De WebP-kopie kon niet worden opgeslagen.', 'goede-hosting' ) );
	try {
		if ( class_exists( 'Imagick' ) && Imagick::queryFormats( 'WEBP' ) ) {
			$image = new Imagick( $source );
			$image->setImageFormat( 'webp' );
			$image->setOption( 'webp:lossless', 'true' );
			$image->setOption( 'webp:method', '4' );
			$image->stripImage();
			$ok = $image->writeImage( $target );
			$image->clear();
			return $ok ? true : $failed;
		}
	} catch ( Exception $e ) {
		return new WP_Error( 'goede_hosting_images_imagick', $e->getMessage() );
	}
	if ( function_exists( 'imagewebp' ) && function_exists( 'imagecreatefrompng' ) ) {
		$image = @imagecreatefrompng( $source ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a broken file gives false, handled below.
		if ( ! $image ) {
			return new WP_Error( 'goede_hosting_images_read', __( 'Het origineel kon niet worden gelezen.', 'goede-hosting' ) );
		}
		imagepalettetotruecolor( $image );
		imagealphablending( $image, false );
		imagesavealpha( $image, true );
		$ok = imagewebp( $image, $target, defined( 'IMG_WEBP_LOSSLESS' ) ? IMG_WEBP_LOSSLESS : 101 );
		return $ok ? true : $failed;
	}
	return new WP_Error( 'goede_hosting_images_no_webp', __( 'Deze server kan geen WebP-bestanden maken.', 'goede-hosting' ) );
}

// --- Queue (new and changed images) -------------------------------------------------------------------------------

/**
 * Puts an image in the queue and makes sure WP-Cron works through it.
 *
 * @param int $id Attachment ID.
 */
function goede_hosting_images_enqueue( $id ) {
	$queue = array_map( 'intval', (array) get_option( GOEDE_HOSTING_IMAGES_QUEUE, array() ) );
	if ( ! in_array( (int) $id, $queue, true ) ) {
		$queue[] = (int) $id;
		update_option( GOEDE_HOSTING_IMAGES_QUEUE, $queue, false );
	}
	if ( ! wp_next_scheduled( 'goede_hosting_images_drain' ) ) {
		wp_schedule_single_event( time() + 30, 'goede_hosting_images_drain' );
	}
}

/**
 * New and changed images go in the queue when WordPress saves their data (upload, edit, regenerate, media
 * replace). A new image only when "Nieuwe uploads" is on; an image that already has copies always, so its copies
 * never stay behind with an outdated picture.
 *
 * @param array $data The image's metadata.
 * @param int   $id   Attachment ID.
 * @return array The metadata, unchanged.
 */
function goede_hosting_images_on_save( $data, $id ) {
	$id = (int) $id;
	if ( ! is_array( $data ) || ! goede_hosting_images_mime_ok( get_post_mime_type( $id ) ) ) {
		return $data;
	}
	$record = goede_hosting_images_record( $id );
	if ( $record ) {
		// Its files may have changed: the copies are not served until the queue has made them again. Marked here,
		// once per change, so page views need no file checks to notice it.
		if ( empty( $record['stale'] ) ) {
			$record['stale'] = time();
			update_post_meta( $id, GOEDE_HOSTING_IMAGES_META, $record );
		}
		goede_hosting_images_enqueue( $id );
	} elseif ( goede_hosting_images_settings()['auto'] ) {
		goede_hosting_images_enqueue( $id );
	}
	return $data;
}
add_filter( 'wp_update_attachment_metadata', 'goede_hosting_images_on_save', 20, 2 );

/**
 * The cron job: converts queued images for at most ~20 seconds, then plans itself again while images are left.
 * Each image leaves the queue only after its conversion, so one that stops PHP is tried again (and counted by
 * goede_hosting_images_convert(), which gives up after a few tries).
 */
function goede_hosting_images_drain() {
	$start = microtime( true );
	while ( microtime( true ) - $start < 20 ) {
		$queue = array_values( array_map( 'intval', (array) get_option( GOEDE_HOSTING_IMAGES_QUEUE, array() ) ) );
		if ( ! $queue ) {
			return;
		}
		$id = $queue[0];
		if ( get_post( $id ) && goede_hosting_images_supported() ) {
			goede_hosting_images_convert( $id );
		}
		wp_cache_delete( GOEDE_HOSTING_IMAGES_QUEUE, 'options' ); // Uploads may have added images meanwhile.
		$queue = array_values( array_diff( array_map( 'intval', (array) get_option( GOEDE_HOSTING_IMAGES_QUEUE, array() ) ), array( $id ) ) );
		update_option( GOEDE_HOSTING_IMAGES_QUEUE, $queue, false );
	}
	if ( get_option( GOEDE_HOSTING_IMAGES_QUEUE ) && ! wp_next_scheduled( 'goede_hosting_images_drain' ) ) {
		wp_schedule_single_event( time() + 60, 'goede_hosting_images_drain' );
	}
}
add_action( 'goede_hosting_images_drain', 'goede_hosting_images_drain' );

/**
 * Events of the first test build (one per image) still planned: they go in the queue.
 *
 * @param int $id Attachment ID.
 */
function goede_hosting_images_convert_later( $id ) {
	goede_hosting_images_enqueue( (int) $id );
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
		$inside        = 0 === strpos( $path, $base . '/' ) && ! preg_match( '#/\.\.?(/|$)|%2e#i', $path );
		$found[ $url ] = '' !== $name && $inside && goede_hosting_images_mime_ok( wp_check_filetype( $name )['type'] )
			&& file_exists( goede_hosting_images_copy_name( $uploads['basedir'] . substr( $path, strlen( $base ) ) ) )
			? goede_hosting_images_copy_name( $url ) : '';
	}
	return $found[ $url ];
}

/**
 * The files of an image that have a copy (name => true). Empty while its copies are not usable: the image changed
 * since they were made (marked "stale" when WordPress saved it; the queue makes new ones), or the copy of its full
 * size is not on disk (a site moved or restored without its .webp files). One file check per image per request.
 *
 * @param int $id Attachment ID.
 * @return array
 */
function goede_hosting_images_copies( $id ) {
	$record = goede_hosting_images_record( $id );
	if ( ! empty( $record['stale'] ) ) {
		return array();
	}
	$names = array();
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
	if ( false === $dimensions && preg_match( '/\.(jpe?g|jpe|png)\.webp(?:[?#].*)?$/i', (string) $image_src ) ) {
		$original = (string) preg_replace( '/\.webp(?=[?#]|$)/i', '', (string) $image_src, 1 );
		return wp_image_src_get_dimensions( $original, $image_meta, $id );
	}
	return $dimensions;
}
add_filter( 'wp_image_src_get_dimensions', 'goede_hosting_images_filter_dimensions', 10, 4 );

// --- Counts and batches (the module's page) -----------------------------------------------------------------------

/**
 * The SQL condition for the images this module handles (JPEG and PNG in the media library, not in the trash).
 *
 * @param string $alias Alias of the posts table.
 * @return string
 */
function goede_hosting_images_where( $alias ) {
	return "{$alias}.post_type = 'attachment' AND {$alias}.post_status = 'inherit' AND {$alias}.post_mime_type IN ('image/jpeg', 'image/png')";
}

/**
 * IDs of images without a record (never converted), newest first.
 *
 * @param int $limit How many.
 * @return int[]
 */
function goede_hosting_images_todo( $limit ) {
	global $wpdb;
	$where = goede_hosting_images_where( 'p' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a fixed condition; the module's own page, in batches.
	return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE {$where} AND m.meta_id IS NULL ORDER BY p.ID DESC LIMIT %d", GOEDE_HOSTING_IMAGES_META, $limit ) ) );
}

/**
 * The counts: images, done (with a record), to do.
 *
 * @return array{images: int, done: int, todo: int}
 */
function goede_hosting_images_counts() {
	global $wpdb;
	$where  = goede_hosting_images_where( 'p' );
	$images = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} p WHERE {$where}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a fixed condition; a count for the module's own page.
	$done   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE {$where}", GOEDE_HOSTING_IMAGES_META ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above.
	return array(
		'images' => $images,
		'done'   => $done,
		'todo'   => max( 0, $images - $done ),
	);
}

/**
 * Records in chunks, ordered by attachment ID: attachment ID => record.
 *
 * @param int $after Only IDs above this one.
 * @param int $limit How many.
 * @return array
 */
function goede_hosting_images_records( $after = 0, $limit = 500 ) {
	global $wpdb;
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id > %d ORDER BY post_id LIMIT %d", GOEDE_HOSTING_IMAGES_META, (int) $after, (int) $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own page, in chunks.
	$out  = array();
	foreach ( (array) $rows as $row ) {
		$record = maybe_unserialize( $row['meta_value'] );
		if ( is_array( $record ) ) {
			$out[ (int) $row['post_id'] ] = $record;
		}
	}
	return $out;
}

/**
 * Whether a record counts as failed: an error, or a conversion that never finished.
 *
 * @param array $record Record.
 * @return bool
 */
function goede_hosting_images_is_failed( $record ) {
	return '' !== (string) ( $record['error'] ?? '' ) || goede_hosting_images_stalled( $record );
}

/**
 * IDs of images whose conversion failed or never finished.
 *
 * @param int $limit Most IDs.
 * @return int[]
 */
function goede_hosting_images_failed( $limit = 1000 ) {
	$ids   = array();
	$after = 0;
	do {
		$chunk = goede_hosting_images_records( $after, 500 );
		foreach ( $chunk as $id => $record ) {
			$after = $id;
			if ( goede_hosting_images_is_failed( $record ) ) {
				$ids[] = $id;
			}
		}
		$more = 500 === count( $chunk ) && count( $ids ) < $limit;
	} while ( $more );
	return array_slice( $ids, 0, $limit );
}

/**
 * The numbers for the module's page: images, done, to do, errors, copies made with another quality, and the bytes
 * saved. Reads the records in chunks.
 *
 * @return array
 */
function goede_hosting_images_status() {
	$status  = array_merge(
		goede_hosting_images_counts(),
		array(
			'from'    => 0,
			'to'      => 0,
			'copies'  => 0,
			'skipped' => 0,
			'errors'  => 0,
			'other_q' => 0,
		)
	);
	$quality = goede_hosting_images_settings()['quality'];
	$after   = 0;
	do {
		$chunk = goede_hosting_images_records( $after, 500 );
		foreach ( goede_hosting_images_totals( $chunk ) as $key => $value ) {
			$status[ $key ] += $value;
		}
		foreach ( $chunk as $id => $record ) {
			$after              = $id;
			$status['errors']  += goede_hosting_images_is_failed( $record ) ? 1 : 0;
			$status['other_q'] += (int) ( $record['q'] ?? $quality ) !== $quality ? 1 : 0;
		}
		$more = 500 === count( $chunk );
	} while ( $more );
	return $status;
}

/**
 * REST route for the batches: POST goede-hosting/v1/images/batch with action
 * - "convert": copies for the next images without a record;
 * - "retry": images whose conversion failed (skip: the IDs already tried in this run);
 * - "redo": every image's copies made again, in ID order (after: the last ID done), e.g. after a quality change;
 * - "remove": remove all copies and records.
 * Each call stops after a few seconds, so a shared server isn't strained; the page calls it until nothing is
 * left, with a pause in between.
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
					'enum'     => array( 'convert', 'retry', 'redo', 'remove' ),
					'required' => true,
				),
				'skip'   => array(
					'type'    => 'array',
					'items'   => array( 'type' => 'integer' ),
					'default' => array(),
				),
				'after'  => array(
					'type'    => 'integer',
					'default' => 0,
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
	global $wpdb;
	$action = (string) $request['action'];
	if ( 'remove' !== $action && ! goede_hosting_images_supported() ) {
		return new WP_Error( 'goede_hosting_images_no_webp', __( 'Deze server kan geen WebP-bestanden maken.', 'goede-hosting' ), array( 'status' => 400 ) );
	}
	$skip  = array_map( 'intval', (array) $request['skip'] );
	$after = (int) $request['after'];
	if ( 'remove' === $action ) {
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT 50", GOEDE_HOSTING_IMAGES_META ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the module's own page, in batches.
	} elseif ( 'retry' === $action ) {
		$ids = array_slice( array_values( array_diff( goede_hosting_images_failed(), $skip ) ), 0, 10 );
	} elseif ( 'redo' === $action ) {
		$ids = array_keys( goede_hosting_images_records( $after, 10 ) );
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
			$record = goede_hosting_images_convert(
				$id,
				array(
					'redo'  => 'redo' === $action,
					'retry' => 'convert' !== $action,
				)
			);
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
	$last = $done ? max( $done ) : $after;
	if ( 'remove' === $action ) {
		$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", GOEDE_HOSTING_IMAGES_META ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a count for the module's own page.
	} elseif ( 'retry' === $action ) {
		$left = count( array_diff( goede_hosting_images_failed(), $skip, $done ) );
	} elseif ( 'redo' === $action ) {
		$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id > %d", GOEDE_HOSTING_IMAGES_META, $last ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a count for the module's own page.
	} else {
		$left = goede_hosting_images_counts()['todo'];
	}
	return rest_ensure_response(
		array(
			'handled' => count( $done ),
			'ids'     => $done,
			'last'    => $last,
			'left'    => $left,
			'errors'  => $errors,
		)
	);
}

if ( is_admin() ) {
	require_once __DIR__ . '/admin.php';
}
