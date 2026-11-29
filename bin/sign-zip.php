<?php
/**
 * Signs a release zip of the Goede Hosting plugin (Ed25519, checked by includes/updater.php).
 *
 * Usage:
 *     php -d extension=sodium bin/sign-zip.php dist/goede-hosting.zip   writes dist/goede-hosting.zip.sig
 *     php -d extension=sodium bin/sign-zip.php --new-key                makes the key pair (once)
 *
 * The secret key lives outside the repository: the file in GOEDE_HOSTING_SIGNING_KEY_FILE, else
 * ~/.goede-hosting/release-signing.key. Never put it on GitHub. Keep a backup: without it, sites only
 * accept a new key through a plugin update signed with the old one (or a manual upload).
 * The signed message is "goede-hosting|<version>|<sha256 of the zip>", the version read from the zip.
 *
 * @package GoedeHosting
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.Security.EscapeOutput, WordPress.PHP.DiscouragedPHPFunctions, WordPress.NamingConventions.PrefixAllGlobals -- a command-line tool, no WordPress.

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
if ( ! function_exists( 'sodium_crypto_sign_detached' ) ) {
	fwrite( STDERR, "sodium is not loaded: run with php -d extension=sodium\n" );
	exit( 1 );
}

$home     = getenv( 'USERPROFILE' ) ? getenv( 'USERPROFILE' ) : getenv( 'HOME' );
$key_file = getenv( 'GOEDE_HOSTING_SIGNING_KEY_FILE' ) ? getenv( 'GOEDE_HOSTING_SIGNING_KEY_FILE' ) : $home . '/.goede-hosting/release-signing.key';
$arg      = $argv[1] ?? '';

if ( '--new-key' === $arg ) {
	if ( file_exists( $key_file ) ) {
		fwrite( STDERR, "A key already exists: $key_file\n" );
		exit( 1 );
	}
	if ( ! is_dir( dirname( $key_file ) ) ) {
		mkdir( dirname( $key_file ), 0700, true );
	}
	$pair = sodium_crypto_sign_keypair();
	file_put_contents( $key_file, base64_encode( sodium_crypto_sign_secretkey( $pair ) ) . "\n" );
	chmod( $key_file, 0600 );
	echo "Secret key: $key_file (keep a backup, never commit it)\n";
	echo 'Public key for GOEDE_HOSTING_SIGNING_KEY: ' . base64_encode( sodium_crypto_sign_publickey( $pair ) ) . "\n";
	exit( 0 );
}

if ( '' === $arg || ! is_file( $arg ) ) {
	fwrite( STDERR, "Usage: php -d extension=sodium bin/sign-zip.php <zip> | --new-key\n" );
	exit( 1 );
}
if ( ! is_readable( $key_file ) ) {
	fwrite( STDERR, "No signing key at $key_file (make one with --new-key)\n" );
	exit( 2 );
}
$secret = base64_decode( trim( (string) file_get_contents( $key_file ) ), true );
if ( false === $secret || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $secret ) ) {
	fwrite( STDERR, "The key in $key_file is not an Ed25519 secret key\n" );
	exit( 1 );
}

$zip = new ZipArchive();
if ( true !== $zip->open( $arg ) ) {
	fwrite( STDERR, "Can't open $arg\n" );
	exit( 1 );
}
$main = (string) $zip->getFromName( 'goede-hosting/goede-hosting.php' );
$zip->close();
if ( ! preg_match( '/^\s*\*\s*Version:\s*(\S+)/m', $main, $m ) ) {
	fwrite( STDERR, "No Version header in goede-hosting/goede-hosting.php in $arg\n" );
	exit( 1 );
}
$version = $m[1];

// The public key in the plugin must belong to this secret key.
$public = sodium_crypto_sign_publickey_from_secretkey( $secret );
if ( ! str_contains( (string) file_get_contents( dirname( __DIR__ ) . '/includes/updater.php' ), base64_encode( $public ) ) ) {
	fwrite( STDERR, "This key's public key is not GOEDE_HOSTING_SIGNING_KEY in includes/updater.php\n" );
	exit( 1 );
}

$message   = 'goede-hosting|' . $version . '|' . hash_file( 'sha256', $arg );
$signature = sodium_crypto_sign_detached( $message, $secret );
file_put_contents( $arg . '.sig', base64_encode( $signature ) . "\n" );
echo "signed $version: $arg.sig\n";
