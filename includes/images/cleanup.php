<?php
/**
 * Afbeeldingen: the parts that always run, also while the module is off.
 *
 * - A deleted image takes its WebP copies with it (copies made while the module was on would otherwise stay on
 *   disk after the module was switched off).
 * - Uploads can't take the name of a WebP copy: "foto.jpg.webp" becomes "foto-jpg.webp", so an upload never
 *   collides with (or is overwritten as) the copy of another image.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/lib.php';

/** Post meta with an image's record: v, q (quality), files (name => array( bytes before, bytes after, mtime )), old, error, busy. */
const GOEDE_HOSTING_IMAGES_META = '_goede_hosting_webp';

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
			if ( file_exists( $copy ) ) {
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
 * An uploaded file may not end in ".jpg.webp" (or .jpeg/.png/.gif .webp): that is the name of a WebP copy.
 *
 * @param string $name File name.
 * @return string
 */
function goede_hosting_images_upload_name( $name ) {
	return (string) preg_replace( '/\.(jpe?g|png|gif)(\.webp)$/i', '-$1$2', (string) $name );
}
add_filter( 'sanitize_file_name', 'goede_hosting_images_upload_name', 20 );

/**
 * Plugin deactivation: no conversions left waiting.
 */
function goede_hosting_images_deactivate() {
	wp_unschedule_hook( 'goede_hosting_images_convert_later' );
}
add_action( 'goede_hosting_deactivate', 'goede_hosting_images_deactivate' );
