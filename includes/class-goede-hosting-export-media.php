<?php
/**
 * Content export: the images used in the exported pages.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/**
 * The images used in the exported pages: which ones, under which file name, and
 * the markup with their URLs and IDs replaced by media tokens.
 */
class Goede_Hosting_Export_Media {

	/**
	 * Attachment ID => package file name.
	 *
	 * @var array<int, string>
	 */
	private $names = array();

	/**
	 * Package file name => manifest entry.
	 *
	 * @var array<string, array>
	 */
	private $entries = array();

	/**
	 * Package file name => path on disk.
	 *
	 * @var array<string, string>
	 */
	private $paths = array();

	/**
	 * Attachments that were used but are not exported (type or file missing), with why.
	 *
	 * @var array<int, string>
	 */
	private $skipped = array();

	/**
	 * Replaces image URLs and IDs in block markup by media tokens.
	 *
	 * @param string $content Block markup.
	 * @return string
	 */
	public function tokenise( $content ) {
		// IDs in block attributes ("imageId":12, "id":12) and core image classes (wp-image-12).
		$content = (string) preg_replace_callback(
			'/"((?:[A-Za-z][A-Za-z0-9]*I|i)d)":(\d+)/',
			function ( $m ) {
				$name = $this->name( (int) $m[2] );
				return '' !== $name ? '"' . $m[1] . '":"{{media-id:' . $name . '}}"' : $m[0];
			},
			$content
		);
		$content = (string) preg_replace_callback(
			'/\bwp-image-(\d+)\b/',
			function ( $m ) {
				$name = $this->name( (int) $m[1] );
				return '' !== $name ? 'wp-image-{{media-id:' . $name . '}}' : $m[0];
			},
			$content
		);
		// Full-size URLs of uploads (sized variants stay as they are).
		$uploads = wp_get_upload_dir();
		$base    = preg_quote( set_url_scheme( $uploads['baseurl'], 'https' ), '#' );
		$base    = str_replace( 'https\:', 'https?\:', $base );
		return (string) preg_replace_callback(
			'#' . $base . '/[^"\'\s<>)\\\\]+#',
			function ( $m ) {
				$id   = attachment_url_to_postid( $m[0] );
				$name = $id ? $this->name( $id ) : '';
				return '' !== $name && wp_get_attachment_url( $id ) === $m[0] ? '{{media:' . $name . '}}' : $m[0];
			},
			$content
		);
	}

	/**
	 * The package file name of an attachment, '' when it is not an exportable image.
	 *
	 * @param int $id Attachment ID.
	 * @return string
	 */
	private function name( $id ) {
		if ( isset( $this->names[ $id ] ) ) {
			return $this->names[ $id ];
		}
		$this->names[ $id ] = '';
		$post               = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return ''; // Not an attachment: an ID of something else.
		}
		$path = function_exists( 'wp_get_original_image_path' ) ? wp_get_original_image_path( $id ) : false;
		$path = $path ? $path : get_attached_file( $id );
		$ext  = strtolower( (string) pathinfo( (string) $path, PATHINFO_EXTENSION ) );
		if ( ! $path || ! is_readable( $path ) ) {
			$this->skipped[ $id ] = __( 'bestand ontbreekt', 'goede-hosting' );
			return '';
		}
		if ( ! isset( goede_hosting_importer_media_types()[ $ext ] ) ) {
			$this->skipped[ $id ] = __( 'geen afbeelding die een pakket kan bevatten', 'goede-hosting' );
			return '';
		}
		$name = $this->file_name( $id, (string) $path, $ext );
		$hash = sha1_file( $path );
		if ( $hash && '' === (string) get_post_meta( $id, '_goedehosting_import_hash', true ) ) {
			update_post_meta( $id, '_goedehosting_import_hash', $hash ); // So an import of this export finds it.
		}
		$entry = array( 'file' => $name );
		$alt   = (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
		if ( '' !== $alt ) {
			$entry['alt'] = $alt;
		}
		if ( '' !== $post->post_title ) {
			$entry['title'] = wp_specialchars_decode( $post->post_title, ENT_QUOTES );
		}
		$this->names[ $id ]     = $name;
		$this->entries[ $name ] = $entry;
		$this->paths[ $name ]   = (string) $path;
		return $name;
	}

	/**
	 * A file name the importer accepts: the name it was imported with, else the
	 * file's own name, made safe and unique.
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $path File path.
	 * @param string $ext  Extension.
	 * @return string
	 */
	private function file_name( $id, $path, $ext ) {
		$name = (string) get_post_meta( $id, '_goedehosting_import_file', true );
		if ( ! goede_hosting_importer_valid_name( $name, array( $ext ) ) || isset( $this->entries[ $name ] ) ) {
			$stem = (string) preg_replace( '/[^A-Za-z0-9_-]+/', '-', pathinfo( $path, PATHINFO_FILENAME ) );
			$stem = trim( substr( $stem, 0, 80 ), '-_' );
			$stem = preg_match( '/^[A-Za-z0-9]/', $stem ) ? $stem : 'media-' . $id;
			$name = $stem . '.' . $ext;
			for ( $i = 2; isset( $this->entries[ $name ] ); $i++ ) {
				$name = $stem . '-' . $i . '.' . $ext;
			}
		}
		return $name;
	}

	/**
	 * Manifest entries.
	 *
	 * @return array[]
	 */
	public function manifest() {
		return array_values( $this->entries );
	}

	/**
	 * Package file name => path.
	 *
	 * @return array<string, string>
	 */
	public function files() {
		return $this->paths;
	}

	/**
	 * Attachments not exported: ID => reason.
	 *
	 * @return array<int, string>
	 */
	public function skipped() {
		return $this->skipped;
	}
}
