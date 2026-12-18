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

// Upload: the conversion is planned, not done during the upload.
$id  = gh_test_upload( 'gh-test-foto.jpg' );
$dir = dirname( get_attached_file( $id ) );
check( 'images: upload makes no copy itself', goede_hosting_images_record( $id ), array() );
check( 'images: upload plans the conversion once', (bool) wp_next_scheduled( 'goede_hosting_images_convert_later', array( $id ) ), true );
do_action( 'goede_hosting_images_convert_later', $id );
$record = goede_hosting_images_record( $id );
$copies = array_filter( $record['files'], fn( $f ) => $f[1] > 0 );
check( 'images: cron job made copies of every size', count( $record['files'] ) >= 4 && count( $copies ) === count( glob( "$dir/gh-test-foto*.webp" ) ), true );
check( 'images: no error, not busy', array( $record['error'], isset( $record['busy'] ) ), array( '', false ) );

// Serving.
$html = wp_get_attachment_image( $id, 'large' );
check( 'images: front end gets WebP in src and srcset', preg_match_all( '/\.jpe?g\.webp/', $html ) >= 2 && ! preg_match( '/\.jpe?g[ "]/', $html ), true );
check( 'images: dimensions of a WebP address', wp_image_src_get_dimensions( wp_get_attachment_image_url( $id, 'medium' ), wp_get_attachment_metadata( $id ), $id ) !== false, true );
add_filter( 'wp_doing_cron', '__return_true' );
check( 'images: cron keeps the originals', str_ends_with( (string) wp_get_attachment_image_url( $id, 'large' ), '.jpg' ), true );
remove_filter( 'wp_doing_cron', '__return_true' );

// A replaced original gets a new copy.
$full = get_attached_file( $id );
$name = wp_basename( $full );
$img  = imagecreatefromjpeg( $full );
imagefilledrectangle( $img, 0, 0, 400, 400, imagecolorallocate( $img, 255, 255, 255 ) );
imagejpeg( $img, $full, 90 );
clearstatcache();
touch( $full, time() + 5 );
goede_hosting_images_convert( $id );
check( 'images: replaced original gets a new copy', goede_hosting_images_record( $id )['files'][ $name ][0], filesize( $full ) );

// A conversion that never finished shows as failed and can be retried.
$stuck = goede_hosting_images_record( $id );
update_post_meta( $id, GOEDE_HOSTING_IMAGES_META, array_merge( $stuck, array( 'busy' => time() - 3600 ) ) );
check( 'images: stalled conversion counts as failed', in_array( $id, goede_hosting_images_failed(), true ), true );
$req = new WP_REST_Request( 'POST', '/goede-hosting/v1/images/batch' );
$req->set_param( 'action', 'retry' );
$res = rest_do_request( $req )->get_data();
check( 'images: retry batch handles it', array( in_array( $id, $res['ids'], true ), $res['left'] ), array( true, 0 ) );
check( 'images: no longer failed', in_array( $id, goede_hosting_images_failed(), true ), false );

// A missing original file.
$id2 = gh_test_upload( 'gh-test-weg.jpg', 900, 600 );
wp_clear_scheduled_hook( 'goede_hosting_images_convert_later', array( $id2 ) );
wp_delete_file( get_attached_file( $id2 ) );
$record2 = goede_hosting_images_convert( $id2 );
check( 'images: missing file reported', str_starts_with( $record2['error'], 'Bestand ontbreekt' ), true );

// Status numbers.
$status = goede_hosting_images_status();
check( 'images: status counts', array( $status['done'] >= 2, $status['errors'] >= 1, $status['todo'] >= 0 ), array( true, true, true ) );

// Upload names that look like a copy, and copies that are not on disk.
check( 'images: an upload cannot take a copy\'s name', sanitize_file_name( 'Foto.JPG.webp' ), 'Foto-JPG.webp' );
$id3 = gh_test_upload( 'gh-test-verhuisd.jpg', 900, 600 );
goede_hosting_images_convert( $id3 );
foreach ( glob( dirname( get_attached_file( $id3 ) ) . '/gh-test-verhuisd*.webp' ) as $copy ) {
	wp_delete_file( $copy );
}
check( 'images: copies gone from disk: originals are served', str_ends_with( (string) wp_get_attachment_image_url( $id3, 'large' ), '.jpg' ), true );

// Deleting an image deletes its copies.
wp_delete_attachment( $id, true );
check( 'images: delete takes the copies', count( glob( "$dir/gh-test-foto*" ) ), 0 );
wp_delete_attachment( $id2, true );
wp_delete_attachment( $id3, true );

// =================================================================================================
// Change files: apply and undo
// =================================================================================================
require_once WP_PLUGIN_DIR . '/goede-hosting/includes/seo/changes.php'; // Loaded only in the admin.
$gh_page    = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'GH test',
		'post_name'    => 'gh-test',
		'post_content' => '<!-- wp:paragraph --><p>Welkom in Lent. Lees hier meer. Oude zin.</p><!-- /wp:paragraph -->' . "\n" . '<!-- wp:x/y {"t":"Oud"} /-->',
	)
);
$before    = get_post( $gh_page )->post_content;
$image   = gh_test_upload( 'gh-test-alt.jpg', 900, 600 );
$webp    = wp_parse_url( wp_get_attachment_image_url( $image, 'medium' ), PHP_URL_PATH ) . '.webp';
$changes = array(
	array( 'id' => 't', 'type' => 'seo_title', 'page' => '/gh-test/', 'new' => 'Nieuwe <b>titel</b>' ),
	array( 'id' => 'a', 'type' => 'alt', 'image' => $webp, 'old' => '', 'new' => 'Een test' ),
	array( 'id' => 'r', 'type' => 'redirect', 'from' => '/gh-oud/?p=1', 'to' => '/gh-test/', 'code' => 301 ),
	array( 'id' => 'p1', 'type' => 'replace', 'page' => '/gh-test/', 'old' => 'in Lent', 'new' => 'in Nijmegen-Lent' ),
	array( 'id' => 'p2', 'type' => 'replace', 'page' => '/gh-test/', 'old' => ' Oude zin.', 'new' => '' ),
	array( 'id' => 'p3', 'type' => 'replace', 'page' => '/gh-test/', 'old' => '{"t":"Oud"}', 'new' => '{"t":"Nieuw}' ),
	array( 'id' => 'p1', 'type' => 'task', 'title' => 'Dubbel' ),
);
$file    = goede_hosting_seo_changes_parse(
	wp_json_encode(
		array(
			'format'  => 'goede-hosting-seo-changes',
			'version' => 1,
			'title'   => 'Test',
			'changes' => $changes,
		)
	)
);
$statuses = fn() => array_column( array_filter( goede_hosting_seo_changes_check( $file ), fn( $c ) => 'task' !== $c['type'] ), 'status', 'id' );
check( 'import: statuses before', $statuses(), array( 't' => 'ready', 'a' => 'ready', 'r' => 'ready', 'p1' => 'ready', 'p2' => 'ready', 'p3' => 'blocked' ) );

$result = goede_hosting_seo_changes_apply( $file, array( 't', 'a', 'r', 'p1', 'p2', 'p3' ) );
check( 'import: applied, a broken JSON replace and the duplicate id skipped', array( $result['applied'], array_keys( $result['skipped'] ) ), array( array( 't', 'a', 'r', 'p1', 'p2' ), array( 'p3' ) ) );
check( 'import: page content', get_post( $gh_page )->post_content, '<!-- wp:paragraph --><p>Welkom in Nijmegen-Lent. Lees hier meer.</p><!-- /wp:paragraph -->' . "\n" . '<!-- wp:x/y {"t":"Oud"} /-->' );
check( 'import: alt text via the WebP address', get_post_meta( $image, '_wp_attachment_image_alt', true ), 'Een test' );
check( 'import: redirect with a query', (bool) goede_hosting_redirect_find_source( '/gh-oud?p=1' ), true );
check( 'import: log written', goede_hosting_seo_changes_log()[0]['id'], $result['log'] );
$status = $statuses();
check( 'import: everything done afterwards (sanitised title, deletion)', array( $status['t'], $status['a'], $status['r'], $status['p1'], $status['p2'] ), array( 'done', 'done', 'done', 'done', 'done' ) );

// Undo: someone changed the alt text since; the two replaces on the same page are undone newest first.
update_post_meta( $image, '_wp_attachment_image_alt', 'Door de klant' );
$undo = goede_hosting_seo_changes_undo( $result['log'], array( 't', 'r', 'p1', 'p2' ) );
check( 'undo: chosen items undone', $undo['undone'], array( 'p2', 'p1', 'r', 't' ) );
check( 'undo: page content back', get_post( $gh_page )->post_content, $before );
check( 'undo: title back', get_post_meta( $gh_page, '_gh_seo_title', true ), '' );
check( 'undo: redirect gone', goede_hosting_redirect_find_source( '/gh-oud?p=1' ), 0 );
$left = array_column( goede_hosting_seo_changes_undo_check( goede_hosting_seo_changes_log()[0] ), 'status', 'id' );
check( 'undo: changed alt shows as changed', $left['a'], 'conflict' );
$undo = goede_hosting_seo_changes_undo( $result['log'], array( 'a' ) );
check( 'undo: a ticked changed item is undone', array( $undo['undone'], get_post_meta( $image, '_wp_attachment_image_alt', true ) ), array( array( 'a' ), '' ) );

wp_delete_post( $gh_page, true );
wp_delete_attachment( $image, true );
delete_option( GOEDE_HOSTING_SEO_CHANGES_LOG );

echo "\n$passed passed, $failed failed\n";
exit( $failed ? 1 : 0 );
