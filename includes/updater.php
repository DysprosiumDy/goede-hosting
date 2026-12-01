<?php
/**
 * Automatic updates from GitHub Releases.
 *
 * WordPress asks the "Update URI" host (github.com) through the
 * update_plugins_github.com filter. The latest release's goede-hosting.zip
 * asset is the package. The answer is cached for six hours, because the GitHub
 * API allows 60 unauthenticated requests per hour per IP and many sites on one
 * server share an IP.
 *
 * Every package is checked before WordPress installs it: it must come from this
 * repository's releases on github.com and carry a valid Ed25519 signature
 * (asset goede-hosting.zip.sig, made by bin/sign-zip.php with a key that is never
 * on GitHub). The signed message holds the version, so an old package can't be
 * offered as a new one. Someone who gets into the GitHub account can't push
 * code to the sites.
 *
 * @package GoedeHosting
 */

defined( 'ABSPATH' ) || exit;

/** GitHub repository that holds the releases. */
const GOEDE_HOSTING_REPO = 'DysprosiumDy/goede-hosting';

/** Public key (base64) that release signatures are checked against. */
const GOEDE_HOSTING_SIGNING_KEY = 'R/V/sFgyZ++DFWNeV/7nSayga+KiFM03rdB5Mbp9xEw=';

/** Where release packages may come from. */
const GOEDE_HOSTING_PACKAGE_PREFIX = 'https://github.com/' . GOEDE_HOSTING_REPO . '/releases/download/';

/**
 * Latest release: version and package URL, cached.
 *
 * @return array{version:string, package:string, signature:string}|null Null when unknown.
 */
function goede_hosting_latest_release() {
	$cached = get_site_transient( 'goede_hosting_latest_release' );
	// A cache from before 1.2.0 has no signature URL: ask GitHub again.
	if ( is_array( $cached ) && array_key_exists( 'signature', $cached ) ) {
		return $cached['version'] ? $cached : null;
	}

	$release  = array(
		'version'   => '',
		'package'   => '',
		'signature' => '',
	);
	$response = wp_remote_get(
		'https://api.github.com/repos/' . GOEDE_HOSTING_REPO . '/releases/latest',
		array(
			'timeout' => 10,
			'headers' => array(
				'Accept'     => 'application/vnd.github+json',
				'User-Agent' => 'Goede-Hosting-WordPress-Plugin',
			),
		)
	);
	$ok       = ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response );
	if ( $ok ) {
		$data = json_decode( wp_remote_retrieve_body( $response ) );
		if ( ! empty( $data->tag_name ) && ! empty( $data->assets ) && is_array( $data->assets ) ) {
			$urls = array();
			foreach ( $data->assets as $asset ) {
				if ( isset( $asset->name, $asset->browser_download_url ) && is_string( $asset->browser_download_url ) ) {
					$urls[ (string) $asset->name ] = $asset->browser_download_url;
				}
			}
			// Only a release with a package and its signature, both from this repository.
			$package   = $urls['goede-hosting.zip'] ?? '';
			$signature = $urls['goede-hosting.zip.sig'] ?? '';
			if ( goede_hosting_is_release_url( $package ) && goede_hosting_is_release_url( $signature ) ) {
				$release = array(
					'version'   => ltrim( (string) $data->tag_name, 'v' ),
					'package'   => $package,
					'signature' => $signature,
				);
			}
		}
	}
	// Failures are cached shorter, so a GitHub hiccup doesn't block updates for long.
	set_site_transient( 'goede_hosting_latest_release', $release, $ok ? 6 * HOUR_IN_SECONDS : HOUR_IN_SECONDS );
	return $release['version'] ? $release : null;
}

/**
 * Answers WordPress' update check for this plugin.
 *
 * @param array|false $update      Update data so far.
 * @param array       $plugin_data Plugin headers.
 * @param string      $plugin_file Plugin file relative to the plugins dir.
 * @return array|false
 */
function goede_hosting_update_check( $update, $plugin_data, $plugin_file ) {
	unset( $plugin_data );
	if ( plugin_basename( GOEDE_HOSTING_DIR . 'goede-hosting.php' ) !== $plugin_file ) {
		return $update;
	}
	$release = goede_hosting_latest_release();
	return array(
		'slug'         => 'goede-hosting',
		'version'      => $release ? $release['version'] : GOEDE_HOSTING_VERSION,
		'url'          => 'https://github.com/' . GOEDE_HOSTING_REPO,
		'package'      => $release ? $release['package'] : '',
		'requires_php' => '8.5',
	);
}
add_filter( 'update_plugins_github.com', 'goede_hosting_update_check', 10, 3 );

/**
 * Forget the cached release when someone clicks "Check again" on Dashboard > Updates.
 */
function goede_hosting_forget_release() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only clears a cache.
	if ( isset( $_GET['force-check'] ) ) {
		delete_site_transient( 'goede_hosting_latest_release' );
	}
}
add_action( 'load-update-core.php', 'goede_hosting_forget_release' );

/**
 * Whether a URL is a download from this repository's releases.
 *
 * @param string $url URL.
 * @return bool
 */
function goede_hosting_is_release_url( $url ) {
	return is_string( $url ) && str_starts_with( $url, GOEDE_HOSTING_PACKAGE_PREFIX ) && ! str_contains( $url, '..' );
}

/**
 * The message a release signature covers: the version and the SHA-256 of the zip.
 *
 * @param string $version Version.
 * @param string $sha256  Hex SHA-256 of the zip.
 * @return string
 */
function goede_hosting_release_message( $version, $sha256 ) {
	return 'goede-hosting|' . $version . '|' . $sha256;
}

/**
 * Downloads and checks our package before WordPress installs it. Anything else
 * is left to WordPress.
 *
 * @param false|string|WP_Error $reply      Earlier answer.
 * @param string                $package    Package URL.
 * @param WP_Upgrader           $upgrader   Upgrader.
 * @param array                 $hook_extra Extra data (plugin being updated).
 * @return false|string|WP_Error Path of the checked zip, or an error.
 */
function goede_hosting_verify_package( $reply, $package, $upgrader, $hook_extra = array() ) {
	unset( $upgrader );
	$ours = isset( $hook_extra['plugin'] ) && plugin_basename( GOEDE_HOSTING_DIR . 'goede-hosting.php' ) === $hook_extra['plugin'];
	if ( ! $ours && ! str_starts_with( (string) $package, 'https://github.com/' . GOEDE_HOSTING_REPO . '/' ) ) {
		return $reply;
	}
	if ( is_wp_error( $reply ) ) {
		return $reply;
	}
	// Another plugin (a cache, a "safe update" tool) may already have downloaded it: check that file.
	$given = is_string( $reply ) && '' !== $reply && is_file( $reply ) ? $reply : '';
	if ( false !== $reply && '' === $given ) {
		return new WP_Error( 'goede_hosting_package', __( 'Update van Goede Hosting niet geïnstalleerd: een andere plugin gaf geen controleerbaar bestand terug.', 'goede-hosting' ) );
	}
	$fail    = function ( $why ) {
		return new WP_Error( 'goede_hosting_package', __( 'Update van Goede Hosting niet geïnstalleerd: ', 'goede-hosting' ) . $why );
	};
	$release = goede_hosting_latest_release();
	if ( ! $release || $package !== $release['package'] || ! goede_hosting_is_release_url( $package ) ) {
		return $fail( __( 'het pakket komt niet uit de releases van Goede Hosting.', 'goede-hosting' ) );
	}
	if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) && is_readable( ABSPATH . WPINC . '/sodium_compat/autoload.php' ) ) {
		require_once ABSPATH . WPINC . '/sodium_compat/autoload.php';
	}
	$key = base64_decode( GOEDE_HOSTING_SIGNING_KEY, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the public key.
	if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) || false === $key || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $key ) ) {
		return $fail( __( 'de handtekening kan op deze server niet worden gecontroleerd.', 'goede-hosting' ) );
	}

	$response  = wp_safe_remote_get( $release['signature'], array( 'timeout' => 15 ) );
	$signature = is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ? false : base64_decode( trim( wp_remote_retrieve_body( $response ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the signature file.
	if ( false === $signature || SODIUM_CRYPTO_SIGN_BYTES !== strlen( $signature ) ) {
		return $fail( __( 'geen geldige handtekening gevonden.', 'goede-hosting' ) );
	}

	if ( ! function_exists( 'download_url' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	$file = '' !== $given ? $given : download_url( $package, 300 );
	if ( is_wp_error( $file ) ) {
		return $file;
	}
	$hash = hash_file( 'sha256', $file );
	$ok   = false !== $hash && sodium_crypto_sign_verify_detached( $signature, goede_hosting_release_message( $release['version'], $hash ), $key );
	if ( ! $ok ) {
		wp_delete_file( $file );
		return $fail( __( 'de handtekening klopt niet.', 'goede-hosting' ) );
	}
	return $file;
}
add_filter( 'upgrader_pre_download', 'goede_hosting_verify_package', 10, 4 );
