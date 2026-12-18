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
				// Candidates are separated by a comma and white space; an address itself may contain a comma
				// (image services such as "…/w_300,h_200/a.jpg"), so a comma alone does not split.
				$value = (string) preg_replace_callback(
					'/(^|,\s+)(\S+)/',
					function ( $c ) use ( $lookup ) {
						return $c[1] . goede_hosting_images_swap_url( $c[2], $lookup );
					},
					$m[4]
				);
			}
			return $value === $m[4] ? $m[0] : $m[1] . $m[2] . '=' . $m[3] . $value . $m[3];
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
 * Whether a file needs a (new) WebP copy, from its entry in the image's record.
 *
 * @param array|null $entry       The entry: array( bytes of the original, bytes of the copy or 0, mtime of the
 *                                original ), or null when there is none.
 * @param int        $size        Bytes of the original now.
 * @param int        $mtime       Modification time of the original now.
 * @param bool       $copy_exists Whether the copy is on disk.
 * @return bool
 */
function goede_hosting_images_needs_copy( $entry, $size, $mtime, $copy_exists ) {
	if ( ! is_array( $entry ) ) {
		return true;
	}
	// The original was replaced under the same name (Enable Media Replace, regenerated sizes).
	if ( (int) $entry[0] !== (int) $size || ( isset( $entry[2] ) && (int) $entry[2] !== (int) $mtime ) ) {
		return true;
	}
	return ! empty( $entry[1] ) && ! $copy_exists;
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
