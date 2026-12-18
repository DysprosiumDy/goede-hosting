<?php
/**
 * Afbeeldingen: the pure parts (no WordPress calls), so they can be tested on their own.
 *
 * A WebP copy sits next to the file it was made from, with ".webp" added to the whole name
 * (photo-300x200.jpg → photo-300x200.jpg.webp): it can never clash with another upload, and the
 * address still contains the original name, which WordPress uses to match srcset sizes.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * The path or address of the WebP copy of a file (a query string or fragment stays at the end).
 *
 * @param string $file Path or URL of the original.
 * @return string
 */
function goede_hosting_images_copy_name( $file ) {
	return (string) preg_replace( '/^([^?#]+)/', '$1.webp', (string) $file, 1 );
}

/**
 * Whether files of this type get a WebP copy: photos (JPEG) and PNG. GIFs may be animated and are left
 * alone, as are formats that are already light (WebP, AVIF) and SVG.
 *
 * @param string $mime MIME type.
 * @return bool
 */
function goede_hosting_images_mime_ok( $mime ) {
	return in_array( strtolower( (string) $mime ), array( 'image/jpeg', 'image/png' ), true );
}

/**
 * Replaces the addresses in an <img> tag's src and srcset by their WebP copies, where there is one.
 *
 * @param string   $tag    The <img> tag.
 * @param callable $lookup Gets an address, returns the WebP address or '' when there is no copy.
 * @return string
 */
function goede_hosting_images_swap_tag( $tag, $lookup ) {
	return (string) preg_replace_callback(
		'/(\s)(src|srcset)=(["\'])(.*?)\3/i',
		function ( $m ) use ( $lookup ) {
			if ( 'src' === strtolower( $m[2] ) ) {
				$value = goede_hosting_images_swap_url( $m[4], $lookup );
			} else {
				$parts = array();
				foreach ( explode( ',', $m[4] ) as $part ) {
					$bits    = preg_split( '/\s+/', trim( $part ), 2 );
					$parts[] = goede_hosting_images_swap_url( $bits[0], $lookup ) . ( isset( $bits[1] ) ? ' ' . $bits[1] : '' );
				}
				$value = implode( ', ', $parts );
			}
			return $m[1] . $m[2] . '=' . $m[3] . $value . $m[3];
		},
		(string) $tag
	);
}

/**
 * One address through the lookup: the WebP address, or the address as it was.
 *
 * @param string   $url    Address.
 * @param callable $lookup See goede_hosting_images_swap_tag().
 * @return string
 */
function goede_hosting_images_swap_url( $url, $lookup ) {
	$webp = '' === $url ? '' : (string) call_user_func( $lookup, $url );
	return '' !== $webp ? $webp : $url;
}

/**
 * The bytes saved by the copies of one or more images.
 *
 * @param array $records Records as stored per image: array( 'files' => array( name => array( from, to ) ) ).
 *                       A "to" of 0 means no copy was kept (the WebP was not smaller).
 * @return array from (bytes of the originals that have a copy), to (bytes of those copies), copies, skipped.
 */
function goede_hosting_images_totals( $records ) {
	$sum = array(
		'from'    => 0,
		'to'      => 0,
		'copies'  => 0,
		'skipped' => 0,
	);
	foreach ( $records as $record ) {
		foreach ( (array) ( $record['files'] ?? array() ) as $sizes ) {
			if ( empty( $sizes[1] ) ) {
				++$sum['skipped'];
				continue;
			}
			$sum['from'] += (int) $sizes[0];
			$sum['to']   += (int) $sizes[1];
			++$sum['copies'];
		}
	}
	return $sum;
}
