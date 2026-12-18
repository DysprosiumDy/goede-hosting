<?php
/**
 * Afbeeldingen: the parts that always run, also while the module is off.
 *
 * - A deleted image takes its WebP copies with it (copies made while the module was on would otherwise stay on
 *   disk after the module was switched off), and so does an image changed while the module is off (its copies
 *   would show the old picture once the module is on again).
 * - Uninstalling the plugin removes all copies (uninstall.php).
 * - Uploads can't take the name of a WebP copy: "foto.jpg.webp" becomes "foto-jpg.webp", so an upload never
 *   collides with (or is overwritten as) the copy of another image.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/lib.php';

/** Post meta with an image's record: v, q (quality), files (name => array( bytes before, bytes after, mtime )), old, error, busy, tries. */
const GOEDE_HOSTING_IMAGES_META = '_goede_hosting_webp';

/** Option with the IDs of images waiting for conversion by WP-Cron (not autoloaded). */
const GOEDE_HOSTING_IMAGES_QUEUE = 'goede_hosting_images_queue';

/**
 * The record of an image (empty array when it has none).
 *
 * @param int $id Attachment ID.
 * @return array
 */
function goede_hosting_images_record( $id ) {
	$record = get_post_meta( (int) $id, GOEDE_HOSTING_IMAGES_META, true );
	return is_array( $record ) ? $record : array();
}

/**
 * The folder of an image's files, only when it is inside the uploads folder.
 *
 * @param int $id Attachment ID.
 * @return string '' when unknown or outside the uploads folder.
 */
function goede_hosting_images_dir( $id ) {
	$file = get_attached_file( (int) $id, true );
	if ( ! $file ) {
		return '';
	}
	$dir     = realpath( dirname( $file ) );
	$uploads = realpath( wp_get_upload_dir()['basedir'] );
	if ( ! $dir || ! $uploads || ( $dir !== $uploads && 0 !== strpos( $dir, $uploads . DIRECTORY_SEPARATOR ) ) ) {
		return '';
	}
	return $dir;
}

/**
 * Deletes the WebP copies of an image (current and older file names) and its record.
 *
 * @param int $id Attachment ID.
 */
function goede_hosting_images_delete_copies( $id ) {
	$record = goede_hosting_images_record( $id );
	$dir    = goede_hosting_images_dir( $id );
	if ( '' !== $dir ) {
		$names = array_merge( array_keys( (array) ( $record['files'] ?? array() ) ), array_keys( (array) ( $record['old'] ?? array() ) ) );
		foreach ( $names as $name ) {
			$copy = goede_hosting_images_copy_name( $dir . '/' . wp_basename( (string) $name ) );
			// Never another media item's own .webp file that happens to have a copy's name.
			if ( file_exists( $copy ) && in_array( goede_hosting_images_file_owner( $copy ), array( 0, (int) $id ), true ) ) {
				wp_delete_file( $copy );
			}
		}
	}
	delete_post_meta( (int) $id, GOEDE_HOSTING_IMAGES_META );
}

/**
 * A deleted image takes its copies with it.
 *
 * @param int $id Attachment ID.
 */
function goede_hosting_images_on_delete( $id ) {
	if ( goede_hosting_images_record( $id ) ) {
		goede_hosting_images_delete_copies( $id );
	}
}
add_action( 'delete_attachment', 'goede_hosting_images_on_delete' );

/**
 * An image changed while the module is off (edited, regenerated, replaced): its copies would be outdated, so they
 * go. With the module on, the module queues a new conversion instead.
 *
 * @param array $data The image's metadata.
 * @param int   $id   Attachment ID.
 * @return array The metadata, unchanged.
 */
function goede_hosting_images_on_change( $data, $id ) {
	if ( ! function_exists( 'goede_hosting_images_convert' ) && goede_hosting_images_record( $id ) ) {
		goede_hosting_images_delete_copies( $id );
	}
	return $data;
}
add_filter( 'wp_update_attachment_metadata', 'goede_hosting_images_on_change', 20, 2 );

/**
 * The media item that owns a file in the uploads folder (an upload of that exact name), or 0.
 *
 * @param string $path Path of the file.
 * @return int Attachment ID.
 */
function goede_hosting_images_file_owner( $path ) {
	global $wpdb;
	$base = realpath( wp_get_upload_dir()['basedir'] );
	$base = $base ? trailingslashit( wp_normalize_path( $base ) ) : '';
	$path = wp_normalize_path( (string) $path );
	if ( '' === $base || 0 !== strpos( $path, $base ) ) {
		return 0;
	}
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1", substr( $path, strlen( $base ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one lookup per new copy.
}

/**
 * Removes every WebP copy, record and setting of the module (uninstall.php).
 */
function goede_hosting_images_uninstall() {
	global $wpdb;
	do {
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id > 0 LIMIT 200", GOEDE_HOSTING_IMAGES_META ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall.
		foreach ( $ids as $id ) {
			goede_hosting_images_delete_copies( $id );
		}
	} while ( $ids );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s", GOEDE_HOSTING_IMAGES_META ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- rows without a post (post_id 0), which delete_post_meta() can't reach.
	delete_option( 'goede_hosting_images' );
	delete_option( 'goede_hosting_images_urls' );
	delete_option( GOEDE_HOSTING_IMAGES_QUEUE );
	goede_hosting_images_deactivate();
}

/**
 * An uploaded file may not end in ".jpg.webp" (or .jpeg/.png/.gif .webp): that is the name of a WebP copy.
 *
 * @param string $name File name.
 * @return string
 */
function goede_hosting_images_upload_name( $name ) {
	return (string) preg_replace( '/\.(jpe?g|jpe|png|gif)(\.webp)$/i', '-$1$2', (string) $name );
}
add_filter( 'sanitize_file_name', 'goede_hosting_images_upload_name', 20 );

/**
 * Plugin deactivation: no conversions left waiting.
 */
function goede_hosting_images_deactivate() {
	wp_unschedule_hook( 'goede_hosting_images_convert_later' );
	wp_unschedule_hook( 'goede_hosting_images_drain' );
}
add_action( 'goede_hosting_deactivate', 'goede_hosting_images_deactivate' );
