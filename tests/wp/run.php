<?php
/**
 * Integration tests in a real WordPress (WordPress Playground): the change file importer (apply, undo) and
 * the module Afbeeldingen (conversion, serving, retry, cleanup). See README, Development, for the command.
 *
 * @package GoedeHosting
 */

// phpcs:disable -- a test script, run by hand in Playground.

require '/wordpress/wp-load.php';
ini_set( 'display_errors', '1' );
require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/media.php';

$passed = 0;
$failed = 0;
function check( $name, $actual, $expected ) {
	global $passed, $failed;
	if ( $actual === $expected ) {
		++$passed;
		echo "ok    $name\n";
		return;
	}
	++$failed;
	echo "FAIL  $name\n  expected: " . var_export( $expected, true ) . "\n  actual:   " . var_export( $actual, true ) . "\n";
}

wp_set_current_user( 1 );
foreach ( array( 'images', 'seo-redirects', 'seo' ) as $module ) {
	if ( ! goede_hosting_module_active( $module ) ) {
		echo "Module $module is off: run with tests/wp/blueprint.json.\n";
		exit( 1 );
	}
}

/**
 * A test photo (JPEG, quality 95, gradients and shapes) uploaded to the media library.
 */
function gh_test_upload( $name, $width = 1800, $height = 1200 ) {
	$img = imagecreatetruecolor( $width, $height );
	for ( $y = 0; $y < $height; $y += 4 ) {
		imagefilledrectangle( $img, 0, $y, $width, $y + 3, imagecolorallocate( $img, (int) ( 255 * $y / $height ), 120, (int) ( 255 - 255 * $y / $height ) ) );
	}
	for ( $i = 0; $i < 40; $i++ ) {
		imagefilledellipse( $img, ( $i * 137 ) % $width, ( $i * 89 ) % $height, 120, 80, imagecolorallocate( $img, ( $i * 50 ) % 255, ( $i * 30 ) % 255, ( $i * 70 ) % 255 ) );
	}
	$tmp = get_temp_dir() . $name;
	imagejpeg( $img, $tmp, 95 );
	return media_handle_sideload( array( 'name' => $name, 'tmp_name' => $tmp ), 0 );
}

// =================================================================================================
// Afbeeldingen
// =================================================================================================
update_option( GOEDE_HOSTING_IMAGES_OPTION, array( 'quality' => 80, 'auto' => true ) );
check( 'images: server can make WebP', goede_hosting_images_supported(), true );
$batch = function ( $action, $extra = array() ) {
	$req = new WP_REST_Request( 'POST', '/goede-hosting/v1/images/batch' );
	$req->set_param( 'action', $action );
	foreach ( $extra as $key => $value ) {
		$req->set_param( $key, $value );
	}
	return rest_do_request( $req )->get_data();
};

// Upload: the image is queued, not converted during the upload; the cron job converts it.
$id  = gh_test_upload( 'gh-test-foto.jpg' );
$dir = dirname( get_attached_file( $id ) );
check( 'images: upload makes no copy itself', goede_hosting_images_record( $id ), array() );
check( 'images: upload queues the image once and plans the cron job', array( get_option( GOEDE_HOSTING_IMAGES_QUEUE ), (bool) wp_next_scheduled( 'goede_hosting_images_drain' ) ), array( array( $id ), true ) );
do_action( 'goede_hosting_images_drain' );
$record = goede_hosting_images_record( $id );
$copies = array_filter( $record['files'], fn( $f ) => $f[1] > 0 );
check( 'images: cron job made copies of every size and emptied the queue', array( count( $record['files'] ) >= 4 && count( $copies ) === count( glob( "$dir/gh-test-foto*.webp" ) ), get_option( GOEDE_HOSTING_IMAGES_QUEUE ) ), array( true, array() ) );
check( 'images: no error, not busy', array( $record['error'], isset( $record['busy'] ) ), array( '', false ) );

// Serving.
$html = wp_get_attachment_image( $id, 'large' );
check( 'images: front end gets WebP in src and srcset', preg_match_all( '/\.jpe?g\.webp/', $html ) >= 2 && ! preg_match( '/\.jpe?g[ "]/', $html ), true );
check( 'images: dimensions of a WebP address', wp_image_src_get_dimensions( wp_get_attachment_image_url( $id, 'medium' ), wp_get_attachment_metadata( $id ), $id ) !== false, true );
add_filter( 'wp_doing_cron', '__return_true' );
check( 'images: cron keeps the originals', str_ends_with( (string) wp_get_attachment_image_url( $id, 'large' ), '.jpg' ), true );
remove_filter( 'wp_doing_cron', '__return_true' );
add_filter( 'goede_hosting_images_serve_webp', '__return_false' );
$medium = wp_get_attachment_image_url( $id, 'medium' );
remove_filter( 'goede_hosting_images_serve_webp', '__return_false' );
$tag    = apply_filters( 'wp_content_img_tag', '<img src="' . $medium . '" alt="">', 'the_content', 0 );
check( 'images: content image without its ID gets the WebP via a lookup', str_contains( $tag, '.jpg.webp' ), true );
do_action( 'shutdown' );
$rel = substr( (string) wp_parse_url( $medium, PHP_URL_PATH ), strlen( (string) wp_parse_url( wp_get_upload_dir()['baseurl'], PHP_URL_PATH ) ) + 1 );
check( 'images: the lookup is remembered for the next page view', (int) ( get_option( 'goede_hosting_images_urls' )[ $rel ] ?? 0 ), $id );

// A replaced original: never the outdated copy, and a new copy even with "Nieuwe uploads" off.
update_option( GOEDE_HOSTING_IMAGES_OPTION, array( 'quality' => 80, 'auto' => false ) );
$idr = gh_test_upload( 'gh-test-vervangen.jpg', 900, 600 );
goede_hosting_images_convert( $idr );
$full = get_attached_file( $idr );
$name = wp_basename( $full );
$img  = imagecreatefromjpeg( $full );
imagefilledrectangle( $img, 0, 0, 400, 400, imagecolorallocate( $img, 255, 255, 255 ) );
imagejpeg( $img, $full, 90 );
touch( $full, time() + 5 );
clearstatcache();
wp_update_attachment_metadata( $idr, wp_get_attachment_metadata( $idr ) );
check( 'images: replaced original: the original is served until there is a new copy', str_ends_with( (string) wp_get_attachment_image_url( $idr, 'full' ), '.jpg' ), true );
check( 'images: replaced original is queued with "Nieuwe uploads" off', in_array( $idr, (array) get_option( GOEDE_HOSTING_IMAGES_QUEUE ), true ), true );
do_action( 'goede_hosting_images_drain' );
check( 'images: replaced original gets a new copy, no longer stale', array( goede_hosting_images_record( $idr )['files'][ $name ][0], isset( goede_hosting_images_record( $idr )['stale'] ) ), array( filesize( $full ), false ) );

// Changed again while it is converted: stays marked, and the queue does it once more.
$once   = false;
$change = function ( $editors ) use ( &$once, $idr ) {
	if ( ! $once ) {
		$once = true;
		goede_hosting_images_on_save( wp_get_attachment_metadata( $idr ), $idr );
	}
	return $editors;
};
add_filter( 'wp_image_editors', $change );
$again = goede_hosting_images_convert( $idr, array( 'redo' => true ) );
remove_filter( 'wp_image_editors', $change );
check( 'images: changed during the conversion: still marked, converted again', array( ! empty( $again['stale'] ), ! empty( $again['again'] ), in_array( $idr, (array) get_option( GOEDE_HOSTING_IMAGES_QUEUE ), true ) ), array( true, true, true ) );
check( 'images: and its outdated copies are not served meanwhile', str_ends_with( (string) wp_get_attachment_image_url( $idr, 'full' ), '.jpg' ), true );
do_action( 'goede_hosting_images_drain' );
check( 'images: the queue made it up to date', array( isset( goede_hosting_images_record( $idr )['stale'] ), get_option( GOEDE_HOSTING_IMAGES_QUEUE ) ), array( false, array() ) );

// The queue's next run is planned before converting, so PHP stopping on an image doesn't stop the queue.
wp_clear_scheduled_hook( 'goede_hosting_images_drain' );
update_option( GOEDE_HOSTING_IMAGES_QUEUE, array( $idr ), false );
$crash = function ( $meta_id, $post_id, $key, $value ) {
	if ( GOEDE_HOSTING_IMAGES_META === $key && ! empty( $value['busy'] ) ) {
		throw new RuntimeException( 'PHP stopt' ); // Right after the image was marked busy.
	}
};
add_action( 'updated_post_meta', $crash, 20, 4 );
try {
	goede_hosting_images_drain();
} catch ( RuntimeException $e ) {
	unset( $e );
}
remove_action( 'updated_post_meta', $crash, 20 );
check( 'images: a crash leaves the next run planned', (bool) wp_next_scheduled( 'goede_hosting_images_drain' ), true );
check( 'images: and the image busy, so the next run counts a try', ! empty( goede_hosting_images_record( $idr )['busy'] ), true );
check( 'images: while another request may still convert it, it is left alone', is_wp_error( goede_hosting_images_convert( $idr ) ), true );
$rec = goede_hosting_images_record( $idr );
update_post_meta( $idr, GOEDE_HOSTING_IMAGES_META, array_merge( $rec, array( 'busy' => time() - 300 ) ) );
do_action( 'goede_hosting_images_drain' );
check( 'images: the next run converts it', array( isset( goede_hosting_images_record( $idr )['busy'] ), goede_hosting_images_record( $idr )['error'] ), array( false, '' ) );

// A size file that went missing doesn't keep the image's other copies away.
$meta  = wp_get_attachment_metadata( $idr );
$thumb = dirname( get_attached_file( $idr ) ) . '/' . $meta['sizes']['thumbnail']['file'];
wp_delete_file( $thumb );
wp_delete_file( goede_hosting_images_copy_name( $thumb ) );
wp_update_attachment_metadata( $idr, $meta );
do_action( 'goede_hosting_images_drain' );
check( 'images: missing size: error, but the other copies are served', array( str_starts_with( goede_hosting_images_record( $idr )['error'], 'Bestand ontbreekt' ), str_ends_with( (string) wp_get_attachment_image_url( $idr, 'medium' ), '.webp' ) ), array( true, true ) );
update_option( GOEDE_HOSTING_IMAGES_OPTION, array( 'quality' => 80, 'auto' => true ) );

// A conversion that never finished: retried twice by the queue, then left alone until retried by hand.
$stuck = goede_hosting_images_record( $id );
update_post_meta( $id, GOEDE_HOSTING_IMAGES_META, array_merge( $stuck, array( 'busy' => time() - 300, 'tries' => 1 ) ) );
$given_up = goede_hosting_images_convert( $id );
check( 'images: an image that keeps stopping PHP is given up', str_starts_with( $given_up['error'], 'Afgebroken' ), true );
check( 'images: and counts as failed', in_array( $id, goede_hosting_images_failed(), true ), true );
$res = $batch( 'retry' );
check( 'images: retry batch handles it', array( in_array( $id, $res['ids'], true ), $res['left'] ), array( true, 0 ) );
check( 'images: no longer failed', in_array( $id, goede_hosting_images_failed(), true ), false );
update_post_meta( $id, GOEDE_HOSTING_IMAGES_META, array_merge( goede_hosting_images_record( $id ), array( 'busy' => time() - 300, 'tries' => 0 ) ) );
$res = $batch( 'redo', array( 'after' => $id - 1 ) );
check( 'images: a redo also counts a try when PHP stopped on the image', goede_hosting_images_record( $id )['error'], '' );

// A missing original file.
$id2 = gh_test_upload( 'gh-test-weg.jpg', 900, 600 );
wp_delete_file( get_attached_file( $id2 ) );
$record2 = goede_hosting_images_convert( $id2 );
check( 'images: missing file reported', str_starts_with( $record2['error'], 'Bestand ontbreekt' ), true );

// A PNG gets a lossless copy.
$png = imagecreatetruecolor( 600, 400 );
imagefilledrectangle( $png, 0, 0, 600, 400, imagecolorallocate( $png, 255, 255, 255 ) );
for ( $i = 0; $i < 20; $i++ ) {
	imagestring( $png, 5, 10, 10 + 18 * $i, 'Logo en tekst ' . $i, imagecolorallocate( $png, 20, 40, 160 ) );
}
$tmp = get_temp_dir() . 'gh-test-logo.png';
imagepng( $png, $tmp );
$idp = media_handle_sideload( array( 'name' => 'gh-test-logo.png', 'tmp_name' => $tmp ), 0 );
goede_hosting_images_convert( $idp );
$copy = goede_hosting_images_copy_name( get_attached_file( $idp ) );
check( 'images: PNG copy is lossless WebP (VP8L), without a quality', array( file_exists( $copy ) ? substr( (string) file_get_contents( $copy ), 12, 4 ) : 'geen kopie', isset( goede_hosting_images_record( $idp )['q'] ) ), array( 'VP8L', false ) );

// A copy whose record was lost is recognised as ours.
delete_post_meta( $idr, GOEDE_HOSTING_IMAGES_META );
check( 'images: copy without record is remade, not refused', str_starts_with( goede_hosting_images_convert( $idr )['error'], 'Er staat al' ), false );

// Another media item's own .webp file at a copy's name: never overwritten or deleted, also when the record knows
// the name.
$taken = goede_hosting_images_copy_name( get_attached_file( $id3 = gh_test_upload( 'gh-test-bezet.jpg', 900, 600 ) ) );
goede_hosting_images_convert( $id3 );
$other = wp_insert_attachment( array( 'post_mime_type' => 'image/webp', 'post_title' => 'Eigen WebP' ), $taken );
file_put_contents( $taken, 'van een ander' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
$res3 = goede_hosting_images_convert( $id3, array( 'redo' => true ) );
check( 'images: another item\'s file at the copy name is refused', array( str_starts_with( $res3['error'], 'Er staat al een ander bestand' ), file_get_contents( $taken ) ), array( true, 'van een ander' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
goede_hosting_images_delete_copies( $id3 );
check( 'images: and not deleted with this image\'s copies', file_exists( $taken ), true );
wp_delete_attachment( $other, true );

// Copies of an earlier version whose original is gone are removed.
$dir3 = dirname( get_attached_file( $id3 ) );
file_put_contents( "$dir3/gh-test-bezet-oud.jpg.webp", 'oud' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
update_post_meta( $id3, GOEDE_HOSTING_IMAGES_META, array_merge( goede_hosting_images_record( $id3 ), array( 'old' => array( 'gh-test-bezet-oud.jpg' => array( 10, 5, 1 ) ) ) ) );
$res3 = goede_hosting_images_convert( $id3 );
check( 'images: an old copy without its original goes', array( $res3['old'], file_exists( "$dir3/gh-test-bezet-oud.jpg.webp" ) ), array( array(), false ) );

// Status numbers, and redoing everything after a quality change.
$status = goede_hosting_images_status();
check( 'images: status counts', array( $status['done'] >= 4, $status['errors'] >= 1, $status['other_q'] ), array( true, true, 0 ) );
update_option( GOEDE_HOSTING_IMAGES_OPTION, array( 'quality' => 60, 'auto' => true ) );
check( 'images: other quality counted', goede_hosting_images_status()['other_q'] >= 3, true );
$after = 0;
do {
	$res   = $batch( 'redo', array( 'after' => $after ) );
	$after = $res['last'];
} while ( $res['left'] > 0 && $res['handled'] > 0 );
check( 'images: redo made every copy with the new quality', array( goede_hosting_images_status()['other_q'], goede_hosting_images_record( $id )['q'] ), array( 0, 60 ) );
// A record whose image is gone from the database, and one on post 0: not counted; removed by "remove" and uninstall.
global $wpdb;
$wpdb->insert( $wpdb->postmeta, array( 'post_id' => 0, 'meta_key' => GOEDE_HOSTING_IMAGES_META, 'meta_value' => serialize( array( 'q' => 10, 'files' => array() ) ) ) ); // phpcs:ignore
$wpdb->insert( $wpdb->postmeta, array( 'post_id' => 999999, 'meta_key' => GOEDE_HOSTING_IMAGES_META, 'meta_value' => serialize( array( 'q' => 10, 'files' => array() ) ) ) ); // phpcs:ignore
check( 'images: records without an image are not counted', goede_hosting_images_status()['other_q'], 0 );

// Upload names that look like a copy, and copies that are not on disk.
check( 'images: an upload cannot take a copy\'s name', array( sanitize_file_name( 'Foto.JPG.webp' ), sanitize_file_name( 'oud.jpe.webp' ) ), array( 'Foto-JPG.webp', 'oud-jpe.webp' ) );
$id4 = gh_test_upload( 'gh-test-verhuisd.jpg', 900, 600 );
goede_hosting_images_convert( $id4 );
foreach ( glob( dirname( get_attached_file( $id4 ) ) . '/gh-test-verhuisd*.webp' ) as $copy ) {
	wp_delete_file( $copy );
}
check( 'images: copies gone from disk: originals are served', str_ends_with( (string) wp_get_attachment_image_url( $id4, 'large' ), '.jpg' ), true );

// Deleting an image deletes its copies; uninstalling deletes all.
wp_delete_attachment( $id, true );
check( 'images: delete takes the copies', count( glob( "$dir/gh-test-foto*" ) ), 0 );
goede_hosting_images_uninstall();
check( 'images: uninstall removes every copy and record', array( count( glob( "$dir/*.webp" ) ), (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", GOEDE_HOSTING_IMAGES_META ) ), get_option( GOEDE_HOSTING_IMAGES_OPTION ) ), array( 0, 0, false ) ); // phpcs:ignore
foreach ( array( $id2, $id3, $id4, $idr, $idp ) as $gone ) {
	wp_delete_attachment( $gone, true );
}
wp_clear_scheduled_hook( 'goede_hosting_images_drain' );

// =================================================================================================
// Change files: apply and undo
// =================================================================================================
require_once WP_PLUGIN_DIR . '/goede-hosting/includes/seo/changes.php'; // Loaded only in the admin.
$new_page = fn( $slug, $content ) => wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'GH ' . $slug,
		'post_name'    => $slug,
		'post_content' => $content,
	)
);
$gh_page  = $new_page( 'gh-test', '<!-- wp:heading --><h2>Rug en nek | Chiropro</h2><!-- /wp:heading -->' . "\n" . '<!-- wp:paragraph --><p>Welkom in Lent. Lees hier meer. Oude zin.</p><!-- /wp:paragraph -->' . "\n" . '<!-- wp:x/y {"t":"Oud"} /-->' );
$gh_page2 = $new_page( 'gh-test-2', '<!-- wp:paragraph --><p>Pagina twee.</p><!-- /wp:paragraph -->' );
$before   = get_post( $gh_page )->post_content;
$before2  = get_post( $gh_page2 )->post_content;
$image    = gh_test_upload( 'gh-test-alt.jpg', 900, 600 );
$webp     = wp_parse_url( wp_get_attachment_image_url( $image, 'medium' ), PHP_URL_PATH ) . '.webp';
$parse    = fn( $changes ) => goede_hosting_seo_changes_parse(
	wp_json_encode(
		array(
			'format'  => 'goede-hosting-seo-changes',
			'version' => 1,
			'title'   => 'Test',
			'changes' => $changes,
		)
	)
);
$file     = $parse(
	array(
		array( 'id' => 't', 'type' => 'seo_title', 'page' => '/gh-test/', 'new' => 'Nieuwe <b>titel</b>' ),
		array( 'id' => 'n', 'type' => 'noindex', 'page' => '/gh-test-2/', 'new' => 'true' ),
		array( 'id' => 'a', 'type' => 'alt', 'image' => $webp, 'old' => '', 'new' => 'Een test' ),
		array( 'id' => 'r', 'type' => 'redirect', 'from' => '/gh-oud/?p=1', 'to' => '/gh-test/', 'code' => 301 ),
		array( 'id' => 'g', 'type' => 'redirect', 'from' => '/gh-weg/', 'code' => 410 ),
		array( 'id' => 'rh', 'type' => 'redirect', 'from' => '/gh-test-2/', 'to' => '/' ),
		array( 'id' => 'p1', 'type' => 'replace', 'page' => '/gh-test/', 'old' => 'in Lent', 'new' => 'in Nijmegen-Lent' ),
		array( 'id' => 'p2', 'type' => 'replace', 'page' => '/gh-test/', 'old' => ' Oude zin.', 'new' => '' ),
		array( 'id' => 'p3', 'type' => 'replace', 'page' => '/gh-test/', 'old' => '{"t":"Oud"}', 'new' => '{"t":"Nieuw}' ),
		array( 'id' => 'h', 'type' => 'replace', 'page' => '/gh-test/', 'old' => 'Rug en nek | Chiropro', 'new' => 'Rug en nek' ),
		array( 'id' => 'c', 'type' => 'content', 'page' => '/gh-test-2/', 'old_sha1' => sha1( $before2 ), 'new' => '<!-- wp:paragraph --><p>Nieuwe tekst.</p><!-- /wp:paragraph -->' ),
		array( 'id' => 'np', 'type' => 'new_page', 'path' => '/gh-test/kind/', 'title' => 'Kind', 'content' => '<p>x</p>', 'status' => 'publish' ),
		array( 'id' => 'd', 'type' => 'seo_description', 'page' => '/gh-test/', 'new' => 'Een' ),
		array( 'id' => 'd', 'type' => 'seo_description', 'page' => '/gh-test/', 'new' => 'Twee' ),
		array( 'id' => 'k', 'type' => 'task', 'title' => 'Met de hand' ),
	)
);
$statuses = fn( $f ) => array_column( array_filter( goede_hosting_seo_changes_check( $f ), fn( $c ) => 'task' !== $c['type'] && 'd' !== $c['id'] ), 'status', 'id' );
check(
	'import: statuses before (shortening and 410 ready; a redirect over a live page warned; broken JSON refused)',
	$statuses( $file ),
	array( 't' => 'ready', 'n' => 'ready', 'a' => 'ready', 'r' => 'ready', 'g' => 'ready', 'rh' => 'conflict', 'p1' => 'ready', 'p2' => 'ready', 'p3' => 'blocked', 'h' => 'ready', 'c' => 'ready', 'np' => 'ready' )
);
check( 'import: an id used twice blocks both', array_values( array_column( array_filter( goede_hosting_seo_changes_check( $file ), fn( $c ) => 'd' === $c['id'] ), 'status' ) ), array( 'blocked', 'blocked' ) );

$chosen = array( 't', 'n', 'a', 'r', 'g', 'rh', 'p1', 'p2', 'p3', 'h', 'c', 'np', 'd' );
$result = goede_hosting_seo_changes_apply( $file, $chosen, array() );
check( 'import: applied; unseen conflict, broken JSON and duplicate ids skipped', array( $result['applied'], array_keys( $result['skipped'] ) ), array( array( 't', 'n', 'a', 'r', 'g', 'p1', 'p2', 'h', 'c', 'np' ), array( 'rh', 'p3', 'd' ) ) );
check( 'import: page content', get_post( $gh_page )->post_content, '<!-- wp:heading --><h2>Rug en nek</h2><!-- /wp:heading -->' . "\n" . '<!-- wp:paragraph --><p>Welkom in Nijmegen-Lent. Lees hier meer.</p><!-- /wp:paragraph -->' . "\n" . '<!-- wp:x/y {"t":"Oud"} /-->' );
check( 'import: content, noindex, alt, redirects, new page', array( get_post( $gh_page2 )->post_content, (bool) get_post_meta( $gh_page2, '_gh_seo_noindex', true ), get_post_meta( $image, '_wp_attachment_image_alt', true ), (bool) goede_hosting_redirect_find_source( '/gh-oud?p=1' ), (bool) goede_hosting_redirect_find_source( '/gh-weg' ), get_page_by_path( 'gh-test/kind' )->post_status ?? '' ), array( '<!-- wp:paragraph --><p>Nieuwe tekst.</p><!-- /wp:paragraph -->', true, 'Een test', true, true, 'publish' ) );
$log_item = goede_hosting_seo_changes_log()[0]['items'][5];
check( 'import: a replacement logs where, not the whole page', array( $log_item['id'], $log_item['before'] ), array( 'p1', array( 'offset' => strpos( $before, 'in Lent' ), 'old' => 'in Lent', 'new' => 'in Nijmegen-Lent' ) ) );
$status = $statuses( $file );
check( 'import: done afterwards', array( $status['t'], $status['n'], $status['a'], $status['r'], $status['g'], $status['p1'], $status['p2'], $status['h'], $status['c'], $status['np'] ), array_fill( 0, 10, 'done' ) );
check( 'import: a later file reusing an id is not "done"', $statuses( $parse( array( array( 'id' => 'h', 'type' => 'replace', 'page' => '/gh-test/', 'old' => 'Lees hier meer.', 'new' => 'Lees verder.' ) ) ) )['h'], 'ready' );

// A change that became a conflict after the preview is skipped, unless the preview showed it as one.
$file2 = $parse( array( array( 'id' => 'x', 'type' => 'seo_description', 'page' => '/gh-test-2/', 'new' => 'Nieuw' ) ) );
update_post_meta( $gh_page2, '_gh_seo_desc', 'Van de klant' );
$res2 = goede_hosting_seo_changes_apply( $file2, array( 'x' ), array( 'x' => 'ready' ) );
check( 'import: conflict since the preview is skipped', array( $res2['applied'], get_post_meta( $gh_page2, '_gh_seo_desc', true ) ), array( array(), 'Van de klant' ) );
$res2 = goede_hosting_seo_changes_apply( $file2, array( 'x' ), array( 'x' => 'conflict' ) );
check( 'import: a conflict ticked knowingly is applied', $res2['applied'], array( 'x' ) );

// A save that WordPress changes (HTML filter) is put back and reported.
$file3 = $parse( array( array( 'id' => 'f', 'type' => 'replace', 'page' => '/gh-test-2/', 'old' => 'Nieuwe tekst.', 'new' => 'Andere tekst.' ) ) );
$strip = fn( $c ) => str_replace( 'Andere', 'Gefilterde', $c );
add_filter( 'content_save_pre', $strip );
$res3 = goede_hosting_seo_changes_apply( $file3, array( 'f' ) );
remove_filter( 'content_save_pre', $strip );
check( 'import: filtered save fails and leaves the page', array( array_keys( $res3['failed'] ), get_post( $gh_page2 )->post_content ), array( array( 'f' ), '<!-- wp:paragraph --><p>Nieuwe tekst.</p><!-- /wp:paragraph -->' ) );

// Undo: the undo screen sees the page's replacements as possible (newest first); someone changed the alt text since.
update_post_meta( $image, '_wp_attachment_image_alt', 'Door de klant' );
$entry = current( array_filter( goede_hosting_seo_changes_log(), fn( $e ) => $e['id'] === $result['log'] ) );
$left  = array_column( goede_hosting_seo_changes_undo_check( $entry ), 'status', 'id' );
check( 'undo: screen shows replacements on one page as possible, changed alt as changed', array( $left['p1'], $left['p2'], $left['h'], $left['a'] ), array( 'ready', 'ready', 'ready', 'conflict' ) );
$kind = get_page_by_path( 'gh-test/kind' )->ID;
$undo = goede_hosting_seo_changes_undo( $result['log'], array( 't', 'n', 'a', 'r', 'g', 'p1', 'p2', 'h', 'c', 'np' ), array() );
check( 'undo: chosen items undone, newest first; the unseen conflict skipped', array( $undo['undone'], array_keys( $undo['skipped'] ) ), array( array( 'np', 'c', 'h', 'p2', 'p1', 'g', 'r', 'n', 't' ), array( 'a' ) ) );
check( 'undo: everything back', array( get_post( $gh_page )->post_content, get_post( $gh_page2 )->post_content, get_post_meta( $gh_page, '_gh_seo_title', true ), (bool) get_post_meta( $gh_page2, '_gh_seo_noindex', true ), goede_hosting_redirect_find_source( '/gh-oud?p=1' ), goede_hosting_redirect_find_source( '/gh-weg' ), get_post_status( $kind ) ), array( $before, $before2, '', false, 0, 0, 'trash' ) );
$undo = goede_hosting_seo_changes_undo( $result['log'], array( 'a' ), array( 'a' => 'conflict' ) );
check( 'undo: a changed item ticked knowingly is undone', array( $undo['undone'], get_post_meta( $image, '_wp_attachment_image_alt', true ) ), array( array( 'a' ), '' ) );
check( 'undo: the page got a revision of before and after, not one per change', count( wp_get_post_revisions( $gh_page ) ) <= 4, true );

// Input that must not reach the front page or crash.
$bad = $parse(
	array(
		array( 'id' => 'b1', 'type' => 'seo_title', 'page' => false, 'new' => 'X' ),
		array( 'id' => 'b2', 'type' => 'seo_title', 'page' => '?x=1', 'new' => 'X' ),
		array( 'id' => 'b3', 'type' => 'replace', 'page' => '/gh-test/', 'old' => false, 'new' => 'X' ),
		array( 'id' => 'b4', 'type' => 'content', 'page' => array( 1 ), 'old_sha1' => sha1( 'x' ), 'new' => 'X' ),
		array( 'id' => 'ok', 'type' => 'seo_title', 'page' => 'https://example.org/gh-test/?utm=1', 'new' => 'X' ),
	)
);
check( 'import: odd page and old values are refused, not the front page', array_values( $statuses( $bad ) ), array( 'blocked', 'blocked', 'blocked', 'blocked', 'ready' ) );
check( 'import: a byte order mark is fine; version 1.9 is not', array( is_array( goede_hosting_seo_changes_parse( "\xEF\xBB\xBF" . wp_json_encode( array( 'format' => 'goede-hosting-seo-changes', 'version' => 1, 'changes' => array( array( 'type' => 'task' ) ) ) ) ) ), is_wp_error( goede_hosting_seo_changes_parse( wp_json_encode( array( 'format' => 'goede-hosting-seo-changes', 'version' => '1.9', 'changes' => array( array( 'type' => 'task' ) ) ) ) ) ) ), array( true, true ) );

// Backslashes, external targets, loops, the same thing twice, new page addresses.
goede_hosting_redirect_save( array( 'source' => '/gh-b/', 'target' => '/gh-c/', 'code' => 301 ) );
$more = $parse(
	array(
		array( 'id' => 's1', 'type' => 'seo_title', 'page' => '/gh-test/', 'new' => 'Rug\\nek 50\\50' ),
		array( 'id' => 's2', 'type' => 'alt', 'image' => $webp, 'new' => 'Map C:\\foto' ),
		array( 'id' => 'e1', 'type' => 'redirect', 'from' => '/gh-ext/', 'to' => 'https://example.com/a b/ü' ),
		array( 'id' => 'l1', 'type' => 'redirect', 'from' => '/gh-a/', 'to' => '/gh-b/' ),
		array( 'id' => 'l2', 'type' => 'redirect', 'from' => '/gh-c/', 'to' => '/gh-a/' ),
		array( 'id' => 'g1', 'type' => 'redirect', 'from' => '/gh-zelfde/', 'code' => 410 ),
		array( 'id' => 'g2', 'type' => 'redirect', 'from' => '/gh-zelfde/', 'to' => '/' ),
		array( 'id' => 'u1', 'type' => 'new_page', 'path' => '/über-ons/', 'title' => 'Over', 'content' => 'x' ),
		array( 'id' => 'u2', 'type' => 'new_page', 'path' => '/GH-Hoofd/', 'title' => 'Hoofd', 'content' => 'x' ),
		array( 'id' => 'u3', 'type' => 'new_page', 'path' => '/hello-world/', 'title' => 'Hallo', 'content' => 'x' ),
	)
);
$st   = $statuses( $more );
check( 'import: a three-step loop and a second change of the same address are refused; non-ASCII and post addresses flagged', array( $st['l1'], $st['l2'], $st['g1'], $st['g2'], $st['u1'], $st['u2'], $st['u3'] ), array( 'ready', 'blocked', 'ready', 'blocked', 'blocked', 'ready', 'conflict' ) );
$res4 = goede_hosting_seo_changes_apply( $more, array( 's1', 's2', 'e1' ) );
$st   = $statuses( $more );
check( 'import: backslashes kept, external target done after applying', array( get_post_meta( $gh_page, '_gh_seo_title', true ), get_post_meta( $image, '_wp_attachment_image_alt', true ), $st['s1'], $st['s2'], $st['e1'] ), array( 'Rug\\nek 50\\50', 'Map C:\\foto', 'done', 'done', 'done' ) );
goede_hosting_seo_changes_undo( $res4['log'], array( 's1', 's2', 'e1' ) );
check( 'import: undo with backslashes', get_post_meta( $image, '_wp_attachment_image_alt', true ), '' );

// Two replacements on one page: only the earlier one undone (the screen showed it ready, as part of a chain).
$two  = $parse(
	array(
		array( 'id' => 'r1', 'type' => 'replace', 'page' => '/gh-test/', 'old' => 'Welkom', 'new' => 'Hallo' ),
		array( 'id' => 'r2', 'type' => 'replace', 'page' => '/gh-test/', 'old' => 'Lees hier meer.', 'new' => 'Lees verder.' ),
	)
);
$res5  = goede_hosting_seo_changes_apply( $two, array( 'r1', 'r2' ) );
$entry = current( array_filter( goede_hosting_seo_changes_log(), fn( $e ) => $e['id'] === $res5['log'] ) );
$seen5 = array();
foreach ( goede_hosting_seo_changes_undo_check( $entry ) as $item ) {
	$seen5[ $item['id'] ] = empty( $item['chain'] ) ? $item['status'] : 'chain';
}
$undo5 = goede_hosting_seo_changes_undo( $res5['log'], array( 'r1' ), $seen5 );
check( 'undo: only the earlier of two replacements', array( $seen5['r1'], $undo5['undone'], str_contains( get_post( $gh_page )->post_content, 'Welkom in Lent. Lees verder.' ) ), array( 'chain', array( 'r1' ), true ) );
goede_hosting_seo_changes_undo( $res5['log'], array( 'r2' ) );

// Undo finds its import by ID also when another import was logged while it waited for the lock.
$res6 = goede_hosting_seo_changes_apply( $parse( array( array( 'id' => 'h1', 'type' => 'seo_description', 'page' => '/gh-test/', 'new' => 'A' ) ) ), array( 'h1' ) );
$res7 = goede_hosting_seo_changes_apply( $parse( array( array( 'id' => 'h1', 'type' => 'seo_description', 'page' => '/gh-test-2/', 'new' => 'B' ) ) ), array( 'h1' ) );
$sneak = function () {
	$log = goede_hosting_seo_changes_log();
	array_unshift( $log, array( 'id' => 'tussendoor', 'date' => gmdate( 'c' ), 'user' => '', 'title' => 'x', 'site' => '', 'items' => array() ) );
	update_option( GOEDE_HOSTING_SEO_CHANGES_LOG, $log, false );
};
add_action( 'add_option_' . GOEDE_HOSTING_SEO_CHANGES_LOCK, $sneak );
goede_hosting_seo_changes_undo( $res6['log'], array( 'h1' ) );
remove_action( 'add_option_' . GOEDE_HOSTING_SEO_CHANGES_LOCK, $sneak );
check( 'undo: the right import, also when the log shifted', array( get_post_meta( $gh_page, '_gh_seo_desc', true ), get_post_meta( $gh_page2, '_gh_seo_desc', true ) ), array( '', 'B' ) );
goede_hosting_seo_changes_undo( $res7['log'], array( 'h1' ) );

// A large page is kept compressed in the log and comes back exactly.
$big   = str_repeat( "<!-- wp:paragraph --><p>Een lange alinea \\ met tekens é ü.</p><!-- /wp:paragraph -->\n", 200 );
$file8 = $parse( array( array( 'id' => 'big', 'type' => 'content', 'page' => '/gh-test-2/', 'old_sha1' => sha1( get_post( $gh_page2 )->post_content ), 'new' => $big ) ) );
$keep  = get_post( $gh_page2 )->post_content;
$res8  = goede_hosting_seo_changes_apply( $file8, array( 'big' ) );
$item8 = current( array_filter( goede_hosting_seo_changes_log(), fn( $e ) => $e['id'] === $res8['log'] ) )['items'][0];
goede_hosting_seo_changes_undo( $res8['log'], array( 'big' ) );
check( 'import: large content logged compressed, undone exactly', array( isset( $item8['before']['gz'] ) || strlen( $keep ) < 2048, get_post( $gh_page2 )->post_content ), array( true, $keep ) );

// Rights: an editor may not add redirects or set noindex; an author may not undo an administrator's change.
$admin  = get_current_user_id();
$editor = wp_insert_user( array( 'user_login' => 'gh-redacteur', 'user_pass' => wp_generate_password(), 'role' => 'editor' ) );
$author = wp_insert_user( array( 'user_login' => 'gh-auteur', 'user_pass' => wp_generate_password(), 'role' => 'author' ) );
$res9   = goede_hosting_seo_changes_apply( $parse( array( array( 'id' => 'adm', 'type' => 'seo_title', 'page' => '/gh-test/', 'new' => 'Van de beheerder' ) ) ), array( 'adm' ) );
wp_set_current_user( $editor );
$st = $statuses( $parse( array( array( 'id' => 'r', 'type' => 'redirect', 'from' => '/gh-x/', 'to' => '/' ), array( 'id' => 'n', 'type' => 'noindex', 'page' => '/gh-test/', 'new' => true ), array( 'id' => 't', 'type' => 'seo_title', 'page' => '/gh-test/', 'new' => 'Mag' ) ) ) );
check( 'rights: editor: no redirects or noindex; titles yes (here a conflict: the title is filled)', array( $st['r'], $st['n'], $st['t'] ), array( 'blocked', 'blocked', 'conflict' ) );
wp_set_current_user( $author );
$undo9 = goede_hosting_seo_changes_undo( $res9['log'], array( 'adm' ) );
check( 'rights: an author can\'t undo it', array( $undo9['undone'], get_post_meta( $gh_page, '_gh_seo_title', true ) ), array( array(), 'Van de beheerder' ) );
wp_set_current_user( $admin );
goede_hosting_seo_changes_undo( $res9['log'], array( 'adm' ) );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $editor );
wp_delete_user( $author );

// A page change that can't be saved leaves nothing in the log.
$strip = fn( $c ) => str_replace( 'Pagina', 'Gefilterd', $c );
add_filter( 'content_save_pre', $strip );
$res10 = goede_hosting_seo_changes_apply( $parse( array( array( 'id' => 'f2', 'type' => 'replace', 'page' => '/gh-test-2/', 'old' => 'twee', 'new' => 'twee!' ) ) ), array( 'f2' ) );
remove_filter( 'content_save_pre', $strip );
check( 'import: a failed save is not logged', array( array_keys( $res10['failed'] ), $res10['log'], goede_hosting_seo_changes_log()[0]['id'] === $res7['log'] || 'tussendoor' === goede_hosting_seo_changes_log()[0]['id'] || goede_hosting_seo_changes_log()[0]['id'] === $res9['log'] ), array( array( 'f2' ), '', true ) );

// Two runs at once.
add_option( GOEDE_HOSTING_SEO_CHANGES_LOCK, time(), '', false );
check( 'import: a second run at the same time is refused', is_wp_error( goede_hosting_seo_changes_apply( $file2, array( 'x' ) ) ), true );
update_option( GOEDE_HOSTING_SEO_CHANGES_LOCK, time() - 700, false );
check( 'import: a lock left by a stopped run is taken over after ten minutes', is_array( goede_hosting_seo_changes_apply( $file2, array( 'x' ) ) ), true );
check( 'import: and released again', get_option( GOEDE_HOSTING_SEO_CHANGES_LOCK ), false );
delete_option( GOEDE_HOSTING_SEO_CHANGES_LOCK );
goede_hosting_redirect_delete( array( goede_hosting_redirect_find_source( '/gh-b' ) ) );

foreach ( array( $gh_page, $gh_page2, $kind ) as $gone ) {
	wp_delete_post( $gone, true );
}
wp_delete_attachment( $image, true );
delete_option( GOEDE_HOSTING_SEO_CHANGES_LOG );

echo "\n$passed passed, $failed failed\n";
exit( $failed ? 1 : 0 );
