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
update_option( GOEDE_HOSTING_IMAGES_OPTION, array( 'quality' => 80, 'auto' => true ) );

// A conversion that never finished: retried twice by the queue, then left alone until retried by hand.
$stuck = goede_hosting_images_record( $id );
update_post_meta( $id, GOEDE_HOSTING_IMAGES_META, array_merge( $stuck, array( 'busy' => time(), 'tries' => 1 ) ) );
$given_up = goede_hosting_images_convert( $id );
check( 'images: an image that keeps stopping PHP is given up', str_starts_with( $given_up['error'], 'Afgebroken' ), true );
check( 'images: and counts as failed', in_array( $id, goede_hosting_images_failed(), true ), true );
$res = $batch( 'retry' );
check( 'images: retry batch handles it', array( in_array( $id, $res['ids'], true ), $res['left'] ), array( true, 0 ) );
check( 'images: no longer failed', in_array( $id, goede_hosting_images_failed(), true ), false );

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
check( 'images: PNG copy is lossless WebP (VP8L)', file_exists( $copy ) ? substr( (string) file_get_contents( $copy ), 12, 4 ) : 'geen kopie', 'VP8L' );

// A copy whose record was lost is recognised as ours.
delete_post_meta( $idr, GOEDE_HOSTING_IMAGES_META );
check( 'images: copy without record is remade, not refused', goede_hosting_images_convert( $idr )['error'], '' );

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

// Upload names that look like a copy, and copies that are not on disk.
check( 'images: an upload cannot take a copy\'s name', array( sanitize_file_name( 'Foto.JPG.webp' ), sanitize_file_name( 'oud.jpe.webp' ) ), array( 'Foto-JPG.webp', 'oud-jpe.webp' ) );
$id3 = gh_test_upload( 'gh-test-verhuisd.jpg', 900, 600 );
goede_hosting_images_convert( $id3 );
foreach ( glob( dirname( get_attached_file( $id3 ) ) . '/gh-test-verhuisd*.webp' ) as $copy ) {
	wp_delete_file( $copy );
}
check( 'images: copies gone from disk: originals are served', str_ends_with( (string) wp_get_attachment_image_url( $id3, 'large' ), '.jpg' ), true );

// Deleting an image deletes its copies; uninstalling deletes all.
wp_delete_attachment( $id, true );
check( 'images: delete takes the copies', count( glob( "$dir/gh-test-foto*" ) ), 0 );
goede_hosting_images_uninstall();
check( 'images: uninstall removes every copy and record', array( count( glob( "$dir/*.webp" ) ), goede_hosting_images_counts()['done'], get_option( GOEDE_HOSTING_IMAGES_OPTION ) ), array( 0, 0, false ) );
foreach ( array( $id2, $id3, $idr, $idp ) as $gone ) {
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

// Two runs at once.
add_option( GOEDE_HOSTING_SEO_CHANGES_LOCK, time(), '', false );
check( 'import: a second run at the same time is refused', is_wp_error( goede_hosting_seo_changes_apply( $file2, array( 'x' ) ) ), true );
delete_option( GOEDE_HOSTING_SEO_CHANGES_LOCK );

foreach ( array( $gh_page, $gh_page2, $kind ) as $gone ) {
	wp_delete_post( $gone, true );
}
wp_delete_attachment( $image, true );
delete_option( GOEDE_HOSTING_SEO_CHANGES_LOG );

echo "\n$passed passed, $failed failed\n";
exit( $failed ? 1 : 0 );
